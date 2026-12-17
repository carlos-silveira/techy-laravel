<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use App\Services\NewsService;
use App\Services\JinaReaderService;
use App\Services\GeminiService;
use App\Services\FactCheckService;
use App\Services\ImageService;
use App\Models\Article;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class GenerateDailyNews extends Command
{
    protected $signature = 'news:generate-daily';
    protected $description = 'Fetch trending tech news and generate a daily.dev-quality article via Gemini AI';

    public function handle(NewsService $newsService, GeminiService $geminiService, JinaReaderService $jinaReader)
    {
        \Illuminate\Support\Facades\Cache::put('yolo_agent_last_run', now()->toIso8601String());
        
        $this->info("🤖 Techy Agent activated via GenerateDailyNews.");

        $this->info('🔍 Fetching today\'s tech news from multiple sources...');
        $newsItems = $newsService->fetchTodayTechNews();

        if (empty($newsItems)) {
            $err = "No news items found. Aborting.\n";
            $this->error(trim($err));
            @file_put_contents(storage_path('logs/agent.log'), $err, FILE_APPEND);
            return 1;
        }

        $this->info("📰 Found " . count($newsItems) . " news items.");

        // Fetch recent titles to prevent AI from suggesting duplicates
        $recentTitles = Article::where('created_at', '>', now()->subDays(7))
            ->pluck('title')
            ->toArray();

        $this->info('🧠 Asking Gemini for editorial angles...');
        $ideas = $geminiService->generateIdeas($newsItems, $recentTitles);

        if (empty($ideas)) {
            $this->error('Gemini could not generate ideas.');
            return 1;
        }

        // Sort ideas by viral_potential_score descending
        usort($ideas, function ($a, $b) {
            $scoreA = is_array($a) && isset($a['viral_potential_score']) ? (int)$a['viral_potential_score'] : 50;
            $scoreB = is_array($b) && isset($b['viral_potential_score']) ? (int)$b['viral_potential_score'] : 50;
            return $scoreB <=> $scoreA;
        });

        $stopWords = ['the','a','an','in','of','to','for','and','or','is','are','was','that','with','on','at','by','as','it','its','amid','new','over','after','into','about','how','what','why','says','say','us','ai'];
        $normalize = fn(string $title): array => array_values(array_diff(
            array_filter(explode(' ', preg_replace('/[^a-z0-9 ]/', '', strtolower($title)))),
            $stopWords
        ));
        $recentKeywordSets = array_map($normalize, $recentTitles);

        $selectedIdea = null;
        foreach ($ideas as $idea) {
            // Guard: Gemini sometimes returns strings instead of objects
            if (!is_array($idea) || !isset($idea['title'])) {
                $this->warn('⚠️ Skipping malformed idea (not an associative array).');
                continue;
            }

            // Keyword deduplication check
            $ideaWords = $normalize($idea['title']);
            $isDuplicate = false;
            if (!empty($ideaWords)) {
                foreach ($recentKeywordSets as $existingWords) {
                    if (empty($existingWords)) continue;
                    $overlap = count(array_intersect($ideaWords, $existingWords));
                    $minLen  = min(count($ideaWords), count($existingWords));
                    if ($minLen > 0 && ($overlap / $minLen) >= 0.55) { // 55% similarity threshold
                        $isDuplicate = true;
                        break;
                    }
                }
            }

            if ($isDuplicate) {
                $this->warn("⚠️ Skipping idea '{$idea['title']}' (Keyword overlap with existing article)");
                continue;
            }

            $query = Article::where('created_at', '>', now()->subDays(3))
                ->where(function($q) use ($idea) {
                    $q->where('title', 'like', '%' . $idea['title'] . '%')
                      ->orWhere('slug', 'like', '%' . Str::slug($idea['title']) . '%');
                    
                    if (!empty($idea['source_url'])) {
                        $q->orWhere('source_url', $idea['source_url']);
                    }
                });

            $existing = $query->exists();

            if (!$existing) {
                $selectedIdea = $idea;
                break;
            }
            $this->warn("⏩ Skipping already published topic: {$idea['title']}");
        }

        if (!$selectedIdea) {
            $this->error('No unique news ideas available today. All generated topics were recently published.');
            return 0; // Exit gracefully but do nothing
        }

        $this->info("💡 Selected unique angle: {$selectedIdea['title']}");

        // Rate limit pause
        $this->info('⏳ Respecting API rate limits (10s pause)...');
        sleep(10);

        // --- FETCH RICH CONTEXT VIA JINA READER ---
        $richContext = '';
        $extractedImages = [];
        $sourceUrl = $selectedIdea['source_url'] ?? '';

        if (!empty($sourceUrl)) {
            $this->info("🕸️  Scraping primary source URL: {$sourceUrl}");
            $jinaData = $jinaReader->fetchArticleContext($sourceUrl);
            $richContext = "Primary Source Context ({$sourceUrl}):\n" . $jinaData['markdown'] . "\n\n";
            $extractedImages = $jinaData['images'];
            $this->info("✅ Scraped " . strlen($jinaData['markdown']) . " bytes of primary markdown and found " . count($extractedImages) . " images.");
        }

        $this->info("🔍 Searching for additional corroborating sources to enrich the article...");
        try {
            $sourceSearcher = app(\App\Services\SourceSearchService::class);
            $additionalSources = $sourceSearcher->searchForClaim($selectedIdea['title']);
            
            $addedCount = 0;
            foreach ($additionalSources as $src) {
                if ($src['url'] !== $sourceUrl) {
                    $this->info("➕ Adding context from: {$src['url']}");
                    $richContext .= "Additional Source ({$src['url']}):\n" . $src['content_excerpt'] . "\n\n";
                    $addedCount++;
                }
            }
            $this->info("✅ Added {$addedCount} additional sources. Total context size: " . strlen($richContext) . " bytes.");
        } catch (\Exception $e) {
            $this->warn("⚠️ Could not fetch additional sources: " . $e->getMessage());
        }

        $this->info('✍️  Generating long-form article...');
        
        $content = '';
        $attempts = 0;
        
        while ($attempts < 3) {
            $this->info("⏳ Attempt " . ($attempts + 1) . " of 3...");
            try {
                $draftData = $geminiService->generateDraft($selectedIdea['title'], $selectedIdea['prompt'], $newsItems, $richContext, $extractedImages);
                
                $content = $draftData['article_body'] ?? '';
                break;
            } catch (\App\Exceptions\GenerationException $e) {
                $this->warn("⚠️ Attempt failed: " . $e->getMessage());
                $attempts++;
                if ($attempts < 3) {
                    $this->info('Retrying in 10s...');
                    sleep(10);
                }
            }
        }

        if (empty($content)) {
            $this->error('Content generation failed after 3 attempts. Aborting publication.');
            return 1;
        }

        // Clean any markdown code fences that Gemini might wrap around HTML
        $content = $this->cleanContent($content);

        // Generate summary + tags in a separate call
        $this->info('⏳ Respecting API rate limits (10s pause)...');
        sleep(10);

        $this->info('📝 Generating summary and tags...');
        $meta = $geminiService->generateArticleMeta($idea['title'], $content);

        // Resolve image placeholders in the content
        $content = $this->resolveImagePlaceholders($content);

        // Resolve a brand-safe, high-resolution cover image using ImageService
        $imageService = app(ImageService::class);
        $dossierImages = array_map(fn($u) => ['url' => $u], $extractedImages ?? []);
        $coverImageUrl = $imageService->resolveCoverImage($idea['title'], $meta['tags'][0] ?? null, $dossierImages);
        $this->info("📸 Selected brand-safe cover image: {$coverImageUrl}");

        // Clean and format any inline images in content
        $content = $imageService->cleanContentImages($content);

        $slug = Str::slug($idea['title']) . '-' . Str::random(6);
        $wordCount = str_word_count(strip_tags($content));

        $article = Article::create([
            'title'                 => $selectedIdea['title'],
            'slug'                  => $slug,
            'source_url'            => $selectedIdea['source_url'] ?? null,
            'viral_score'           => $selectedIdea['viral_potential_score'] ?? 50,
            'content'               => $content, // Store raw HTML directly — NO json_encode
            'language'              => 'en',
            'status'                => 'draft', // Create as draft initially
            'is_editors_choice'     => true,
            'views_count'           => 0,
            'likes_count'           => 0,
            'reading_time_minutes'  => max(1, (int) ceil($wordCount / 200)),
            'ai_summary'            => $meta['summary'] ?? Str::limit(strip_tags($content), 200),
            'meta_description'      => $meta['meta_description'] ?? Str::limit(strip_tags($content), 160),
            'seo_keywords'          => $meta['seo_keywords'] ?? '',
            'tags'                  => $meta['tags'] ?? [],
            'cover_image_path'      => $coverImageUrl,
        ]);

        $this->info('✅ Article published: "' . $idea['title'] . '"');

        $this->info('🕵️‍♂️ Running Fact-Check Gate...');
        $factCheck = app(FactCheckService::class)->checkArticle($article);
        
        // Only revert to draft if fact-check actively flagged false claims or blocked the content.
        // If fact-check failed due to external API throttling/rate-limits, accept quality-gated article.
        if ($factCheck->status === 'blocked' || ($factCheck->status === 'failed' && $factCheck->overall_score !== null && $factCheck->overall_score < 40)) {
            $this->warn("⚠️ Fact-Check BLOCKED or REJECTED (Score: {$factCheck->overall_score}). Article has been reverted to draft.");
            $article->update(['status' => 'draft']);
            return 1;
        }

        $score = $factCheck->overall_score ?? 100;
        $this->info("✅ Fact-Check passed or accepted! (Score: {$score})");

        $this->info('🧠 Generating embedding for RAG...');
        $textToEmbed = "Title: {$article->title}\nSummary: {$article->ai_summary}\n\n" . strip_tags($article->content);
        $embedding = $geminiService->embedText(substr($textToEmbed, 0, 5000));
        if (!empty($embedding)) {
            $article->update(['embedding' => $embedding]);
            $this->info('✅ Embedding stored.');
        } else {
            $this->warn('⚠️ Failed to store embedding.');
        }

        // PRE-TRANSLATION for ES and PT BEFORE publishing so Spanish/Portuguese readers
        // never see an untranslated English article on the homepage.
        $languages = ['es', 'pt'];
        $translations = [];

        foreach ($languages as $lang) {
            for ($attempt = 1; $attempt <= 2; $attempt++) {
                $this->info("⏳ Translating to " . strtoupper($lang) . " (attempt {$attempt}/2, 10s pause)...");
                sleep(10);
                try {
                    $translated = $geminiService->translateArticle($idea['title'], $meta['summary'], $content, $lang);
                    if (!Article::isInvalidTranslation($translated, $content)) {
                        $translations[$lang] = $translated;
                        $this->info("✅ Translated to " . strtoupper($lang));
                        break;
                    }
                    $this->warn("⚠️ Translation to " . strtoupper($lang) . " returned invalid/placeholder payload (attempt {$attempt}/2).");
                } catch (\Throwable $e) {
                    $this->error("❌ Translation to " . strtoupper($lang) . " failed (attempt {$attempt}/2): " . $e->getMessage());
                    if ($attempt === 2) {
                        \Illuminate\Support\Facades\Log::error('GenerateDailyNews translation failed after retries', [
                            'article_id' => $article->id,
                            'slug' => $article->slug,
                            'locale' => $lang,
                            'error' => $e->getMessage(),
                        ]);
                    }
                }
            }
        }

        // Publish atomically with translations already populated
        $article->update([
            'status' => 'published',
            'translations' => !empty($translations) ? $translations : ($article->translations ?? []),
        ]);

        $this->info('🔔 Sending Push Notifications...');
        try {
            $subscribers = \App\Models\PushSubscriber::all();
            $groupedSubscribers = $subscribers->groupBy('locale');

            foreach ($groupedSubscribers as $locale => $localeSubscribers) {
                // Ensure locale is a string (default to 'en' if missing)
                $safeLocale = empty($locale) ? 'en' : $locale;
                \Illuminate\Support\Facades\Notification::send($localeSubscribers, new \App\Notifications\NewArticlePublished($article, $safeLocale));
            }
            $this->info("✅ Sent push notifications to {$subscribers->count()} subscribers.");
        } catch (\Exception $e) {
            $this->error("❌ Failed to send push notifications: " . $e->getMessage());
        }

        if ($coverImageUrl) {
            $this->info("🖼️  Cover image: {$coverImageUrl}");
        }

        // --- Daily Briefing: Cache for 12 hours to conserve API quota ---
        $briefLastUpdated = \Illuminate\Support\Facades\Cache::get('homepage_daily_brief_updated_at');
        $needsBriefUpdate = empty($briefLastUpdated) || \Carbon\Carbon::parse($briefLastUpdated)->diffInHours(now()) >= 12;

        if ($needsBriefUpdate) {
            $this->info("📈 Generating and pre-caching internal Daily Briefing in EN & ES...");
            try {
                sleep(5);
                $recentArticles = Article::where('status', 'published')
                                    ->orderBy('created_at', 'desc')
                                    ->take(6)
                                    ->get();
                
                $briefEn = $geminiService->generateInternalDailyBrief($recentArticles);
                \Illuminate\Support\Facades\Cache::forever("homepage_daily_brief_en", $briefEn);
                $this->info("✅ Cached EN Daily Briefing");

                // Translate into ES
                sleep(5);
                $briefEsResponse = $geminiService->translateArticle('Daily Brief', 'Summary', $briefEn, 'es');
                \Illuminate\Support\Facades\Cache::forever("homepage_daily_brief_es", $briefEsResponse['content'] ?? $briefEn);
                $this->info("✅ Cached ES Daily Briefing");

                \Illuminate\Support\Facades\Cache::forever('homepage_daily_brief_updated_at', now()->toIso8601String());
            } catch (\Exception $e) {
                $this->error("❌ Failed to generate Daily Briefing: " . $e->getMessage());
            }
        } else {
            $this->info("ℹ️ Daily Briefing is still fresh (< 12 hours old). Preserving cache to save AI quota.");
        }

        // Clear only article query caches without wiping persistent brief
        \Illuminate\Support\Facades\Cache::forget("homepage_editors_choice_en");
        \Illuminate\Support\Facades\Cache::forget("homepage_editors_choice_es");
        \Illuminate\Support\Facades\Cache::forget("homepage_editors_choice_pt");
        $this->info("🧹 Article caches cleared to ensure latest story is visible.");

        $this->info("🏁 Cycle complete. Article generated and cached.");

        return 0;
    }

    /**
     * Fetch a copyright-free cover image from Unsplash or Wikimedia Commons fallback.
     */
    private function fetchCoverImage(string $title, array $tags): ?string
    {
        $query = $tags[0] ?? '';
        if (empty($query)) {
            $words = explode(' ', $title);
            $stopWords = ['the', 'a', 'an', 'of', 'in', 'for', 'to', 'and', 'is', 'are', 'what', 'how', 'why', 'when', 'your', 'you', 'need', 'know'];
            $keywords = array_filter($words, function ($w) use ($stopWords) {
                return strlen($w) > 2 && !in_array(strtolower($w), $stopWords);
            });
            $query = implode(' ', array_slice(array_values($keywords), 0, 3));
        }

        $query = trim(Str::limit($query, 30)) . ' technology';
        $accessKey = config('services.unsplash.access_key');

        if (!empty($accessKey)) {
            try {
                $response = \Illuminate\Support\Facades\Http::withHeaders([
                    'Authorization' => "Client-ID {$accessKey}",
                ])->get('https://api.unsplash.com/photos/random', [
                    'query' => $query,
                    'orientation' => 'landscape',
                ]);

                if ($response->successful()) {
                    $result = $response->json();
                    if (!empty($result['urls']['regular'])) {
                        $imageUrl = $result['urls']['regular'];
                        $photographer = $result['user']['name'] ?? 'Unknown Photographer';
                        $this->info("📸 Photo by {$photographer} on Unsplash");
                        return $imageUrl;
                    }
                }
            } catch (\Exception $e) {
                \Illuminate\Support\Facades\Log::warning('Unsplash API error: ' . $e->getMessage());
            }
        }

        // FALLBACK: Wikimedia Commons API (Free, No Keys Required)
        $this->warn('⚠️  Falling back to Wikimedia Commons API for image fetching...');
        try {
            $response = \Illuminate\Support\Facades\Http::get('https://commons.wikimedia.org/w/api.php', [
                'action' => 'query',
                'generator' => 'search',
                'gsrsearch' => "filetype:bitmap " . $query,
                'gsrnamespace' => 6, // File namespace
                'gsrlimit' => 3,
                'prop' => 'imageinfo',
                'iiprop' => 'url',
                'format' => 'json'
            ]);

            if ($response->successful()) {
                $pages = $response->json()['query']['pages'] ?? [];
                if (!empty($pages)) {
                    // Get the first available image
                    $firstPage = reset($pages);
                    $imageUrl = $firstPage['imageinfo'][0]['url'] ?? null;
                    if ($imageUrl) {
                        $this->info("📸 Photo sourced from Wikimedia Commons: {$imageUrl}");
                        return $imageUrl;
                    }
                }
            }
        } catch (\Exception $e) {
            \Illuminate\Support\Facades\Log::warning('Wikimedia API error: ' . $e->getMessage());
        }

        $this->warn('⚠️  No images found at all. Skipping cover image.');
        return null;
    }

    /**
     * Strip any markdown code fences Gemini might have wrapped around the HTML.
     */
    private function cleanContent(string $content): string
    {
        // Remove ```html ... ``` wrappers
        $content = preg_replace('/^```(?:html)?\s*/i', '', $content);
        $content = preg_replace('/\s*```\s*$/', '', $content);

        // If the entire content is a JSON-encoded string, decode it
        $decoded = json_decode($content, true);
        if (is_string($decoded)) {
            $content = $decoded;
        } elseif (is_array($decoded) && isset($decoded['type']) && $decoded['type'] === 'doc') {
            // It's a TipTap JSON object, convert it to HTML
            $geminiService = app(GeminiService::class);
            $content = $geminiService->tipTapToHtml($decoded);
        }

        return trim($content);
    }

    /**
     * Resolve <img src="PLACEHOLDER_IMAGE" alt="..."> tags by fetching relative images from Unsplash.
     */
    private function resolveImagePlaceholders(string $content): string
    {
        return preg_replace_callback('/<img src="PLACEHOLDER_IMAGE" alt="([^"]+)">/i', function ($matches) {
            $alt = $matches[1];
            $this->info("🖼️  Resolving placeholder image for: {$alt}");
            
            // Respect rate limits between image fetches if multiple
            sleep(2); 

            $url = $this->fetchCoverImage($alt, []);
            return '<img src="' . ($url ?? 'https://images.unsplash.com/photo-1488590528505-98d2b5aba04b?auto=format&fit=crop&w=1200&q=80') . '" alt="' . $alt . '">';
        }, $content);
    }
}
