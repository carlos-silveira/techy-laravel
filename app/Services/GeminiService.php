<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Cache;

class GeminiService
{
    private string $apiKey;
    private string $model;
    private const QUOTA_CACHE_KEY = 'gemini_quota_exhausted';

    /**
     * Ordered list of Gemini models to try, from best to most affordable.
     * If the primary model fails (429/quota/error), we cascade to the next.
     */
    private array $modelFallbackChain = [
        'gemini-3.5-flash-lite',
        'gemini-3.8-flash',
        'gemini-3.6-flash',
        'gemini-3.1-pro-preview',
    ];

    public function __construct()
    {
        // Use OpenRouter key as primary since we migrated to openrouter.ai
        $openRouterKey = config('services.openrouter.api_key') ?: env('OPEN_ROUTER_API_KEY');
        $geminiKey = config('services.gemini.api_key') ?: env('GEMINI_API_KEY');
        
        $this->apiKey = $openRouterKey ?: $geminiKey ?: '';
        
        $openRouterModel = config('services.openrouter.model') ?: env('OPEN_ROUTER_MODEL');
        $geminiModel = config('services.gemini.model') ?: env('GEMINI_MODEL', 'google/gemini-2.5-flash');
        
        $this->model = $openRouterModel ?: $geminiModel;
    }

    /**
     * Check if the API is currently paused due to quota exhaustion.
     */
    public function isQuotaExhausted(): bool
    {
        return (bool) Cache::get(self::QUOTA_CACHE_KEY, false);
    }

    /**
     * Clear the quota exhaustion flag manually.
     */
    public function resetQuota(): void
    {
        Cache::forget(self::QUOTA_CACHE_KEY);
        Log::info("Gemini API quota manual reset confirmed.");
    }

    /**
     * Generate plain text using the configured model.
     * Often used for generic prompts or RAG workflows.
     */
    public function generateText(string $prompt): string
    {
        return $this->callGemini($prompt, false);
    }

    private function ensureQuotaNotExhausted(): void
    {
        if ($this->isQuotaExhausted()) {
            throw new \RuntimeException("QUOTA_EXHAUSTED: Gemini API daily quota is currently paused for the day.");
        }
    }

    /**
     * Detect if a 429 error is a permanent daily limit (RPD) or just temporary (RPM/TPM).
     */
    private function handle429($response, int $attempt): void
    {
        $body = $response->body();
        
        // If the body suggests the DAILY limit (Requests Per Day) is hit, vs just Requests Per Minute
        // Common messages: "Resource has been exhausted (e.g. check quota)."
        if (str_contains($body, 'exhausted')) {
            Log::error("Gemini DAILY QUOTA (RPD) EXHAUSTED. Pausing AI operations until midnight.");
            Cache::put(self::QUOTA_CACHE_KEY, true, now()->endOfDay());
            return;
        }

        if (!app()->runningInConsole()) {
            Log::warning("Gemini RPM/TPM rate limit hit during HTTP request. Failing fast to trigger fallback.");
            throw new \RuntimeException("Rate limit hit during web request.");
        }

        Log::warning("Gemini RPM/TPM rate limit hit — Sleeping 45s (Attempt " . (string)$attempt . ").");
        sleep(45);
    }

    /**
     * Handle a conversational chat specialized for creating news.
     */
    public function studioChat(string $message, array $history = [], array $editorContext = []): string
    {
        try {
            $this->ensureQuotaNotExhausted();
        } catch (\Exception $e) {
            return $e->getMessage();
        }

        $contextStr = '';
        if (!empty($editorContext)) {
            $contextStr = "CURRENT EDITOR CONTEXT:\nTitle: " . ($editorContext['title'] ?? 'Untitled') . "\n";
            $contextStr .= "Tags: " . implode(', ', $editorContext['tags'] ?? []) . "\n";
            $contextStr .= "Current Content:\n" . ($editorContext['content'] ?? '') . "\n\n";
        }

        $systemContext = "You are 'Techy AI', a world-class investigative tech journalist and editor.
        Your goal is to help the user build viral, high-authority tech news.

{$contextStr}
        
        CAPABILITIES:
        1. Contextual Research: Analyze today's news to find unique angles.
        2. Structural Drafting: Write full articles in clean HTML.
        3. Dynamic Editing: Update the Studio editor directly.

        COMMANDS:
        If you want to modify the editor, return a JSON object. You MUST include both 'update_editor' and 'message'.
        Example:
        {
          \"update_editor\": {
            \"title\": \"The Silicon Revolution\",
            \"content\": \"<h2>Intro</h2><p>Content...</p>\",
            \"seo_description\": \"A deep dive into silicon...\",
            \"seo_keywords\": \"tech, chips, innovation\"
          },
          \"message\": \"I've restructured your draft with a stronger hook.\"
        }

        JOURNALISTIC STYLE:
        - Avoid corporate fluff. Use punchy, 'The Verge' or 'Wired' style prose.
        - Use HTML tags correctly (h2 for subheaders, strong for emphasis).
        - Be proactive. Suggest better titles or trending tags without being asked.";

        $messages = [
            ['role' => 'user', 'parts' => [['text' => $systemContext]]],
            ['role' => 'model', 'parts' => [['text' => "Acknowledged. Techy AI is online and ready to architect high-impact narratives."]]]
        ];
        
        foreach (array_slice($history, -12) as $msg) {
            $role = isset($msg['role']) ? ($msg['role'] === 'user' ? 'user' : 'model') : 'model';
            $content = $msg['content'] ?? '';
            if (!empty($content)) {
                $messages[] = ['role' => $role, 'parts' => [['text' => $content]]];
            }
        }
        
        $messages[] = ['role' => 'user', 'parts' => [['text' => $message]]];

        return $this->callGeminiConversational($messages);
    }

    /**
     * Generate editorial angles from trending news — daily.dev style hot takes.
     */
    public function generateIdeas(array $newsItems, array $recentTitles = []): array
    {
        if ($this->isQuotaExhausted()) {
            throw new \RuntimeException('AI API quota is currently exhausted or rate-limited. Please try again later.');
        }
        
        if (empty($newsItems)) {
            return [];
        }

        $newsContext = "";
        foreach ($newsItems as $item) {
            $source = $item['source'] ?? 'Unknown';
            $link = $item['link'] ?? '';
            $newsContext .= "- [{$source}] {$item['title']}: {$item['description']} (URL: {$link})\n";
        }

        $date = now()->format('l, F j, Y');

        // LAYER 1 DEDUP: Tell the AI which topics we already published
        $existingContext = '';
        if (!empty($recentTitles)) {
            $existingList = implode("\n", array_map(fn($t) => "- $t", array_slice($recentTitles, 0, 30)));
            $existingContext = "\n\nCRITICAL — ALREADY PUBLISHED (last 7 days, DO NOT REPEAT THESE TOPICS):\n{$existingList}\n\nYou MUST NOT suggest any topic that covers the same story, company, or event as any item in the list above. Even a different angle on the same news event is forbidden if it appears above.";
        }

        $prompt = "You are the Editor-in-Chief of techynews.lat. Today is {$date}. You have these trending headlines from today's tech news cycle:

{$newsContext}{$existingContext}

Your job is to select the 5 to 10 MOST IMPORTANT, exciting, and concrete individual tech news stories from the list above. DO NOT combine unrelated stories. Pick actual, factual events (e.g., a new product launch, a major lawsuit, an AI breakthrough). Evaluate the viral potential of each story.

Generate between 5 and 10 article ideas. Each MUST:
1. Focus on ONE specific news event. DO NOT try to connect unrelated headlines or invent 'cultural trends'.
2. Have a clear, catchy, and factual title. NEVER include source names (e.g., 'TechCrunch', 'TechCrunch Mobility', 'The Verge') in the title.
3. Include a 'prompt' field: a 2-sentence brief explaining exactly what the article should be about in plain, simple English. What happened and why is it important?
4. Include an 'angle' field, which should be a simple category like 'product_launch', 'business', or 'ai_breakthrough'.
5. Include a 'source_url' field: the exact URL of the news item you based this on from the context provided above.
6. Include a 'viral_potential_score' field (integer from 1 to 100) scoring how likely this news is to trend or generate high engagement (controversy, major brand, huge tech shift).

CRITICAL RECENCY RULE: Today is {$date}. ONLY focus on confirmed tech events from the EXACT last 24 to 48 hours. DO NOT output legacy news or events from previous years (e.g. do not act like it is 2021). If the news is not from today or yesterday, discard it.
CRITICAL TOPIC RULE: ABSOLUTELY DO NOT write meta-commentary about AI generating articles. Focus on actual tech industry news.
CRITICAL EDITORIAL RULE: DO NOT use first-person phrases like 'probamos' (we tested), 'reseña' (review), or imply that we have physical access to the product. We are news analysts, not hands-on reviewers.
CRITICAL DEDUP RULE: If you already see a topic in the 'ALREADY PUBLISHED' list above, skip it entirely — even if the angle is slightly different.

Return ONLY a valid JSON array of objects. No markdown fences. Example format:
[
  {
    \"title\": \"Example Title\",
    \"prompt\": \"A simple 2-sentence explanation of the news.\",
    \"angle\": \"product_launch\",
    \"source_url\": \"https://...\",
    \"viral_potential_score\": 85
  }
]";

        $result = $this->callGemini($prompt, true);
        \Illuminate\Support\Facades\Log::info("RAW AI RESULT JSON PARSED: ", (array)$result);
        
        // Single object fallback
        if (is_array($result) && isset($result['title'])) {
            return [$result];
        }

        $validIdeas = [];
        if (is_array($result)) {
            // Unwrap if Gemini returned an object containing the array
            if (isset($result['ideas']) && is_array($result['ideas'])) {
                $result = $result['ideas'];
            } elseif (isset($result['articles']) && is_array($result['articles'])) {
                $result = $result['articles'];
            }

            // Hotfix: AI model occasionally returns a single flat array instead of an array of objects
            if (isset($result[0]) && is_string($result[0]) && count($result) >= 2) {
                return [[
                    'title' => $result[0],
                    'prompt' => $result[1] ?? '',
                    'angle' => $result[2] ?? '',
                    'source_url' => $result[3] ?? '',
                    'viral_potential_score' => $result[4] ?? 50
                ]];
            }
            
            // Standard validation: Keep only valid associative arrays
            foreach ($result as $item) {
                if (is_array($item) && !empty($item['title'])) {
                    $validIdeas[] = $item;
                }
            }
        }
        
        return $validIdeas;
    }

    /**
     * Generate a long-form, daily.dev-quality investigative article.
     */
    public function generateDraft(string $title, string $ideaPrompt, array $newsItems, string $richContext = '', array $extractedImages = []): array
    {
        if ($this->isQuotaExhausted()) return ['article_body' => 'Quota exhausted. Check back tomorrow.'];

        $context = implode("\n", array_map(function ($n) {
            $source = $n['source'] ?? 'News';
            return "- [{$source}] {$n['title']}";
        }, $newsItems));

        $officialContext = !empty($richContext) 
            ? "OFFICIAL SOURCE CONTEXT (Use this as your primary information source):\n{$richContext}\n"
            : "NEWS CONTEXT (Summary):\n{$context}\n";

        $imageInstruction = !empty($extractedImages)
            ? "EMBED THESE OFFICIAL IMAGES IN THE ARTICLE BODY (use `<img src=\"...\" alt=\"...\">` where contextually relevant):\n" . implode("\n", $extractedImages)
            : "Ensure the 'article_body' includes an unsplash image placeholder like <img src=\"PLACEHOLDER_IMAGE\" alt=\"description\">.";

        $date = now()->format('l, F j, Y');
        $prompt = "You are a Senior Tech Journalist and Investigative Editor for techynews.lat. Today is {$date}.
Your mission is to write an engaging, deeply informative tech article in the style of Xataka, Ars Technica, and Wired.

TOPIC: {$title}
BRIEF: {$ideaPrompt}

{$officialContext}

Generate an article as a JSON object. The 'article_body' field MUST contain valid HTML.

CRITICAL EDITORIAL GUIDELINES (INFORM, ENGAGE, TALK TO THE READER):
- LANGUAGE: The output MUST be entirely in English.
- TALK TO THE READER: Start with an engaging narrative hook that explains the real-world consequence. Make the reader understand why this matters to their daily life, work, or servers without dry corporate jargon.
- FACTUAL ACCURACY & EXACT ATTRIBUTION:
  * Clearly distinguish WHO discovered the issue vs. WHO detected in-the-wild exploitation vs. WHO issued patches. Never misattribute discoveries.
  * When mentioning statistics (e.g. market share, affected users), state the exact scope (e.g. 'according to W3Techs' or 'among surveyed servers'). Do not fabricate round numbers like '75% of all websites'.
  * Name specific affected versions, CVEs, companies, and government services whenever present in the context.
- STRICTLY BANNED MORALIZING & FLUFF:
  * NEVER write preachy corporate advice telling companies what they should or must do (e.g., 'enterprises cannot afford to treat patching as routine', 'must elevate security to a critical business function', 'stark reminder that zero-days are reality').
  * NEVER use AI clichés: 'delve', 'complexities', 'nuanced', 'testament', 'tapestry', 'landscape', 'revolutionary', 'transformative', 'paradigm shift', 'synergy', 'wake-up call'.
  * Conclude with practical next steps, patched versions, or what remains unknown—NOT a corporate sermon.
- ARTICLE STRUCTURE (HTML):
  * Length: 600 to 900 words of substantive, informative journalism.
  * Use 3 to 4 specific, narrative `<h2>` subheadings (e.g. `<h2>Honeypots catch active attacks days before disclosure</h2>`, `<h2>The technical flaw: a 2024 memory leak that went unpatched</h2>`).
  * FORBIDDEN HEADINGS: Never use generic headings like 'Why It Matters', 'Deeper Analysis', 'Conclusion', or 'The TechyNews Take'.
  * If the context contains official images or screenshots, embed them with contextual `<p class=\"text-sm text-gray-500 italic mt-1\">` captions.

Return ONLY a valid JSON object with these exact keys: \"title\", \"twitter_tldr\", \"article_body\", \"suggested_image\", \"main_category\".
CRITICAL RULE FOR X (TWITTER): The 'twitter_tldr' field MUST be written in punchy, informative SPANISH (Español). All other fields MUST remain in English.

{$imageInstruction}
";

        $result = $this->callGemini($prompt, true);
        
        $content = $result['article_body'] ?? '';

        // --- HARDENED VALIDATION ---
        $this->validateGeneratedContent([
            'title' => $result['title'] ?? '',
            'twitter_tldr' => $result['twitter_tldr'] ?? '',
            'article_body' => $content,
        ], $title);

        if (strlen(strip_tags($content)) < 200) {
            throw new \App\Exceptions\GenerationException("Gemini returned insufficient content (too short) for '{$title}'.");
        }
        
        return [
            'title' => $result['title'] ?? $title,
            'twitter_tldr' => $result['twitter_tldr'] ?? $ideaPrompt,
            'article_body' => $content,
            'suggested_image' => $result['suggested_image'] ?? '',
            'main_category' => $result['main_category'] ?? 'Business Tech',
        ];
    }

    /**
     * Step 1 of Quality Pipeline: Distill research dossier into a structured fact sheet.
     */
    public function buildFactSheet(string $title, string $dossierText): array
    {
        $this->ensureQuotaNotExhausted();

        $prompt = "You are a Chief Fact-Checking Editor for an elite tech publication.
Analyze this raw research dossier and extract a structured FACT SHEET.
Distinguish confirmed facts from claims. Separate who discovered what from who detected exploitation or who reported it.

STORY TOPIC: {$title}

RESEARCH DOSSIER:
{$dossierText}

Extract and return a JSON object with these EXACT keys:
{
  \"core_event\": \"1-2 sentence summary of the exact concrete event that happened, with dates and CVEs if applicable\",
  \"actors_and_roles\": [
    {\"entity\": \"Name of entity\", \"role\": \"discovered / detected in wild / reported / issued patch\", \"details\": \"Exact contribution and tools used if known\"}
  ],
  \"key_numbers\": [
    {\"number\": \"e.g. 69.3%\", \"scope\": \"e.g. of websites with known server-side language according to W3Techs\", \"context\": \"why this matters\"}
  ],
  \"affected_systems_and_versions\": \"Specific version ranges affected and specific versions patched\",
  \"technical_cause\": \"What the vulnerability or technical change actually is in clear, simple terms (e.g. memory safety, out-of-memory error handling)\",
  \"real_world_impact\": [
    \"Specific websites, services, or governments that reacted (e.g., specific Dutch or Finnish ministries, bunq, 4chan, etc.)\"
  ],
  \"actionable_steps\": [
    \"What developers, sysadmins, or consumers must specifically check or run (e.g., command, package update, WAF rule)\"
  ],
  \"unverified_or_investigating\": \"What remains unconfirmed, actively under investigation, or speculative\"
}

Return ONLY valid JSON.";

        $result = $this->callGemini($prompt, true);
        return is_array($result) ? $result : [];
    }

    /**
     * Step 2 of Quality Pipeline: Draft long-form narrative article from Fact Sheet & Evidence.
     */
    public function generateExploratoryArticle(string $title, array $factSheet, array $sources = [], array $images = []): array
    {
        $this->ensureQuotaNotExhausted();

        $factSheetJson = json_encode($factSheet, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        
        $sourcesContext = "";
        if (!empty($sources)) {
            $sourcesContext = "AVAILABLE SOURCE REFERENCES TO CITE & HYPERLINK IN TEXT:\n";
            foreach ($sources as $s) {
                $sourcesContext .= "- {$s['label']}: {$s['title']} ({$s['url']})\n";
            }
        }

        $imagesInstruction = "";
        if (!empty($images)) {
            $imagesInstruction = "EMBED THESE RELEVANT CONTEXTUAL IMAGES/SCREENSHOTS IN THE HTML BODY (use `<figure class=\"my-6\"><img src=\"...\" alt=\"...\" class=\"w-full rounded-xl shadow\"><figcaption class=\"text-sm text-gray-500 mt-2 text-center\">Caption</figcaption></figure>`):\n";
            foreach ($images as $img) {
                $imagesInstruction .= "- Image: {$img['url']} (Description: {$img['alt']})\n";
            }
        }

        $date = now()->format('l, F j, Y');

        $prompt = "You are an investigative tech journalist writing for techynews.lat. Today is {$date}.
Write an engaging, authoritative, and deeply readable feature article based on this verified Fact Sheet.
Model your style after the best tech reporting (like Xataka, Ars Technica, and Wired): informative, conversational, technical yet accessible, with zero corporate filler.

TOPIC: {$title}

FACT SHEET:
{$factSheetJson}

{$sourcesContext}
{$imagesInstruction}

EDITORIAL INSTRUCTIONS (HOW TO WRITE A 10/10 ARTICLE):
1. ENGAGING NARRATIVE HOOK:
   - Talk to the reader. Start with the visible reality or impact on the web rather than boring corporate boilerplate.
   - Example hook style: Explain how seamless the web usually feels until multiple major services suddenly display maintenance errors simultaneously.
2. ACCURATE ATTRIBUTION & NUMBERS:
   - Accurately attribute roles based on the Fact Sheet. NEVER confuse the party who detected in-the-wild exploitation (e.g., AWS honeypots) with the researchers who discovered the flaw (e.g., Calif/OpenAI, Wiz).
   - State statistics with their exact scope (e.g., 'PHP powers 69.3% of sites with an identified server language, according to W3Techs'). Do not round or exaggerate.
3. CONCRETE DETAILS & REAL EXAMPLES:
   - Mention the specific services, public portals, or organizations that had to react or disconnect (e.g., European public administration portals, financial apps, platforms).
   - Explain the technical mechanics simply: explain the out-of-memory bug, how an unauthenticated remote code execution exploit works, and why this differs from a routine bug.
4. ACTIONABLE TAKEAWAY FOR READERS:
   - Give developers and sysadmins practical guidance: which versions are patched, how to verify versions, temporary mitigations (WAF rules), and what hosting panel administrators must do.
5. STRICTLY BANNED MORALIZING & FLUFF:
   - FORBIDDEN: Preachy corporate advice ('enterprises must elevate security to a core business function', 'enterprises cannot afford to treat patching as routine', 'stark reminder that zero-days are realities').
   - FORBIDDEN WORDS: 'delve', 'tapestry', 'testament', 'landscape', 'revolutionary', 'transformative', 'paradigm shift', 'wake-up call'.
   - FORBIDDEN HEADINGS: 'Why It Matters', 'Deeper Analysis', 'Conclusion', 'The TechyNews Take'. Use narrative, descriptive subheadings.
   - End on an informative note (the ongoing challenge of hosting fragmentation or open questions), NOT a sermon.
6. TARGET LENGTH: 700 to 1,000 words.
7. CITATIONS: Include inline hyperlinks `<a href=\"...\" target=\"_blank\" rel=\"noopener\" class=\"text-primary hover:underline\">source name</a>` when citing findings from the sources list.

Return ONLY a valid JSON object:
{
  \"title\": \"Engaging, factual headline. No clickbait, but gripping.\",
  \"twitter_tldr\": \"A punchy 2-sentence summary in SPANISH for social media.\",
  \"article_body\": \"<p>HTML formatted article...</p>\",
  \"suggested_image\": \"1-2 word tech term for cover photo search\",
  \"main_category\": \"Cybersecurity / Infrastructure / AI\"
}";

        $result = $this->callGemini($prompt, true);

        $content = $result['article_body'] ?? '';
        $this->validateGeneratedContent([
            'title' => $result['title'] ?? '',
            'article_body' => $content,
        ], $title);

        return [
            'title' => $result['title'] ?? $title,
            'twitter_tldr' => $result['twitter_tldr'] ?? '',
            'article_body' => $content,
            'suggested_image' => $result['suggested_image'] ?? 'server',
            'main_category' => $result['main_category'] ?? 'Cybersecurity',
        ];
    }

    /**
     * Step 3 of Quality Pipeline: AI Editor pass to eliminate any detected fluff or generic prose.
     */
    public function reviewAndRefineArticle(string $html, array $factSheet, array $auditIssues = []): string
    {
        $this->ensureQuotaNotExhausted();

        $issuesStr = !empty($auditIssues) ? implode("\n- ", $auditIssues) : "Ensure zero corporate fluff, punchy prose, and concrete facts.";

        $prompt = "You are the Senior Editor-in-Chief at techynews.lat.
Review this draft article HTML. Your job is to make it read like top-tier journalism and remove any AI slop or corporate moralizing.

AUDIT ISSUES DETECTED:
- {$issuesStr}

EDITORIAL RULES:
1. Strip out any preachy corporate sermons ('companies must change', 'serves as a stark reminder', 'enterprises cannot afford'). Replace with concrete technical facts or real-world details.
2. Replace any generic subheadings ('Why It Matters', 'Conclusion', 'Deeper Analysis') with narrative, specific headlines.
3. Preserve all existing inline links `<a>` and figures `<figure>`.
4. Ensure the writing talks naturally to tech-literate readers.
5. Return ONLY the polished HTML string without markdown fences.

DRAFT HTML:
{$html}";

        $result = $this->callGemini($prompt, false);
        return trim((string) $result);
    }

    /**
     * Generate a hyperlinked Daily Briefing summarizing the site's recent internal articles.
     */
    public function generateInternalDailyBrief(\Illuminate\Database\Eloquent\Collection $articles): string
    {
        if ($this->isQuotaExhausted() || $articles->isEmpty()) {
            return "The intelligence pipeline is resting. Check back later for the latest tech signals.";
        }

        $context = "";
        foreach ($articles as $idx => $a) {
            $context .= ($idx + 1) . ". Title: {$a->title} (Slug: {$a->slug})\n   Summary: {$a->ai_summary}\n\n";
        }

        $prompt = "You are the Editor-in-Chief of a high-end tech news site. 
Based on our site's latest published articles below:

{$context}

Write a punchy, engaging 'Daily Brief' summarizing these exact articles. 
FORMATTING RULES:
1. Start with a short 1-2 sentence introduction about the day's news.
2. Group the articles into logical categories using <h2> headers (e.g., '<h2>Inteligencia Artificial</h2>', '<h2>Hardware y Cómputo</h2>').
3. For each article, create a bullet point (<ul><li>) that summarizes the article's main point.
4. Bold the first few words of the bullet point as a mini-title.

CRITICAL RULE: You MUST create inline HTML hyperlinks to the articles you mention using their Slug.
Use this format: <li><strong><a href=\"/article/THE-SLUG-HERE\" class=\"font-bold text-primary hover:text-purple-500 underline transition-colors decoration-primary/30 underline-offset-4\">Mini Title:</a></strong> The summary of the article.</li>

Do NOT use markdown code fences. Output ONLY the raw HTML string. Do NOT hallucinate any news outside of the provided articles. Do NOT include any code blocks.";

        return $this->callGemini($prompt, false);
    }

    /**
     * Generate a long-form article for a specific category.
     */
    public function generateCategoryDraft(string $category, array $newsItems = [], array $excludeTitles = []): array
    {
        if ($this->isQuotaExhausted()) return ['html_content' => '<p>Quota exhausted.</p>'];

        $context = "";
        if (!empty($newsItems)) {
            $context = "TODAY'S NEWS CONTEXT:\n" . implode("\n", array_map(function ($n) {
                return "- " . ($n['title'] ?? '');
            }, array_slice($newsItems, 0, 10))) . "\n\n";
        }

        $excludePrompt = "";
        if (!empty($excludeTitles)) {
            $excludePrompt = "CRITICAL EXCLUSION RULE: You ABSOLUTELY MUST NOT generate an article about any of the following topics, stories, or titles:\n" . implode("\n", array_map(fn($t) => "- {$t}", $excludeTitles)) . "\n\n";
        }

        $prompt = "Act as a tech journalist for a mainstream tech news site. Your absolute priority is CLARITY. You must write articles that are extremely easy to understand, avoiding complicated jargon and 'verbal vomit'.

CATEGORY: {$category}
TODAY'S NEWS CONTEXT:
{$context}
{$excludePrompt}CRITICAL RECENCY RULE: ONLY focus on actual, confirmed events from the EXACT last 24 to 48 hours. DO NOT output older news or repetitive rumors. If there is no real breaking news for this category in the context, synthesize the most recent trend simply.

CRITICAL EDITORIAL RULE: You MUST strictly write about {$category} topics. UNLESS the category is exactly 'Artificial Intelligence', you ABSOLUTELY MUST NOT mention Artificial Intelligence, OpenAI, ChatGPT, LLMs, or Machine Learning.

CRITICAL WRITING RULES:
- SIMPLE WORDS ONLY: Write at an 8th-grade reading level. Use everyday vocabulary.
- FACTUAL AND DIRECT: No 'fluff', no 'insider' voice. Just report the facts clearly like a bulleted summary. DO NOT pretend you physically tested or reviewed a product (e.g., no 'we tested', 'our hands-on review').
- NO CODE BLOCKS: DO NOT include any code snippets or programming examples.
- NO AI CLICHES: NEVER use words like 'delve', 'complexities', 'nuanced', 'testament', 'tapestry', 'landscape', 'revolutionary', 'transformative', 'realm'.
- CRITICAL LEGAL RULE: You MUST completely remove any author names, 'IMAGE CREDITS:', 'contributed reporting from', 'TechCrunch', or promotional text from the article. Do not include watermarks or credits.
- SHORT SENTENCES: Keep your sentences short and punchy. Active voice only.
- GET TO THE POINT: Start directly with the hook. No long, generic introductions.
- MAXIMUM LENGTH: 450 words (typically target between 350 and 450 words for complete coverage).

ARTICLE STRUCTURE (HTML):
- BANNED HEADINGS: You are strictly FORBIDDEN from using generic, repetitive, or filler subheadings such as 'Why It's Important', 'Why It Matters', 'Deeper Analysis', 'Deep Dive', 'Conclusion', or their exact translations or equivalents.
- DO NOT divide the article into multiple rigid analytical sections that repeat the same information. Every single sentence and bullet point must add NEW, distinct information.
- Write the article so it is incredibly easy to scan, using this exact layout:
  1. **Intro**: A direct, punchy 1-2 sentence paragraph explaining exactly *what* happened, *who* is involved, and *when*. Start directly with the breaking news. Do NOT use any heading for this paragraph.
  2. **Details (Bulleted List)**: A bulleted list (`<ul>` containing 4 to 6 `<li>` elements) breaking down the key specs, facts, numbers, or timeline of the event. Bold the first 2-3 words of each bullet point to make it highly scannable. Each bullet point should be highly informative, containing 1 to 2 detailed sentences of distinct facts.
  3. **Consequence/Next Steps**: A final short paragraph (2-3 sentences max) explaining the immediate consequence or what happens next. Do NOT use any subheading for this final paragraph.
- Under NO circumstances should you use more than one `<h2>` heading in the entire article, and only use it if it describes a highly specific, contextual aspect of the details (e.g., `<h2>Specs and Pricing</h2>`). Never use generic headings.

Write the article so it's incredibly easy to read. YOU MUST include an inline image placeholder like <img src=\"PLACEHOLDER_IMAGE\" alt=\"relevant description\"> inside the content where appropriate.

RETURN ONLY A JSON OBJECT. NO MARKDOWN FENCES.
{
  \"title\": \"A clear, catchy headline. Max 10 words.\",
  \"html_content\": \"The full article content in raw HTML. Do NOT use markdown. Ensure it is clean, valid HTML.\",
  \"category\": \"{$category}\",
  \"suggested_cover_query\": \"1 to 3 short conceptual TECH words for Unsplash. NEVER use brand names with literal meanings (e.g., 'apple', 'steam'). Use concepts like 'smartphone', 'gaming', 'robotics'.\"
}";

        $result = $this->callGemini($prompt, true);

        if (empty($result) || !isset($result['html_content'])) {
            throw new \App\Exceptions\GenerationException("Gemini / OpenRouter fallback returned empty or invalid JSON structure.");
        }

        $this->validateGeneratedContent([
            'title' => $result['title'] ?? '',
            'html_content' => $result['html_content'],
        ], $category);

        return [
            'title' => $result['title'] ?? "The Future of {$category}",
            'html_content' => $result['html_content'],
            'category' => $result['category'] ?? $category,
            'suggested_cover_query' => $result['suggested_cover_query'] ?? null,
        ];
    }

    /**
     * Generate a Daily Brief summarizing the day's top tech news.
     */
    public function generateDailyBrief(array $newsItems): string
    {
        if ($this->isQuotaExhausted() || empty($newsItems)) {
            return "The intelligence pipeline is resting. Check back later for the latest tech signals.";
        }

        // Take only top 5 to keep the prompt focused
        $topNews = array_slice($newsItems, 0, 5);
        $context = implode("\n", array_map(function ($n) {
            $source = $n['source'] ?? 'News';
            return "- [{$source}] {$n['title']}: {$n['description']}";
        }, $topNews));

        $prompt = "You are the Editor-in-Chief of a TL;DR tech news site. 
Based on these top headlines from today:

{$context}

Write a punchy, engaging 'Daily Brief' summarizing the most important trends or events from these headlines. 
Keep it to exactly 2 short paragraphs. 
Tone: Entertaining, insightful, no-fluff. Like a quick update to a developer friend.
Do NOT use markdown code fences. Just return the text.";

        return $this->callGemini($prompt, false);
    }

    /**
     * Generate article metadata: summary, seo description, tags.
     */
    public function generateArticleMeta(string $title, string $content): array
    {
        if ($this->isQuotaExhausted()) return [];
        
        $excerpt = substr(strip_tags($content), 0, 500);

        $prompt = "Given this article titled \"{$title}\" with content starting: \"{$excerpt}...\"

Generate metadata as a JSON object (no markdown fences):
{
  \"summary\": \"A compelling 2-sentence executive summary for the article\",
  \"meta_description\": \"A 155-character max SEO meta description\",
  \"seo_keywords\": \"comma, separated, seo, keywords\",
  \"tags\": [\"tag1\", \"tag2\", \"tag3\", \"tag4\"]
}

Make the summary intriguing — it will be shown as a preview. Tags should be developer-relevant topics.";

        $result = $this->callGemini($prompt, true);

        $this->validateGeneratedContent([
            'summary' => $result['summary'] ?? '',
            'meta_description' => $result['meta_description'] ?? '',
        ], $title);

        return [
            'summary' => $result['summary'] ?? '',
            'meta_description' => $result['meta_description'] ?? '',
            'seo_keywords' => $result['seo_keywords'] ?? '',
            'tags' => $result['tags'] ?? [],
        ];
    }

    /**
     * Regenerate an article draft incorporating user feedback.
     */
    public function regenerateDraft(string $title, string $ideaPrompt, string $feedback, string $previousDraft): string
    {
        $excerpt = substr(strip_tags($previousDraft), 0, 500);

        $prompt = "You are rewriting a tech article that the editor wasn't satisfied with.

ARTICLE TITLE: {$title}
EDITORIAL BRIEF: {$ideaPrompt}
EDITOR FEEDBACK: {$feedback}

THE PREVIOUS DRAFT (excerpt):
{$excerpt}

Rewrite the article incorporating the editor's feedback. Follow the same HTML formatting rules and strict guidelines:
- BANNED HEADINGS: You are strictly FORBIDDEN from using generic, repetitive, or filler subheadings such as 'Why It's Important', 'Why It Matters', 'Deeper Analysis', 'Deep Dive', 'Conclusion', or their exact translations or equivalents.
- DO NOT divide the article into multiple rigid analytical sections that repeat the same information. Every single sentence and bullet point must add NEW, distinct information.
- Write the article so it is incredibly easy to scan, using this exact layout:
  1. **Intro**: A direct, punchy 1-2 sentence paragraph explaining exactly *what* happened, *who* is involved, and *when*. Start directly with the breaking news. Do NOT use any heading for this paragraph.
  2. **Details (Bulleted List)**: A bulleted list (`<ul>` containing 3 to 5 `<li>` elements) breaking down the key specs, facts, numbers, or timeline of the event. Bold the first 2-3 words of each bullet point to make it highly scannable.
  3. **Consequence/Next Steps**: A final short paragraph (2-3 sentences max) explaining the immediate consequence or what happens next. Do NOT use any subheading for this final paragraph.
- Under NO circumstances should you use more than one `<h2>` heading in the entire article, and only use it if it describes a highly specific, contextual aspect of the details (e.g., `<h2>Specs and Pricing</h2>`). Never use generic headings.
- CRITICAL LEGAL RULE: You MUST completely remove any author names, 'IMAGE CREDITS:', 'contributed reporting from', 'TechCrunch', or promotional text from the article. Do not include watermarks or credits.
- MAXIMUM LENGTH: 300 words.
- Address the editor's feedback directly in your rewrite.
- Output ONLY raw HTML, no markdown fences.

Output ONLY the HTML content.";

        return $this->callGemini($prompt, false);
    }

    /**
     * Perform a specific editor action (continue, summarize, etc.)
     */
    public function editorAction(string $action, string $text): string
    {
        $prompts = [
            'continue' => "Write the next 2 journalistic paragraphs following this: {$text}",
            'summarize' => "Summarize this into one punchy sentence: {$text}",
            'professional' => "Rewrite this to sound like a senior editor at Wired: {$text}",
            'fix_grammar' => "Fix grammar and flow while maintaining the bold tone: {$text}"
        ];
        return $this->callGemini($prompts[$action] ?? $prompts['continue'], false);
    }

    /**
     * Translate an article to a target language.
     * Throws an exception on quota exhaustion to notify calling jobs.
     */
    public function translateArticle(string $title, string $summary, string $content, string $targetLocale): array
    {
        $this->ensureQuotaNotExhausted();

        $languages = [
            'en' => 'English',
            'es' => 'Spanish',
            'pt' => 'Portuguese',
        ];

        $targetLanguage = $languages[$targetLocale] ?? 'English';

        $prompt = "You are a senior tech journalist and localization editor for an elite publication like Xataka or Wired.
Translate and adapt the following tech article into natural, native, engaging {$targetLanguage}.

EDITORIAL LOCALIZATION GUIDELINES:
- WRITE LIKE A NATIVE JOURNALIST: Adapt the phrasing so it sounds like an original article written from scratch in {$targetLanguage} by a seasoned tech journalist. Talk directly to the reader with clarity, rhythm, and authority.
- BANNED TRANSLATION CLICHES & LITERAL CALQUES:
  * NEVER translate 'in a troubling development' to 'en un desarrollo inquietante'. Use natural journalism ('El problema es especialmente serio porque...', 'La situación ha generado alarma en la comunidad de...').
  * NEVER translate 'stark reminder' to 'recordatorio contundente' or uppercase 'RECORDatorio'.
  * NEVER use corporate preachiness ('las empresas no pueden permitirse...', 'las organizaciones deben elevar la seguridad a una función crítica').
  * Ensure smooth sentence transitions, rich tech terminology in natural Spanish/Portuguese, and flawless grammar.
- PRESERVE HTML & STRUCTURE:
  * Preserve all HTML tags (`<h2>`, `<h3>`, `<p>`, `<ul>`, `<li>`, `<strong>`, `<em>`, `<a>`, `<img>`, `<figure>`, `<figcaption>`, `<blockquote>`) exactly intact.
  * Translate all body text, figure captions, and link anchor text, but keep tag names and attributes (`href`, `src`, `class`, `alt`) intact.
- CRITICAL ANTI-PLACEHOLDER RULE: Translate the actual full text provided below. Never return placeholder strings.

INPUT ARTICLE TO TRANSLATE:
<input_title>
{$title}
</input_title>

<input_summary>
{$summary}
</input_summary>

<input_content>
{$content}
</input_content>

OUTPUT FORMAT:
Return ONLY a valid JSON object with the exact keys \"title\", \"summary\", \"content\" (no markdown fences, no explanation):
{
  \"title\": \"[Natural {$targetLanguage} translated headline]\",
  \"summary\": \"[Engaging {$targetLanguage} translated summary]\",
  \"content\": \"[Full, natural {$targetLanguage} translated HTML content]\"
}";

        $result = $this->callGemini($prompt, true);

        if (empty($result) || empty($result['title']) || empty($result['content'])) {
             throw new \RuntimeException("Translation to {$targetLanguage} failed: Invalid response or empty fields.");
        }

        $translated = [
            'title' => (string) $result['title'],
            'summary' => isset($result['summary']) ? (string) $result['summary'] : null,
            'content' => (string) $result['content'],
        ];

        if (\App\Models\Article::isInvalidTranslation($translated, $content)) {
            throw new \RuntimeException("Translation to {$targetLanguage} returned invalid/placeholder content.");
        }

        return $translated;
    }

    /**
     * AI QA: Polishes raw article HTML to fix broken markdown fences and improve journalistic tone.
     */
    public function polishArticleHtml(string $currentHtml): string
    {
        $prompt = "Act as the final copy editor for a mainstream tech news site.
        I am giving you an article represented in HTML. It was previously generated by an AI and might have formatting errors, markdown fences inside the HTML, or overly complex vocabulary.
        
        YOUR JOB:
        1. Fix any broken HTML tags.
        2. Remove any markdown code fences (like ```html) from the output.
        3. SIMPLIFY THE WRITING: Ensure the text uses extremely simple, everyday English. Remove any 'verbal vomit', corporate jargon, or complicated words. If a sentence is too long or complex, break it down. It should be easy for anyone to understand.
        4. NEVER change the core facts. Just make it clearer, simpler, and more natural.
        5. STRICTLY REMOVE GENERIC/REPETITIVE SECTIONS & HEADINGS: Scan for and completely strip out any generic analysis headings like 'Why It's Important', 'Why It Matters', 'Deeper Analysis', 'Deep Dive', 'Conclusion' (or their exact translations/synonyms like 'Por qué es Importante', 'El Análisis Más Profundo', 'Conclusión'). Remove these headings, and merge their paragraph content smoothly into the rest of the text as simple, clean paragraphs or bullet points to avoid repetitive AI slop.
        
        ARTICLE HTML:
        {$currentHtml}
        
        CRITICAL: Return ONLY the raw completely corrected HTML string. Do not wrap it in markdown fences.";

        $result = $this->callGemini($prompt, false);
        return trim((string) $result);
    }

    /**
     * Helper to perform a raw prompt and strictly expect JSON back.
     * Used by internal services like FactCheckService.
     */
    public function askJson(string $prompt): array
    {
        $result = $this->callGemini($prompt, true);
        return is_array($result) ? $result : [];
    }

    public function upgradeLegacyArticle(\App\Models\Article $article): array
    {
        if ($this->isQuotaExhausted()) return [];

        $prompt = "You are a Senior Tech Analyst and Editor for techynews.lat. We have an old, brief, and basic news article that needs to be UPGRADED to meet our new high-quality Editorial Standards (E-E-A-T).

ORIGINAL ARTICLE TITLE: {$article->title}
ORIGINAL CONTENT:
{$article->content}

Your job is to rewrite and expand this article.
CRITICAL WRITING RULES (FOR ADSENSE APPROVAL & AUTHORITY):
- CRITICAL LANGUAGE RULE: The output MUST be entirely in English.
- ADDED VALUE & OPINION: You MUST inject expert analysis, historical context, and 'Why this matters'. Do not just rewrite the facts. Add professional commentary.
- MANDATORY SECTION: You MUST include an `<h2>` heading titled \"The TechyNews Take\" or \"Market Impact\" with your deep analysis.
- MINIMUM LENGTH: Target between 450 and 600 words. Expand on the original details meaningfully.
- The 'article_body' MUST be valid HTML.

Return ONLY a JSON object with the keys: \"title\" (you can keep the same or improve it slightly), \"article_body\".";

        $result = $this->callGemini($prompt, true);
        
        if (!is_array($result) || empty($result['article_body'])) {
            throw new \App\Exceptions\GenerationException("Failed to upgrade legacy article.");
        }

        return $result;
    }

    /**
     * Call AI API for conversational messages (via OpenRouter).
     * Returns the text response or a user-friendly error.
     */
    private function callGeminiConversational(array $messages): string
    {
        try {
            return $this->callOpenRouterFallback($messages, false);
        } catch (\Exception $e) {
            Log::warning("OpenRouter conversational failed: " . $e->getMessage() . " - Attempting Native Gemini Fallback");
            
            if (config('services.gemini.api_key')) {
                try {
                    return $this->callNativeGeminiFallback($messages, false);
                } catch (\Exception $e2) {
                    Log::error("Native Gemini Fallback also failed: " . $e2->getMessage() . " - Attempting Groq Fallback");
                }
            }
            
            if (config('services.groq.api_key')) {
                try {
                    return $this->callGroqFallback($messages, false);
                } catch (\Exception $e3) {
                    Log::error("Groq Fallback also failed: " . $e3->getMessage());
                }
            }
            
            throw new \RuntimeException('AI API is currently resting or unavailable. Please try again later.');
        }
    }

    /**
     * Call AI API for single-prompt requests (via OpenRouter or Native Fallback).
     */
    private function callGemini(string $prompt, bool $expectJson = false)
    {
        $this->ensureApiKey();
        
        // PRE-GENERATION VALIDATION: Prevent garbage generation if context is too short.
        if (strlen(trim($prompt)) < 50) {
            throw new \RuntimeException('Prompt validation failed: content is too short or empty. Generating an article from this will result in garbage output.');
        }
        
        try {
            if (config('services.openrouter.api_key') || env('OPEN_ROUTER_API_KEY') || env('OPENROUTER_API_KEY')) {
                return $this->callOpenRouterFallback($prompt, $expectJson);
            }
            throw new \Exception("OpenRouter API key is missing. Skipping to native fallback.");
        } catch (\Exception $e) {
            Log::warning("OpenRouter API failed: " . $e->getMessage() . " - Attempting Native Gemini Fallback");
            
            if (config('services.gemini.api_key')) {
                try {
                    return $this->callNativeGeminiFallback($prompt, $expectJson);
                } catch (\Exception $e2) {
                    Log::error("Native Gemini Fallback also failed: " . $e2->getMessage() . " - Attempting Groq Fallback");
                }
            }

            if (config('services.groq.api_key')) {
                try {
                    return $this->callGroqFallback($prompt, $expectJson);
                } catch (\Exception $e3) {
                    Log::error("Groq Fallback also failed: " . $e3->getMessage());
                }
            }
            
            throw new \RuntimeException('AI API is currently resting or unavailable. Please try again later.');
        }
    }

    /**
     * Fallback method using OpenRouter API
     */
    private function callOpenRouterFallback($promptOrMessages, bool $expectJson = false)
    {
        $apiKey = $this->apiKey;
        $modelsConfig = config('services.openrouter.models', 'google/gemini-2.5-pro,anthropic/claude-3.5-sonnet,google/gemini-2.5-flash,meta-llama/llama-3.3-70b-instruct:free,qwen/qwen-2.5-72b-instruct:free,mistralai/mistral-nemo:free');
        
        $modelsArray = array_values(array_filter(array_map('trim', explode(',', $modelsConfig))));
        
        // OpenRouter API limits the 'models' array fallback to a maximum of 3 items.
        // We ensure the best available models are tried first, but explicitly append a 
        // free model at the end so it falls back gracefully if the user runs out of credits (402).
        $freeModel = collect($modelsArray)->first(fn($m) => str_ends_with($m, 'free'));
        $finalModels = array_slice($modelsArray, 0, 2);
        
        if ($freeModel && !in_array($freeModel, $finalModels)) {
            $finalModels[] = $freeModel;
        } elseif (count($modelsArray) >= 3 && count($finalModels) < 3) {
            $finalModels[] = $modelsArray[2];
        }
        
        $modelsArray = $finalModels;

        if (is_string($promptOrMessages)) {
            $messages = [['role' => 'user', 'content' => $promptOrMessages]];
        } else {
            $messages = [];
            foreach ($promptOrMessages as $msg) {
                $role = (isset($msg['role']) && $msg['role'] === 'model') ? 'assistant' : 'user';
                $content = $msg['parts'][0]['text'] ?? '';
                $messages[] = ['role' => $role, 'content' => $content];
            }
        }

        $payload = [
            'models' => $modelsArray,
            'messages' => $messages,
            'max_tokens' => 4000,
        ];

        if ($expectJson) {
            $payload['response_format'] = ['type' => 'json_object'];
        }

        $response = Http::timeout(180)
            ->withHeaders([
                'Authorization' => "Bearer {$apiKey}",
                'HTTP-Referer' => config('app.url'),
                'X-Title' => config('app.name'),
            ])
            ->post('https://openrouter.ai/api/v1/chat/completions', $payload);

        $initialContent = $response->successful()
            ? trim((string) ($response->json('choices.0.message.content') ?? ''))
            : '';

        // If OpenRouter fails with 402/429/404/502/503 OR returns 200 with empty content (e.g. reasoning model exhausted tokens),
        // manually iterate through every configured free model (plus live fallbacks).
        if (in_array($response->status(), [402, 429, 404, 502, 503], true) || ($response->successful() && $initialContent === '')) {
            $allFreeModels = array_values(array_filter(
                array_map('trim', explode(',', $modelsConfig)),
                fn ($m) => str_ends_with($m, 'free')
            ));

            $defaultLiveFreeModels = [
                'z-ai/glm-5.3:free',
                'google/gemma-4-26b-a4b-it:free',
                'nvidia/nemotron-3.5-super-vl:free',
                'nvidia/nemotron-3.5-lightning:free',
                'openrouter/free',
            ];
            foreach ($defaultLiveFreeModels as $liveFree) {
                if (! in_array($liveFree, $allFreeModels, true)) {
                    $allFreeModels[] = $liveFree;
                }
            }

            if (! empty($allFreeModels)) {
                Log::warning("OpenRouter HTTP {$response->status()} (or empty content) on initial models. Falling back across free models manually.");
                $alreadyFailedSingleModel = count($modelsArray) === 1 ? $modelsArray[0] : null;

                foreach ($allFreeModels as $fallbackModel) {
                    if ($alreadyFailedSingleModel !== null && $fallbackModel === $alreadyFailedSingleModel) {
                        continue;
                    }

                    $fallbackPayload = $payload;
                    $fallbackPayload['models'] = [$fallbackModel];

                    try {
                        $candidate = Http::timeout(45)
                            ->withHeaders([
                                'Authorization' => "Bearer {$apiKey}",
                                'HTTP-Referer' => config('app.url'),
                                'X-Title' => config('app.name'),
                            ])
                            ->post('https://openrouter.ai/api/v1/chat/completions', $fallbackPayload);

                        $candidateContent = $candidate->successful()
                            ? trim((string) ($candidate->json('choices.0.message.content') ?? ''))
                            : '';

                        if ($candidate->successful() && $candidateContent !== '') {
                            $response = $candidate;
                            Log::info("Successfully generated using free model: {$fallbackModel}");
                            break;
                        }

                        $response = $candidate;
                        Log::warning("Free model {$fallbackModel} failed or returned empty content: " . $candidate->status() . ' ' . substr($candidate->body(), 0, 300));
                    } catch (\Throwable $e) {
                        Log::warning("Free model {$fallbackModel} exception: " . $e->getMessage());
                    }
                }
            }
        }

        if ($response->successful()) {
            $json = $response->json();
            $text = $json['choices'][0]['message']['content'] ?? '';
            
            if ($expectJson) {
                return $this->extractJson($text);
            }
            
            // Track OpenRouter API Usage tokens
            if (isset($json['usage'])) {
                $actualModel = $json['model'] ?? 'openrouter';
                \Illuminate\Support\Facades\DB::table('gemini_logs')->insert([
                    'model_name' => $actualModel,
                    'operation_type' => 'openrouter',
                    'prompt_tokens' => $json['usage']['prompt_tokens'] ?? 0,
                    'completion_tokens' => $json['usage']['completion_tokens'] ?? 0,
                    'total_tokens' => $json['usage']['total_tokens'] ?? 0,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
            return $text;
        }

        throw new \RuntimeException("OpenRouter API Error: " . $response->body());
    }

    /**
     * Fallback to native Google Gemini API if OpenRouter fails.
     */
    private function callNativeGeminiFallback($promptOrMessages, bool $expectJson = false)
    {
        $apiKey = config('services.gemini.api_key');
        if (!$apiKey) {
            throw new \RuntimeException("GEMINI_API_KEY not configured for fallback.");
        }
        
        $contents = [];
        if (is_string($promptOrMessages)) {
            $contents[] = ['parts' => [['text' => $promptOrMessages]]];
        } else {
            foreach ($promptOrMessages as $msg) {
                $role = (isset($msg['role']) && $msg['role'] === 'assistant') ? 'model' : 'user';
                $text = $msg['content'] ?? ($msg['parts'][0]['text'] ?? '');
                $contents[] = ['role' => $role, 'parts' => [['text' => $text]]];
            }
        }

        $payload = [
            'contents' => $contents,
            'generationConfig' => [
                'temperature' => 0.7,
                'maxOutputTokens' => 8192,
            ],
            'safetySettings' => [
                ['category' => 'HARM_CATEGORY_DANGEROUS_CONTENT', 'threshold' => 'BLOCK_NONE'],
                ['category' => 'HARM_CATEGORY_HARASSMENT', 'threshold' => 'BLOCK_NONE'],
                ['category' => 'HARM_CATEGORY_HATE_SPEECH', 'threshold' => 'BLOCK_NONE'],
                ['category' => 'HARM_CATEGORY_SEXUALLY_EXPLICIT', 'threshold' => 'BLOCK_NONE'],
            ]
        ];

        if ($expectJson) {
            $payload['generationConfig']['responseMimeType'] = 'application/json';
        }

        $lastError = "";

        foreach ($this->modelFallbackChain as $model) {
            $url = "https://generativelanguage.googleapis.com/v1beta/models/{$model}:generateContent?key={$apiKey}";
            
            $response = Http::timeout(180)
                ->withHeaders([
                    'Content-Type' => 'application/json',
                ])
                ->post($url, $payload);

            if ($response->successful()) {
                Log::info("Successfully generated using Native Gemini Fallback model: {$model}");
                $json = $response->json();
                $text = $json['candidates'][0]['content']['parts'][0]['text'] ?? '';
                
                if ($expectJson) {
                    return $this->extractJson($text);
                }
                return $text;
            }

            $lastError = $response->body();
            Log::warning("Native Gemini Fallback model {$model} failed: " . $response->status() . " " . $lastError);
            
            if ($response->status() === 429) {
                // Wait briefly before trying the next model to help clear rate limit windows
                sleep(5);
            }
        }
        
        throw new \RuntimeException("Native Gemini API Error (All fallback models exhausted): " . $lastError);
    }

    /**
     * Fallback to Groq API.
     */
    private function callGroqFallback($promptOrMessages, bool $expectJson = false)
    {
        $apiKey = config('services.groq.api_key');
        if (!$apiKey) {
            throw new \RuntimeException("GROQ_API_KEY not configured for fallback.");
        }

        $modelsConfig = (string) config('services.groq.models', 'openai/gpt-oss-120b,qwen/qwen3.8-27b,openai/gpt-oss-20b');
        $models = array_values(array_filter(array_map('trim', explode(',', $modelsConfig))));
        if (empty($models)) {
            $models = ['openai/gpt-oss-120b', 'qwen/qwen3.8-27b', 'openai/gpt-oss-20b'];
        }

        if (is_string($promptOrMessages)) {
            $messages = [['role' => 'user', 'content' => $promptOrMessages]];
        } else {
            $messages = [];
            foreach ($promptOrMessages as $msg) {
                if (isset($msg['role']) && isset($msg['parts'])) {
                    $messages[] = [
                        'role' => $msg['role'] === 'model' ? 'assistant' : 'user',
                        'content' => is_array($msg['parts']) ? ($msg['parts'][0]['text'] ?? '') : $msg['parts']
                    ];
                } else {
                    $messages[] = [
                        'role' => ($msg['role'] ?? 'user') === 'model' ? 'assistant' : ($msg['role'] ?? 'user'),
                        'content' => $msg['content'] ?? ''
                    ];
                }
            }
        }

        $basePayload = [
            'messages' => $messages,
            'temperature' => 0.7,
        ];

        if ($expectJson) {
            $basePayload['response_format'] = ['type' => 'json_object'];
            $lastIndex = count($messages) - 1;
            $messages[$lastIndex]['content'] .= "\n\nYou must output ONLY valid JSON.";
            $basePayload['messages'] = $messages;
        }

        $lastError = 'No Groq models attempted.';
        foreach ($models as $model) {
            $payload = array_merge(['model' => $model], $basePayload);

            try {
                $response = Http::withHeaders([
                    'Authorization' => 'Bearer ' . $apiKey,
                    'Content-Type' => 'application/json',
                ])->timeout(45)->post('https://api.groq.com/openai/v1/chat/completions', $payload);

                if ($response->successful()) {
                    $text = trim((string) ($response->json('choices.0.message.content') ?? ''));
                    if ($text === '') {
                        $lastError = "Groq model {$model} returned empty content.";
                        Log::warning($lastError);
                        continue;
                    }

                    Log::info("Successfully generated using Groq Fallback model: {$model}");

                    if ($expectJson) {
                        try {
                            return $this->extractJson($text);
                        } catch (\Exception $e) {
                            $lastError = "Groq JSON extraction failed ({$model}): " . $e->getMessage();
                            Log::warning($lastError . " Text: " . substr($text, 0, 100));
                            continue;
                        }
                    }

                    return $text;
                }

                $lastError = "Groq model {$model} failed: " . $response->status() . " " . substr($response->body(), 0, 300);
                Log::warning($lastError);
            } catch (\Throwable $e) {
                $lastError = "Groq model {$model} exception: " . $e->getMessage();
                Log::warning($lastError);
            }
        }

        throw new \RuntimeException("Groq Fallback failed (all models exhausted): {$lastError}");
    }

    /**
     * Validate that an API key is configured.
     */
    private function ensureApiKey(): void
    {
        if (empty($this->apiKey)) {
            throw new \RuntimeException('GEMINI_API_KEY is not configured.');
        }
    }

    /**
     * Extract a JSON object or array from a text response.
     */
    private function extractJson(string $text): array
    {
        // 1. Remove non-printable characters or Zero Width Spaces that often break JSON
        $text = str_replace(["\u200b", "\ufeff"], '', $text);

        // 2. Simple fallback: find first { and last } (prevents PCRE backtrack limits on huge payloads)
        $firstBrace = strpos($text, '{');
        $lastBrace = strrpos($text, '}');
        if ($firstBrace !== false && $lastBrace !== false && $lastBrace > $firstBrace) {
            $jsonCandidate = substr($text, $firstBrace, $lastBrace - $firstBrace + 1);
            $decoded = json_decode($jsonCandidate, true);
            if (is_array($decoded)) return $decoded;

            // 2b. Repair unescaped double quotes inside HTML tag attributes (e.g. <figure class="my-6">)
            $repaired = $this->repairUnescapedHtmlQuotesInJson($jsonCandidate);
            $decoded = json_decode($repaired, true);
            if (is_array($decoded)) return $decoded;
        }

        // 3. Simple fallback for arrays: find first [ and last ]
        $firstBracket = strpos($text, '[');
        $lastBracket = strrpos($text, ']');
        if ($firstBracket !== false && $lastBracket !== false && $lastBracket > $firstBracket) {
            $jsonArrayCandidate = substr($text, $firstBracket, $lastBracket - $firstBracket + 1);
            $decoded = json_decode($jsonArrayCandidate, true);
            if (is_array($decoded)) return $decoded;
        }

        // 4. Robust balanced extraction for JSON objects {} (smaller payloads)
        if (preg_match('/\{(?:[^{}]|(?R))*\}/s', $text, $matches)) {
            $jsonStr = $matches[0];
            $decoded = json_decode($jsonStr, true);
            if (is_array($decoded)) return $decoded;
        }

        // 5. Robust balanced extraction for JSON arrays [] (smaller payloads)
        if (preg_match('/\[(?:[^\[\]]|(?R))*\]/s', $text, $matches)) {
            $jsonStr = $matches[0];
            $decoded = json_decode($jsonStr, true);
            if (is_array($decoded)) return $decoded;
        }

        // 6. Fallback to basic stripping
        $jsonCandidate = preg_replace('/^```(?:json)?\s*/i', '', $text);
        $jsonCandidate = preg_replace('/\s*```\s*$/', '', $jsonCandidate);
        $jsonCandidate = trim($jsonCandidate);
        $decoded = json_decode($jsonCandidate, true);
        
        if (is_array($decoded)) return $decoded;

        // If all decoding fails, throw an exception so the fallback chain can catch it
        throw new \RuntimeException("GeminiService: Failed to decode JSON. Raw response: " . $text);
    }

    /**
     * Escape unescaped double quotes inside HTML tag attributes embedded in JSON strings
     * (e.g. `<figure class="my-6">` -> `<figure class=\"my-6\">`).
     */
    private function repairUnescapedHtmlQuotesInJson(string $json): string
    {
        return (string) preg_replace_callback(
            '/<[a-zA-Z][a-zA-Z0-9]*(?:\s+[^<>]*)?>/',
            static function (array $matches): string {
                return (string) preg_replace(
                    '/(\s[a-zA-Z0-9_:-]+=)"([^"<>\\\\]*)"/',
                    '$1\\"$2\\"',
                    $matches[0]
                );
            },
            $json
        );
    }

    /**
     * Generate an embedding vector for the given text using gemini-embedding-2.
     * Returns an array of floats (typically 768 dimensions for Gemini).
     */
    public function embedText(string $text): array
    {
        $this->ensureApiKey();

        // Models to try in order of preference
        $embeddingModels = [
            'gemini-embedding-2',
            'text-embedding-004',
            'gemini-embedding-001'
        ];

        foreach ($embeddingModels as $model) {
            try {
                $response = Http::timeout(60)->post(
                    "https://generativelanguage.googleapis.com/v1beta/models/{$model}:embedContent?key={$this->apiKey}",
                    [
                        'model' => "models/{$model}",
                        'content' => [
                            'parts' => [
                                ['text' => $text]
                            ]
                        ]
                    ]
                );

                if ($response->successful()) {
                    return $response->json()['embedding']['values'] ?? [];
                }

                $status = $response->status();
                if ($status === 404 || $status === 400 || $status === 429) {
                    Log::warning("Gemini Embedding: Model '{$model}' failed ({$status}). Cascading to next model.");
                    continue;
                }

                Log::error("Gemini Embedding Error on model '{$model}': " . $response->body());
                // For other errors, we still try the next model just in case it's a model-specific outage
            } catch (\Exception $e) {
                Log::warning("Gemini Embedding Connection Error on model '{$model}': " . $e->getMessage());
                // Try next model
            }
        }

        Log::error("All Gemini embedding models failed.");
        return [];
    }

    /**
     * Check multiple fields for common AI failure patterns and prompt leaks.
     */
    private function validateGeneratedContent(array $fields, string $context = ''): void
    {
        $garbagePatterns = [
            'Failed to generate content',
            'Rewrite this article',
            'original topic but enforcing strict rules',
            'current summary',
            'editorial brief',
            'I cannot fulfill',
            'As an AI model',
            'is resting or unavailable',
            'Quota exhausted',
            'Internal Server Error'
        ];

        foreach ($fields as $key => $value) {
            if (!is_string($value)) continue;

            foreach ($garbagePatterns as $pattern) {
                if (stripos($value, $pattern) !== false) {
                    Log::warning("Gemini Integrity Warning: Pattern '{$pattern}' found in field '{$key}' for context '{$context}'.");
                    throw new \App\Exceptions\GenerationException("Gemini returned garbage/error content or prompt leak in field '{$key}'.");
                }
            }
        }
    }

    /**
     * Convert TipTap/ProseMirror JSON structure to raw HTML.
     */
    public function tipTapToHtml(array $node): string
    {
        if (!isset($node['type'])) {
            return '';
        }

        if ($node['type'] === 'text') {
            $text = $node['text'] ?? '';
            if (isset($node['marks'])) {
                foreach ($node['marks'] as $mark) {
                    if ($mark['type'] === 'bold') {
                        $text = "<strong>{$text}</strong>";
                    }
                    if ($mark['type'] === 'italic') {
                        $text = "<em>{$text}</em>";
                    }
                    if ($mark['type'] === 'code') {
                        $text = "<code>{$text}</code>";
                    }
                    if ($mark['type'] === 'link' && isset($mark['attrs']['href'])) {
                        $text = "<a href=\"{$mark['attrs']['href']}\">{$text}</a>";
                    }
                }
            }
            return $text;
        }

        $html = '';
        if (isset($node['content']) && is_array($node['content'])) {
            foreach ($node['content'] as $child) {
                $html .= $this->tipTapToHtml($child);
            }
        }

        switch ($node['type']) {
            case 'doc':
                return $html;
            case 'paragraph':
                return "<p>{$html}</p>\n";
            case 'heading':
                $level = $node['attrs']['level'] ?? 2;
                return "<h{$level}>{$html}</h{$level}>\n";
            case 'bulletList':
                return "<ul>\n{$html}</ul>\n";
            case 'orderedList':
                return "<ol>\n{$html}</ol>\n";
            case 'listItem':
                return "<li>{$html}</li>\n";
            case 'blockquote':
                return "<blockquote>\n<p>{$html}</p>\n</blockquote>\n";
            case 'codeBlock':
                $language = $node['attrs']['language'] ?? '';
                return "<pre><code class=\"language-{$language}\">{$html}</code></pre>\n";
            case 'horizontalRule':
                return "<hr />\n";
            case 'hardBreak':
                return "<br />\n";
            default:
                return $html;
        }
    }
}
