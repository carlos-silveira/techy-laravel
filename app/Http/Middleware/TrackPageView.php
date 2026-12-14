<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Illuminate\Support\Facades\DB;
use Stevebauman\Location\Facades\Location;
use App\Services\BotDetector;

class TrackPageView
{
    /**
     * Handle an incoming request.
     *
     * @param  \Closure(\Illuminate\Http\Request): (\Symfony\Component\HttpFoundation\Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        // Only count successful 200 OK page loads (never 404 scanners, 301/302 redirects, or 500s)
        if ($response->getStatusCode() !== 200) {
            return $response;
        }

        // Terminate early for non-navigations (POST/XHR), internal tools, API calls and admins
        if ($this->shouldIgnore($request)) {
            return $response;
        }

        try {
            $ipRaw = $request->ip();
            $userAgent = $request->userAgent();
            $detector = app(BotDetector::class);
            $isBot = $detector->isBot($userAgent);

            // Check if it's an article page
            $articleId = null;
            if ($request->routeIs('articles.show') || $request->is('article/*')) {
                $slug = $request->segment(2);
                if ($slug) {
                    $article = DB::table('articles')->where('slug', $slug)->first(['id']);
                    $articleId = $article?->id;
                }
            }

            // BOTS ARE NOT VIEWS: Never insert bot visits into page_views.
            // Route crawler hits to dedicated crawler_logs table for search engine audit.
            if ($isBot) {
                try {
                    DB::table('crawler_logs')->insert([
                        'crawler_name' => $detector->crawlerName($userAgent) ?? 'Unknown Crawler',
                        'url' => substr($request->fullUrl(), 0, 255),
                        'referrer' => substr($request->headers->get('referer', ''), 0, 255),
                        'ip_address' => hash('sha256', $ipRaw . config('app.key')),
                        'user_agent' => substr((string) $userAgent, 0, 500),
                        'article_id' => $articleId,
                        'created_at' => now(),
                    ]);
                } catch (\Throwable $e) {
                    // Do not block response on crawler logging error
                }

                return $response;
            }

            // Anonymize IP address for human visitors
            $ipHash = hash('sha256', $ipRaw . $userAgent . config('app.key'));

            // Lookup location for human visitors
            $country = null;
            try {
                if ($position = Location::get($ipRaw)) {
                    $country = $position->countryCode;
                }
            } catch (\Exception $e) {
                // Ignore location errors
            }

            // Real Human View
            DB::table('page_views')->insert([
                'url' => substr($request->fullUrl(), 0, 255),
                'referrer' => substr($request->headers->get('referer', ''), 0, 255),
                'utm_source' => substr($request->query('utm_source', ''), 0, 100),
                'route_name' => $request->route() ? $request->route()->getName() : null,
                'session_id' => $request->session()->getId(),
                'ip_address' => $ipHash,
                'country' => $country,
                'user_agent' => substr((string) $userAgent, 0, 500),
                'is_bot' => false,
                'article_id' => $articleId,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        } catch (\Exception $e) {
            // Silently fail, tracking should never break the main app
            \Illuminate\Support\Facades\Log::warning('Analytics tracker failed: ' . $e->getMessage());
        }

        return $response;
    }

    private function shouldIgnore(Request $request): bool
    {
        // Only count page navigations. POSTs (likes, comments, beacons) are never page views.
        if (! $request->isMethod('GET')) {
            return true;
        }

        // Prefetch requests are not real visits
        if ($request->headers->get('Purpose') === 'prefetch' || $request->headers->get('Sec-Purpose') === 'prefetch') {
            return true;
        }

        // Ignore Inertia partial reloads (they only refresh props, not a new page view)
        if ($request->headers->has('X-Inertia-Partial-Data')) {
            return true;
        }

        // Ignore non-HTML requests (unless it is a full Inertia page visit)
        $accept = strtolower((string) $request->headers->get('Accept', ''));
        if (! $request->headers->has('X-Inertia') && $accept !== '' && ! str_contains($accept, 'text/html') && ! str_contains($accept, '*/*')) {
            return true;
        }

        // Ignore authenticated CMS/admin users
        if ($request->user() !== null) {
            return true;
        }

        // Ignore Admin IP addresses
        $adminIps = array_filter(array_map('trim', explode(',', (string) env('ADMIN_IPS', ''))));
        if (!empty($adminIps) && in_array($request->ip(), $adminIps, true)) {
            return true;
        }

        // Ignore auth/admin/studio panel routes
        if (
            $request->is('studio*')
            || $request->is('dashboard*')
            || $request->is('admin*')
            || $request->is('profile*')
            || $request->is('maintenance*')
            || $request->is('login')
            || $request->is('register')
            || $request->is('forgot-password')
            || $request->is('reset-password*')
        ) {
            return true;
        }

        // Ignore API, analytics JSON, feed, sponsor iframes, and debug/utility routes
        if (
            $request->is('api/*')
            || $request->is('analytics/*')
            || $request->is('articles/*/stats')
            || $request->is('sponsor-frame*')
            || $request->is('sponsors/*')
            || $request->is('feed')
            || $request->is('sitemap.xml')
            || $request->is('robots.txt')
            || $request->is('manifest*')
            || $request->is('sysinfo')
            || $request->is('_m/*')
            || $request->is('_debug/*')
            || $request->is('temp-ssr-log')
        ) {
            return true;
        }

        // Ignore prefetch/lighthouse (internal tools, not real visitors or crawlers)
        $userAgent = strtolower($request->userAgent() ?? '');
        $internalTools = ['lighthouse', 'pagespeed', 'headlesschrome/'];
        foreach ($internalTools as $tool) {
            if (str_contains($userAgent, $tool)) {
                return true;
            }
        }

        // NOTE: Bots are still stored (flagged with is_bot = true) so the dashboard can
        // show crawler activity, but they are excluded from every human metric.

        return false;
    }
}
