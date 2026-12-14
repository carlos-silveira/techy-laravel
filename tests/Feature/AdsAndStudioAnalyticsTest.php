<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Article;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AdsAndStudioAnalyticsTest extends TestCase
{
    use RefreshDatabase;

    private const HUMAN_UA = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36';

    public function test_sponsor_frame_serves_dynamic_adsterra_script_and_is_not_tracked_as_page_view(): void
    {
        $response = $this->withServerVariables(['HTTP_USER_AGENT' => self::HUMAN_UA])
            ->get('/sponsor-frame/728x90');

        $response->assertOk();
        $response->assertHeader('X-Frame-Options', 'SAMEORIGIN');
        $response->assertSee('window.atOptions', false);
        $response->assertSee('www.highrevenueformat.com', false);
        $response->assertSee('5351e97c7fa92861020cea171d210f37', false);
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));

        // Sponsor iframes must never pollute page_views
        $this->assertDatabaseCount('page_views', 0);

        // Unknown slot returns 404
        $this->get('/sponsor-frame/invalid')->assertNotFound();
    }

    public function test_track_page_view_ignores_404s_studio_routes_and_authenticated_admins(): void
    {
        // 404 probe with spoofed browser UA must not be tracked
        $this->withServerVariables(['HTTP_USER_AGENT' => self::HUMAN_UA])
            ->get('/wp-login.php')
            ->assertNotFound();

        $this->assertDatabaseCount('page_views', 0);

        // Authenticated admin visiting public page or studio must not be tracked
        $user = User::factory()->create();
        $this->actingAs($user)
            ->withServerVariables(['HTTP_USER_AGENT' => self::HUMAN_UA])
            ->get('/studio')
            ->assertOk();

        $this->assertDatabaseCount('page_views', 0);
    }

    public function test_js_confirm_beacon_marks_page_view_as_js_verified(): void
    {
        Article::forceCreate([
            'title' => 'AI Breakthrough',
            'slug' => 'ai-breakthrough',
            'content' => '<p>Story content</p>',
            'status' => 'published',
        ]);

        // 1. Real visitor loads the article (TrackPageView records unverified hit)
        $this->withServerVariables(['HTTP_USER_AGENT' => self::HUMAN_UA])
            ->get('/article/ai-breakthrough')
            ->assertOk();

        $view = DB::table('page_views')->latest('id')->first();
        $this->assertNotNull($view);
        $this->assertNull($view->js_verified_at);

        // 2. Browser JS fires /api/pv/confirm in the same session
        $response = $this->withServerVariables(['HTTP_USER_AGENT' => self::HUMAN_UA])
            ->postJson('/api/pv/confirm', ['path' => '/article/ai-breakthrough']);

        $response->assertOk()->assertJson(['recorded' => true]);

        $updated = DB::table('page_views')->where('id', $view->id)->first();
        $this->assertNotNull($updated->js_verified_at);
    }

    public function test_studio_analytics_does_not_load_full_articles_and_counts_only_js_verified_views(): void
    {
        Cache::flush();
        Http::fake();

        $user = User::factory()->create();

        Article::forceCreate([
            'title' => 'Heavy Article',
            'slug' => 'heavy-article',
            'content' => '<p>' . str_repeat('Long HTML body ', 200) . '</p>',
            'status' => 'published',
        ]);

        // 1 unverified raw server hit (e.g. spoofed scraper without JS)
        DB::table('page_views')->insert([
            'url' => 'https://techynews.lat/article/heavy-article',
            'session_id' => 'scraper-session',
            'ip_address' => 'hash-scraper',
            'user_agent' => self::HUMAN_UA,
            'is_bot' => false,
            'js_verified_at' => null,
            'engaged_at' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // 1 JS-verified real human view
        DB::table('page_views')->insert([
            'url' => 'https://techynews.lat/article/heavy-article',
            'session_id' => 'human-session',
            'ip_address' => 'hash-human',
            'user_agent' => self::HUMAN_UA,
            'is_bot' => false,
            'js_verified_at' => now(),
            'engaged_at' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $response = $this->actingAs($user)
            ->get('/studio/analytics?period=7d&refresh=1');

        $response->assertOk();

        $page = $response->viewData('page');
        $this->assertEquals('Studio/Analytics/Index', $page['component']);
        $this->assertArrayNotHasKey('articles', $page['props']);
        $this->assertEquals(1, $page['props']['analytics']['summary']['totalViews']);
        $this->assertEquals(2, $page['props']['analytics']['summary']['rawServerHits']);
        $this->assertEquals(1, $page['props']['analytics']['summary']['uniqueVisitors']);

        // Studio Dashboard must match Studio Analytics verified views count
        $studioResponse = $this->actingAs($user)->get('/studio');
        $studioResponse->assertOk();
        $studioPage = $studioResponse->viewData('page');
        $this->assertEquals(1, $studioPage['props']['stats']['total_views_7d']);
        $this->assertEquals(2, $studioPage['props']['stats']['raw_hits_7d']);
    }
}
