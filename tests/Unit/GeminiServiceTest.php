<?php

namespace Tests\Unit;

use App\Services\GeminiService;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class GeminiServiceTest extends TestCase
{
    /** @test */
    public function it_throws_when_api_key_is_missing()
    {
        config(['services.gemini.api_key' => '']);
        config(['services.openrouter.api_key' => '']);
        config(['services.groq.api_key' => '']);

        $service = new GeminiService();

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('AI API is currently resting or unavailable. Please try again later.');

        $service->generateDraft('Test Title', 'Test prompt', []);
    }

    /** @test */
    public function it_generates_ideas_from_news_items()
    {
        config(['services.gemini.api_key' => 'test-key']);

        Http::fake([
            'openrouter.ai/*' => Http::response([
                'choices' => [['message' => ['content' => '[{"title": "Test Idea", "prompt": "An editorial brief"}]']]]
            ], 200)
        ]);

        $service = new GeminiService();
        $ideas = $service->generateIdeas([
            ['title' => 'News 1', 'description' => 'Desc 1', 'source' => 'Test']
        ]);

        $this->assertIsArray($ideas);
        $this->assertNotEmpty($ideas);
        $this->assertArrayHasKey('title', $ideas[0]);
        $this->assertEquals('Test Idea', $ideas[0]['title']);
    }

    /** @test */
    public function it_returns_fallback_ideas_when_news_is_empty()
    {
        config(['services.gemini.api_key' => 'test-key']);

        $service = new GeminiService();
        $ideas = $service->generateIdeas([]);

        $this->assertIsArray($ideas);
        $this->assertEmpty($ideas);
    }

    /** @test */
    public function it_generates_a_draft_article_as_array()
    {
        config(['services.gemini.api_key' => 'test-key']);

        Http::fake([
            'openrouter.ai/*' => Http::response([
                'choices' => [['message' => ['content' => '{"title": "Refactored Title", "twitter_tldr": "Short summary", "article_body": "<p>Content ' . str_repeat('more content ', 30) . '</p>", "main_category": "Artificial Intelligence"}']]]
            ], 200)
        ]);

        $service = new GeminiService();
        $draft = $service->generateDraft('Test Title', 'A test prompt', []);

        $this->assertIsArray($draft);
        $this->assertEquals('Refactored Title', $draft['title']);
        $this->assertEquals('Short summary', $draft['twitter_tldr']);
        $this->assertEquals('Artificial Intelligence', $draft['main_category']);
    }

    /** @test */
    public function it_regenerates_draft_with_feedback()
    {
        config(['services.gemini.api_key' => 'test-key']);

        Http::fake([
            'openrouter.ai/*' => Http::response([
                'choices' => [['message' => ['content' => '<h2>Improved Article</h2><p>Revised content.</p>']]]
            ], 200)
        ]);

        $service = new GeminiService();
        $draft = $service->regenerateDraft(
            'Test Title',
            'A test prompt',
            'Make it shorter',
            '<h2>Old Article</h2><p>Old content.</p>'
        );

        $this->assertIsString($draft);
        $this->assertStringContainsString('<h2>Improved Article</h2>', $draft);
    }

    /** @test */
    public function it_generates_article_meta()
    {
        config(['services.gemini.api_key' => 'test-key']);

        Http::fake([
            'openrouter.ai/*' => Http::response([
                'choices' => [['message' => ['content' => '{"summary": "A great article", "meta_description": "SEO desc", "seo_keywords": "ai, tech", "tags": ["ai", "tech"]}']]]
            ], 200)
        ]);

        $service = new GeminiService();
        $meta = $service->generateArticleMeta('Test Title', '<p>Some content here</p>');

        $this->assertIsArray($meta);
        $this->assertEquals('A great article', $meta['summary']);
        $this->assertEquals('SEO desc', $meta['meta_description']);
        $this->assertIsArray($meta['tags']);
    }

    /** @test */
    public function it_handles_gemini_api_errors_gracefully_by_throwing_on_non_json_requests()
    {
        config(['services.gemini.api_key' => 'test-key']);

        Http::fake([
            'openrouter.ai/*' => Http::response(['error' => 'Bad request'], 400)
        ]);

        $service = new GeminiService();

        $this->expectException(\RuntimeException::class);
        // regenerateDraft calls callGemini with expectJson = false, so it should throw
        $service->regenerateDraft('Test', 'Prompt', 'Feedback', 'Old');
    }

    /** @test */
    public function it_generates_daily_brief()
    {
        config(['services.gemini.api_key' => 'test-key']);

        Http::fake([
            'openrouter.ai/*' => Http::response([
                'choices' => [['message' => ['content' => 'This is a daily brief summary.']]]
            ], 200)
        ]);

        $service = new GeminiService();
        $brief = $service->generateDailyBrief([
            ['title' => 'News 1', 'description' => 'Desc 1', 'source' => 'Test']
        ]);

        $this->assertIsString($brief);
        $this->assertEquals('This is a daily brief summary.', $brief);
    }

    /** @test */
    public function it_extracts_json_from_markdown_fenced_response()
    {
        config(['services.gemini.api_key' => 'test-key']);

        Http::fake([
            'openrouter.ai/*' => Http::response([
                'choices' => [['message' => ['content' => "```json\n{\"summary\": \"test\", \"meta_description\": \"desc\", \"seo_keywords\": \"kw\", \"tags\": [\"t1\"]}\n```"]]]
            ], 200)
        ]);

        $service = new GeminiService();
        $meta = $service->generateArticleMeta('Test', '<p>Content</p>');

        $this->assertEquals('test', $meta['summary']);
    }

    /** @test */
    public function it_converts_tiptap_json_to_html()
    {
        $json = [
            'type' => 'doc',
            'content' => [
                [
                    'type' => 'heading',
                    'attrs' => ['level' => 2],
                    'content' => [['type' => 'text', 'text' => 'Hello World']]
                ],
                [
                    'type' => 'paragraph',
                    'content' => [
                        ['type' => 'text', 'text' => 'This is '],
                        ['type' => 'text', 'marks' => [['type' => 'bold']], 'text' => 'bold'],
                        ['type' => 'text', 'text' => ' and '],
                        ['type' => 'text', 'marks' => [['type' => 'italic']], 'text' => 'italic'],
                        ['type' => 'text', 'text' => '.']
                    ]
                ]
            ]
        ];

        $service = new GeminiService();
        $html = $service->tipTapToHtml($json);

        $this->assertStringContainsString('<h2>Hello World</h2>', $html);
        $this->assertStringContainsString('<p>This is <strong>bold</strong> and <em>italic</em>.</p>', $html);
    }

    /** @test */
    public function it_translates_article_successfully()
    {
        config(['services.gemini.api_key' => 'test-key']);
        config(['services.openrouter.api_key' => 'test-key']);

        Http::fake([
            'openrouter.ai/*' => Http::response([
                'choices' => [['message' => ['content' => json_encode([
                    'title' => 'Título de prueba en español',
                    'summary' => 'Resumen ejecutivo de prueba en español',
                    'content' => '<h2>Subtítulo</h2><p>' . str_repeat('Contenido de prueba en español extenso. ', 5) . '</p>'
                ])]]]
            ], 200)
        ]);

        $service = new GeminiService();
        $translated = $service->translateArticle('Test Title', 'Test Summary', '<p>' . str_repeat('English article content here. ', 5) . '</p>', 'es');

        $this->assertIsArray($translated);
        $this->assertEquals('Título de prueba en español', $translated['title']);
        $this->assertStringContainsString('<h2>Subtítulo</h2>', $translated['content']);
    }

    /** @test */
    public function it_rejects_placeholder_translations()
    {
        config(['services.gemini.api_key' => 'test-key']);
        config(['services.openrouter.api_key' => 'test-key']);

        Http::fake([
            'openrouter.ai/*' => Http::response([
                'choices' => [['message' => ['content' => json_encode([
                    'title' => 'título traducido',
                    'summary' => 'resumen traducido',
                    'content' => 'contenido HTML traducido'
                ])]]]
            ], 200)
        ]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('invalid/placeholder content');

        $service = new GeminiService();
        $service->translateArticle('Test Title', 'Test Summary', '<p>' . str_repeat('English article content here. ', 5) . '</p>', 'es');
    }

    /** @test */
    public function it_builds_a_structured_fact_sheet(): void
    {
        config(['services.gemini.api_key' => 'test-key']);

        Http::fake([
            'openrouter.ai/*' => Http::response([
                'choices' => [['message' => ['content' => json_encode([
                    'core_event' => 'PHP2Shell vulnerabilities patched in PHP 8.2-8.5',
                    'actors_and_roles' => [
                        ['entity' => 'Calif & Wiz', 'role' => 'discovered', 'details' => 'Found using AI tools'],
                        ['entity' => 'AWS', 'role' => 'detected in wild', 'details' => 'Observed on MadPot honeypots']
                    ],
                    'key_numbers' => [
                        ['number' => '69.3%', 'scope' => 'servers using PHP per W3Techs', 'context' => 'large blast radius']
                    ],
                    'affected_systems_and_versions' => '5.4 through 8.5',
                    'technical_cause' => 'Out of memory handling',
                    'real_world_impact' => ['Overheid.nl taken offline'],
                    'actionable_steps' => ['Upgrade to 8.2.25 or 8.3.13'],
                    'unverified_or_investigating' => 'Identity of October 17 attackers'
                ])]]]
            ], 200)
        ]);

        $service = new GeminiService();
        $sheet = $service->buildFactSheet('PHP Vulnerability', 'Sample research dossier text');

        $this->assertIsArray($sheet);
        $this->assertEquals('PHP2Shell vulnerabilities patched in PHP 8.2-8.5', $sheet['core_event']);
        $this->assertCount(2, $sheet['actors_and_roles']);
        $this->assertEquals('69.3%', $sheet['key_numbers'][0]['number']);
    }

    /** @test */
    public function it_generates_an_exploratory_article(): void
    {
        config(['services.gemini.api_key' => 'test-key']);

        Http::fake([
            'openrouter.ai/*' => Http::response([
                'choices' => [['message' => ['content' => json_encode([
                    'title' => 'Critical PHP Flaws Exploited in the Wild',
                    'twitter_tldr' => 'Fallas críticas en PHP explotadas antes del parche.',
                    'article_body' => '<h2>Honeypots detect exploitation</h2><p>Article narrative text with concrete facts.</p>',
                    'suggested_image' => 'server',
                    'main_category' => 'Cybersecurity'
                ])]]]
            ], 200)
        ]);

        $service = new GeminiService();
        $article = $service->generateExploratoryArticle('PHP Vulnerability', [
            'core_event' => 'Patches released'
        ]);

        $this->assertIsArray($article);
        $this->assertEquals('Critical PHP Flaws Exploited in the Wild', $article['title']);
        $this->assertStringContainsString('<h2>Honeypots detect exploitation</h2>', $article['article_body']);
    }

    public function test_it_repairs_unescaped_html_attribute_quotes_in_json_translation_response(): void
    {
        config(['services.gemini.api_key' => 'test-key']);

        $malformedJson = <<<'JSON'
{
  "title": "1Password revela los detalles del incidente",
  "summary": "Resumen de prueba sobre el incidente de seguridad.",
  "content": "<p>Primer párrafo del artículo traducido con suficiente contenido.</p><figure class="my-6"><img src=\"https://example.com/img.jpg\" alt=\"Ilustración\" class=\"w-full\"></figure><p>Segundo párrafo.</p>"
}
JSON;

        Http::fake([
            'openrouter.ai/*' => Http::response([
                'choices' => [['message' => ['content' => $malformedJson]]]
            ], 200)
        ]);

        $service = new GeminiService();
        $result = $service->translateArticle(
            '1Password shares details about November security incident',
            'Original summary',
            '<p>Original content</p>',
            'es'
        );

        $this->assertEquals('1Password revela los detalles del incidente', $result['title']);
        $this->assertStringContainsString('<figure class="my-6">', $result['content']);
    }

    public function test_it_falls_back_to_other_openrouter_free_models_on_429_rate_limit(): void
    {
        config([
            'services.openrouter.api_key' => 'test-or-key',
            'services.openrouter.models' => 'google/gemma-4-31b-it:free,meta-llama/llama-3.3-70b-instruct:free,openrouter/free',
            'services.gemini.api_key' => '',
        ]);

        Http::fake([
            'openrouter.ai/*' => Http::sequence()
                ->push(['error' => ['code' => 429, 'message' => 'rate-limited upstream']], 429)
                ->push(['error' => ['code' => 429, 'message' => 'gemma still rate-limited']], 429)
                ->push(['choices' => [['message' => ['content' => json_encode([
                    'title' => 'Título traducido con Llama',
                    'summary' => 'Resumen de prueba',
                    'content' => '<p>Contenido traducido correctamente con fallback gratuito.</p>',
                ])]]]], 200),
        ]);

        $service = new GeminiService();
        $result = $service->translateArticle('Test Title', 'Test Summary', '<p>Test Body</p>', 'es');

        $this->assertEquals('Título traducido con Llama', $result['title']);
        Http::assertSentCount(3);
    }
}
