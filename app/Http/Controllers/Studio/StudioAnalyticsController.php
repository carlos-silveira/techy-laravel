<?php

declare(strict_types=1);

namespace App\Http\Controllers\Studio;

use App\Http\Controllers\Controller;
use App\Services\AnalyticsService;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class StudioAnalyticsController extends Controller
{
    public function index(Request $request, AnalyticsService $analyticsService): Response
    {
        $period = (string) $request->query('period', '7d');
        $forceRefresh = $request->boolean('refresh');

        return Inertia::render('Studio/Analytics/Index', [
            'period' => in_array($period, ['today', '7d', '30d', 'all'], true) ? $period : '7d',
            'analytics' => $analyticsService->getStudioAnalytics($period, $forceRefresh),
        ]);
    }
}
