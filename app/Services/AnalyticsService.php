<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Article;
use Carbon\Carbon;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Computes Studio Analytics metrics using JS-verified human page views
 * (aligned with Google Analytics 4) without loading full Article payloads.
 */
class AnalyticsService
{
    private const CACHE_TTL_SECONDS = 120;

    public function __construct(
        private readonly AdsterraStatsService $adsterraService,
    ) {
    }

    /**
     * Reusable query scope for JS-verified human page views (excludes non-JS spoofed bots).
     */
    public function applyVerifiedHumanScope(Builder $query): Builder
    {
        $hasJsVerified = Schema::hasColumn('page_views', 'js_verified_at');

        return $query
            ->where('is_bot', false)
            ->where(function (Builder $q) use ($hasJsVerified): void {
                if ($hasJsVerified) {
                    $q->whereNotNull('js_verified_at')
                        ->orWhereNotNull('engaged_at');
                } else {
                    $q->whereNotNull('engaged_at');
                }
            });
    }

    /**
     * @return array<string, mixed>
     */
    public function getStudioAnalytics(string $period = '7d', bool $forceRefresh = false): array
    {
        $normalizedPeriod = in_array($period, ['today', '7d', '30d', 'all'], true) ? $period : '7d';
        $cacheKey = "studio_analytics_v2_{$normalizedPeriod}";

        if ($forceRefresh) {
            Cache::forget($cacheKey);
        }

        return Cache::remember($cacheKey, self::CACHE_TTL_SECONDS, fn (): array => $this->buildAnalytics($normalizedPeriod));
    }

    /**
     * @return array<string, mixed>
     */
    private function buildAnalytics(string $period): array
    {
        $isMysql = config('database.default') === 'mysql';
        [$startDate, $prevStartDate, $prevEndDate] = $this->resolveDateRanges($period);

        $summary = $this->buildSummaryMetrics($startDate, $prevStartDate, $prevEndDate, $period);
        $gemini = $this->buildGeminiMetrics($startDate);

        return [
            'viewsPerDay' => $this->queryViewsPerDay($startDate),
            'topArticles' => $this->queryTopArticles($startDate),
            'deviceBreakdown' => $this->queryDeviceBreakdown($startDate),
            'crawlerDetails' => $this->queryCrawlerDetails($startDate),
            'topPages' => $this->queryTopPages($startDate),
            'topReferrers' => $this->queryTopReferrers($startDate, $isMysql),
            'hourlyTraffic' => $this->queryHourlyTraffic($isMysql),
            'geminiUsage' => $gemini['perDay'],
            'geminiModelDistribution' => $gemini['modelDistribution'],
            'rawGeminiLogs' => $gemini['rawLogs'],
            'countriesData' => $this->queryCountriesData($startDate),
            'summary' => array_merge($summary, [
                'totalGeminiTokens' => $gemini['totalTokens'],
                'totalGeminiCost' => round((float) $gemini['totalCost'], 4),
                'totalGeminiRequests' => $gemini['totalRequests'],
                'monetization' => $this->buildMonetizationMetrics($startDate, $summary['verifiedReaders']),
            ]),
        ];
    }

    /**
     * @return array{0: ?Carbon, 1: ?Carbon, 2: ?Carbon}
     */
    private function resolveDateRanges(string $period): array
    {
        $startDate = match ($period) {
            'today' => now()->startOfDay(),
            '7d' => now()->subDays(7),
            '30d' => now()->subDays(30),
            'all' => null,
            default => now()->subDays(7),
        };

        $prevStartDate = match ($period) {
            'today' => now()->subDay()->startOfDay(),
            '7d' => now()->subDays(14),
            '30d' => now()->subDays(60),
            'all' => null,
            default => now()->subDays(14),
        };

        $prevEndDate = match ($period) {
            'today' => now()->startOfDay(),
            '7d' => now()->subDays(7),
            '30d' => now()->subDays(30),
            'all' => null,
            default => now()->subDays(7),
        };

        return [$startDate, $prevStartDate, $prevEndDate];
    }

    /**
     * @return array<string, mixed>
     */
    private function buildSummaryMetrics(?Carbon $startDate, ?Carbon $prevStartDate, ?Carbon $prevEndDate, string $period): array
    {
        $verifiedScope = fn (Builder $q): Builder => $this->applyVerifiedHumanScope($q);

        $totalViews = DB::table('page_views')
            ->when($startDate, fn (Builder $q) => $q->where('created_at', '>=', $startDate))
            ->where($verifiedScope)
            ->count();

        $rawServerHits = DB::table('page_views')
            ->when($startDate, fn (Builder $q) => $q->where('created_at', '>=', $startDate))
            ->where('is_bot', false)
            ->count();

        $totalViewsPrev = $prevStartDate
            ? DB::table('page_views')
                ->where('created_at', '>=', $prevStartDate)
                ->where('created_at', '<', $prevEndDate)
                ->where($verifiedScope)
                ->count()
            : 0;

        $uniqueVisitors = DB::table('page_views')
            ->when($startDate, fn (Builder $q) => $q->where('created_at', '>=', $startDate))
            ->where($verifiedScope)
            ->distinct('ip_address')
            ->count('ip_address');

        $verifiedReaders = DB::table('page_views')
            ->when($startDate, fn (Builder $q) => $q->where('created_at', '>=', $startDate))
            ->where('is_bot', false)
            ->whereNotNull('engaged_at')
            ->count();

        $totalArticles = Article::where('status', 'published')->count();
        $totalLikesAllTime = (int) Article::sum('likes_count');
        $totalViewsAllTime = DB::table('page_views')->where($verifiedScope)->count();
        $totalSoftViewsAllTime = (int) Article::sum('soft_views_count');

        $sessionStats = $this->querySessionStats($startDate);

        $reelViewsPeriod = Schema::hasTable('engagement_events')
            ? DB::table('engagement_events')
                ->where('type', 'reel_view')
                ->when($startDate, fn (Builder $q) => $q->where('created_at', '>=', $startDate))
                ->count()
            : 0;

        $adViewsPeriod = Schema::hasTable('engagement_events')
            ? DB::table('engagement_events')
                ->where('type', 'ad_view')
                ->when($startDate, fn (Builder $q) => $q->where('created_at', '>=', $startDate))
                ->count()
            : 0;

        return [
            'totalViews' => $totalViews,
            'rawServerHits' => $rawServerHits,
            'viewsGrowth' => $totalViewsPrev > 0
                ? round((($totalViews - $totalViewsPrev) / $totalViewsPrev) * 100, 1)
                : ($totalViews > 0 && $period !== 'all' ? 100 : 0),
            'uniqueVisitors' => $uniqueVisitors,
            'totalArticles' => $totalArticles,
            'totalLikes' => $totalLikesAllTime,
            'topLikedArticles' => $this->queryTopLikedArticles($startDate),
            'engagementRate' => $totalViewsAllTime > 0 ? round(($totalLikesAllTime / $totalViewsAllTime) * 100, 2) : 0,
            'bounceRate' => $sessionStats['bounceRate'],
            'avgSessionDuration' => $sessionStats['avgSessionDuration'],
            'totalViewsAllTime' => $totalViewsAllTime,
            'totalSoftViewsAllTime' => $totalSoftViewsAllTime,
            'verifiedReaders' => $verifiedReaders,
            'reelViewsPeriod' => $reelViewsPeriod,
            'adViewsPeriod' => $adViewsPeriod,
        ];
    }

    /**
     * Computes bounce rate and average session duration in SQL to avoid loading all sessions into PHP memory.
     *
     * @return array{bounceRate: float, avgSessionDuration: string}
     */
    private function querySessionStats(?Carbon $startDate): array
    {
        $isMysql = config('database.default') === 'mysql';
        $durationExpr = $isMysql
            ? 'TIMESTAMPDIFF(SECOND, MIN(created_at), MAX(created_at))'
            : "CAST((julianday(MAX(created_at)) - julianday(MIN(created_at))) * 86400 AS INTEGER)";

        $subquery = DB::table('page_views')
            ->selectRaw("session_id, COUNT(id) as hits, {$durationExpr} as duration_sec")
            ->whereNotNull('session_id')
            ->when($startDate, fn (Builder $q) => $q->where('created_at', '>=', $startDate))
            ->where(fn (Builder $q) => $this->applyVerifiedHumanScope($q))
            ->groupBy('session_id');

        $agg = DB::query()
            ->fromSub($subquery, 's')
            ->selectRaw('COUNT(*) as total_sessions, SUM(CASE WHEN hits = 1 THEN 1 ELSE 0 END) as bounced_sessions, AVG(CASE WHEN hits > 1 THEN duration_sec ELSE NULL END) as avg_duration')
            ->first();

        $totalSessions = (int) ($agg->total_sessions ?? 0);
        $bouncedSessions = (int) ($agg->bounced_sessions ?? 0);
        $avgSeconds = max(0, (int) round((float) ($agg->avg_duration ?? 0)));

        return [
            'bounceRate' => $totalSessions > 0 ? round(($bouncedSessions / $totalSessions) * 100, 1) : 0.0,
            'avgSessionDuration' => gmdate('i:s', $avgSeconds),
        ];
    }

    private function queryViewsPerDay(?Carbon $startDate): Collection
    {
        return DB::table('page_views')
            ->selectRaw('DATE(created_at) as date, COUNT(DISTINCT ip_address) as visitors, COUNT(id) as views')
            ->when($startDate, fn (Builder $q) => $q->where('created_at', '>=', $startDate))
            ->where(fn (Builder $q) => $this->applyVerifiedHumanScope($q))
            ->groupBy('date')
            ->orderBy('date', 'asc')
            ->get()
            ->map(fn (object $item): array => [
                'date' => Carbon::parse($item->date)->format('M d'),
                'visitors' => (int) $item->visitors,
                'views' => (int) $item->views,
            ]);
    }

    private function queryTopArticles(?Carbon $startDate): Collection
    {
        $topArticles = DB::table('page_views')
            ->selectRaw('article_id, COUNT(id) as views, COUNT(DISTINCT ip_address) as unique_views')
            ->whereNotNull('article_id')
            ->when($startDate, fn (Builder $q) => $q->where('created_at', '>=', $startDate))
            ->where(fn (Builder $q) => $this->applyVerifiedHumanScope($q))
            ->groupBy('article_id')
            ->orderByDesc('views')
            ->limit(10)
            ->get();

        $topArticlesData = Article::whereIn('id', $topArticles->pluck('article_id'))
            ->get(['id', 'title', 'slug'])
            ->keyBy('id');

        return $topArticles->map(fn (object $item): array => [
            'id' => $item->article_id,
            'title' => $topArticlesData->get($item->article_id)?->title ?? 'Unknown',
            'slug' => $topArticlesData->get($item->article_id)?->slug ?? '#',
            'views' => (int) $item->views,
            'unique_views' => (int) $item->unique_views,
        ]);
    }

    private function queryTopLikedArticles(?Carbon $startDate): Collection
    {
        return Article::where('likes_count', '>', 0)
            ->when($startDate, fn ($q) => $q->where('created_at', '>=', $startDate))
            ->orderByDesc('likes_count')
            ->limit(3)
            ->get(['title', 'slug', 'likes_count'])
            ->map(fn (Article $item): array => [
                'title' => $item->title,
                'slug' => $item->slug,
                'likes' => (int) $item->likes_count,
            ]);
    }

    private function queryDeviceBreakdown(?Carbon $startDate): Collection
    {
        return DB::table('page_views')
            ->selectRaw("
                CASE
                    WHEN is_bot = 1 THEN 'Bot / Crawler'
                    WHEN user_agent LIKE '%Mobile%' OR user_agent LIKE '%Android%' OR user_agent LIKE '%iPhone%' THEN 'Mobile'
                    WHEN user_agent LIKE '%iPad%' OR user_agent LIKE '%Tablet%' THEN 'Tablet'
                    ELSE 'Desktop'
                END as device,
                COUNT(*) as count
            ")
            ->when($startDate, fn (Builder $q) => $q->where('created_at', '>=', $startDate))
            ->where(fn (Builder $q) => $this->applyVerifiedHumanScope($q))
            ->groupBy('device')
            ->orderByDesc('count')
            ->get()
            ->map(fn (object $item): array => [
                'device' => $item->device,
                'count' => (int) $item->count,
            ]);
    }

    private function queryCrawlerDetails(?Carbon $startDate): Collection
    {
        if (! Schema::hasTable('crawler_logs')) {
            return collect([]);
        }

        return DB::table('crawler_logs')
            ->selectRaw("COALESCE(crawler_name, 'Other Bot') as crawler, COUNT(*) as hits")
            ->when($startDate, fn (Builder $q) => $q->where('created_at', '>=', $startDate))
            ->groupBy('crawler')
            ->orderByDesc('hits')
            ->limit(15)
            ->get();
    }

    private function queryTopPages(?Carbon $startDate): Collection
    {
        return DB::table('page_views')
            ->selectRaw("
                CASE
                    WHEN url LIKE '%?%' THEN SUBSTR(url, 1, INSTR(url, '?') - 1)
                    ELSE url
                END as clean_url,
                COUNT(*) as views
            ")
            ->when($startDate, fn (Builder $q) => $q->where('created_at', '>=', $startDate))
            ->where(fn (Builder $q) => $this->applyVerifiedHumanScope($q))
            ->groupBy('clean_url')
            ->orderByDesc('views')
            ->limit(10)
            ->get()
            ->map(fn (object $item): array => [
                'path' => parse_url($item->clean_url, PHP_URL_PATH) ?: '/',
                'views' => (int) $item->views,
            ]);
    }

    private function queryTopReferrers(?Carbon $startDate, bool $isMysql): Collection
    {
        $referrerExpr = $isMysql
            ? "SUBSTRING_INDEX(SUBSTRING_INDEX(REPLACE(REPLACE(referrer, 'https://', ''), 'http://', ''), '/', 1), '?', 1)"
            : "REPLACE(REPLACE(referrer, 'https://', ''), 'http://', '')";

        return DB::table('page_views')
            ->selectRaw("
                CASE
                    WHEN utm_source IS NOT NULL AND utm_source != '' THEN utm_source
                    WHEN referrer IS NULL OR referrer = '' THEN 'Direct / Bookmarked'
                    WHEN referrer LIKE '%techynews.lat%' THEN 'Internal Navigation'
                    ELSE {$referrerExpr}
                END as source,
                COUNT(*) as views
            ")
            ->when($startDate, fn (Builder $q) => $q->where('created_at', '>=', $startDate))
            ->where(fn (Builder $q) => $this->applyVerifiedHumanScope($q))
            ->groupBy('source')
            ->orderByDesc('views')
            ->limit(12)
            ->get()
            ->map(function (object $item): array {
                $source = (string) $item->source;
                if (str_contains($source, '/')) {
                    $source = explode('/', $source)[0];
                }

                return [
                    'source' => $source,
                    'views' => (int) $item->views,
                    'type' => match (true) {
                        $source === 'Direct / Bookmarked' => 'direct',
                        $source === 'Internal Navigation' => 'internal',
                        str_contains($source, 'google') || str_contains($source, 'bing') || str_contains($source, 'duckduckgo') || str_contains($source, 'yahoo') => 'search',
                        str_contains($source, 't.co') || str_contains($source, 'twitter') || str_contains($source, 'x.com') || str_contains($source, 'facebook') || str_contains($source, 'fb.') || str_contains($source, 'linkedin') || str_contains($source, 'reddit') || str_contains($source, 'github') => 'social',
                        default => 'referral',
                    },
                ];
            });
    }

    private function queryHourlyTraffic(bool $isMysql): Collection
    {
        $hourFunc = $isMysql ? 'HOUR(created_at)' : "strftime('%H', created_at)";

        return DB::table('page_views')
            ->selectRaw("{$hourFunc} as hour, COUNT(*) as views")
            ->where('created_at', '>=', now()->subHours(24))
            ->where(fn (Builder $q) => $this->applyVerifiedHumanScope($q))
            ->groupBy('hour')
            ->orderBy('hour')
            ->get()
            ->map(fn (object $item): array => [
                'hour' => sprintf('%02d:00', (int) $item->hour),
                'views' => (int) $item->views,
            ]);
    }

    private function queryCountriesData(?Carbon $startDate): Collection
    {
        return DB::table('page_views')
            ->selectRaw('country, COUNT(*) as views')
            ->whereNotNull('country')
            ->when($startDate, fn (Builder $q) => $q->where('created_at', '>=', $startDate))
            ->where(fn (Builder $q) => $this->applyVerifiedHumanScope($q))
            ->groupBy('country')
            ->orderByDesc('views')
            ->get()
            ->map(fn (object $item): array => [
                'id' => $item->country,
                'value' => (int) $item->views,
            ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function buildGeminiMetrics(?Carbon $startDate): array
    {
        if (! Schema::hasTable('gemini_logs')) {
            return [
                'perDay' => collect([]),
                'modelDistribution' => collect([]),
                'rawLogs' => collect([]),
                'totalTokens' => 0,
                'totalCost' => 0.0,
                'totalRequests' => 0,
            ];
        }

        $totals = DB::table('gemini_logs')
            ->selectRaw('COALESCE(SUM(total_tokens), 0) as tokens, COALESCE(SUM(cost_estimate), 0) as cost, COUNT(*) as requests')
            ->when($startDate, fn (Builder $q) => $q->where('created_at', '>=', $startDate))
            ->first();

        $totalTokens = (int) ($totals->tokens ?? 0);

        $perDay = DB::table('gemini_logs')
            ->selectRaw('DATE(created_at) as date, SUM(total_tokens) as tokens, COUNT(*) as requests, SUM(cost_estimate) as cost')
            ->when($startDate, fn (Builder $q) => $q->where('created_at', '>=', $startDate))
            ->groupBy('date')
            ->orderBy('date', 'asc')
            ->get()
            ->map(fn (object $item): array => [
                'date' => Carbon::parse($item->date)->format('M d'),
                'tokens' => (int) $item->tokens,
                'requests' => (int) $item->requests,
                'cost' => round((float) $item->cost, 4),
            ]);

        $modelDistribution = DB::table('gemini_logs')
            ->selectRaw('model_name, SUM(total_tokens) as tokens, COUNT(*) as requests, SUM(cost_estimate) as cost')
            ->when($startDate, fn (Builder $q) => $q->where('created_at', '>=', $startDate))
            ->groupBy('model_name')
            ->get()
            ->map(fn (object $item): array => [
                'model' => str_replace('models/', '', (string) $item->model_name),
                'tokens' => (int) $item->tokens,
                'requests' => (int) $item->requests,
                'cost' => round((float) $item->cost, 4),
                'percentage' => $totalTokens > 0 ? round(((int) $item->tokens / $totalTokens) * 100, 1) : 0,
            ]);

        $rawLogs = DB::table('gemini_logs')
            ->when($startDate, fn (Builder $q) => $q->where('created_at', '>=', $startDate))
            ->orderByDesc('created_at')
            ->limit(30)
            ->get()
            ->map(fn (object $log): array => [
                'id' => $log->id,
                'model_name' => str_replace('models/', '', (string) ($log->model_name ?? '')),
                'operation_type' => $log->operation_type ?? 'unknown',
                'prompt_tokens' => $log->prompt_tokens,
                'completion_tokens' => $log->completion_tokens,
                'total_tokens' => $log->total_tokens,
                'cost_estimate' => round((float) ($log->cost_estimate ?? 0), 6),
                'created_at' => $log->created_at,
            ]);

        return [
            'perDay' => $perDay,
            'modelDistribution' => $modelDistribution,
            'rawLogs' => $rawLogs,
            'totalTokens' => $totalTokens,
            'totalCost' => (float) ($totals->cost ?? 0.0),
            'totalRequests' => (int) ($totals->requests ?? 0),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function buildMonetizationMetrics(?Carbon $startDate, int $verifiedReaders): array
    {
        $adsterraStartDate = $startDate ? $startDate->format('Y-m-d') : now()->subDays(30)->format('Y-m-d');
        $adsterraEndDate = now()->format('Y-m-d');
        $adsterraStats = $this->adsterraService->stats($adsterraStartDate, $adsterraEndDate);

        $reelViewsPeriod = Schema::hasTable('engagement_events')
            ? DB::table('engagement_events')
                ->where('type', 'reel_view')
                ->when($startDate, fn (Builder $q) => $q->where('created_at', '>=', $startDate))
                ->count()
            : 0;

        $adViewsPeriod = Schema::hasTable('engagement_events')
            ? DB::table('engagement_events')
                ->where('type', 'ad_view')
                ->when($startDate, fn (Builder $q) => $q->where('created_at', '>=', $startDate))
                ->count()
            : 0;

        return [
            'adsterraConfigured' => $adsterraStats['configured'],
            'realRevenue' => $adsterraStats['totals']['revenue'] ?? 0.0,
            'realImpressions' => $adsterraStats['totals']['impressions'] ?? 0,
            'realClicks' => $adsterraStats['totals']['clicks'] ?? 0,
            'realCtr' => $adsterraStats['totals']['ctr'] ?? 0.0,
            'realCpm' => $adsterraStats['totals']['cpm'] ?? 0.0,
            'adsterraPerDay' => $adsterraStats['perDay'] ?? [],
            'adViewsPeriod' => $adViewsPeriod,
            'reelViewsPeriod' => $reelViewsPeriod,
            'verifiedReaders' => $verifiedReaders,
        ];
    }
}
