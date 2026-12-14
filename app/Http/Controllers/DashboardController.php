<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Article;
use App\Services\AnalyticsService;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class DashboardController extends Controller
{
    public function index(Request $request, AnalyticsService $analyticsService): Response
    {
        $period = (string) $request->query('period', '7d');
        $normalizedPeriod = in_array($period, ['today', '7d', '30d', 'all'], true) ? $period : '7d';

        // Never load full HTML content/translations columns on dashboard listing
        $articles = Article::latest()
            ->limit(50)
            ->get(['id', 'title', 'slug', 'status', 'views_count', 'likes_count', 'created_at', 'updated_at']);

        return Inertia::render('Dashboard', [
            'initialBrief' => 'The AI Daily Brief will appear here.',
            'articles' => $articles,
            'period' => $normalizedPeriod,
            'analytics' => $analyticsService->getStudioAnalytics($normalizedPeriod, $request->boolean('refresh')),
        ]);
    }
}
