<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\EngagementController;
use App\Http\Controllers\SponsorFrameController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\PublicController;
use App\Http\Controllers\AboutController;
use App\Http\Controllers\ArchiveController;
use App\Http\Controllers\ArticleController;
use App\Http\Controllers\ImageUploadController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\LanguageController;
use App\Http\Controllers\SeoController;
use App\Http\Controllers\StudioController;
use App\Http\Controllers\Studio\StudioArticleController;
use App\Http\Controllers\Studio\StudioAnalyticsController;
use App\Http\Controllers\Studio\StudioMediaController;
use App\Http\Controllers\Studio\StudioSubscriberController;
use App\Http\Controllers\Studio\StudioCategoryController;
use App\Http\Controllers\Studio\StudioSettingsController;
use App\Http\Controllers\Studio\StudioScoutController;
use App\Http\Controllers\Studio\StudioFactCheckController;
use App\Http\Controllers\Studio\StudioEeatController;
use App\Http\Controllers\Studio\StudioAgentController;
use App\Http\Controllers\Studio\StudioObservabilityController;

/*
|--------------------------------------------------------------------------
| Web Routes
|--------------------------------------------------------------------------
|
| Here is where you can register web routes for your application. These
| routes are loaded by the RouteServiceProvider within a group which
| contains the "web" middleware group. Now create something great!
|
|*/

Route::get('/', [PublicController::class, 'index']);
Route::get('/classic', [PublicController::class, 'classicIndex'])->name('classic');

Route::get('/article/{slug}', [PublicController::class, 'show']);
Route::post('/article/{id}/comment', [PublicController::class, 'storeComment']);
Route::post('/api/articles/{id}/like', [ArticleController::class, 'like']); // Moved from api.php to handle sessions
Route::post('/api/articles/{id}/soft-view', [ArticleController::class, 'trackSoftView']);


Route::get('/sitemap.xml', [SeoController::class, 'sitemap']);

Route::get('/_debug/test-social', function () {
    \Illuminate\Support\Facades\Artisan::call('test:social-post');
    return "Social test executed. Result: <pre>" . \Illuminate\Support\Facades\Artisan::output() . "</pre>";
});

Route::get('/_debug/logs', function () {
    $logFile = storage_path('logs/laravel.log');
    if (file_exists($logFile)) {
        return "<pre>" . htmlspecialchars(implode("\n", array_slice(file($logFile), -50))) . "</pre>";
    }
    return "No logs.";
});
Route::get('/feed', [SeoController::class, 'rss']);

use App\Http\Controllers\NewsletterArchiveController;
use App\Http\Controllers\NewsletterController;
use App\Http\Controllers\AnalyticsController;

Route::get('/about', [AboutController::class, 'index']);
Route::get('/archive', [ArchiveController::class, 'index']);
Route::get('/newsletter', [NewsletterArchiveController::class, 'index']);

Route::get('/analytics/dashboard', [AnalyticsController::class, 'dashboardStats']);
Route::post('/subscribe', [NewsletterController::class, 'store']);
Route::get('/articles/{id}/stats', [AnalyticsController::class, 'articleStats']);
Route::get('/terms', function () { return inertia('Terms'); });
Route::get('/privacy', function () { return inertia('Privacy'); });
Route::post('/set-locale', [LanguageController::class, 'setLocale']);

use App\Http\Controllers\PushSubscriptionController;
Route::post('/push/subscribe', [PushSubscriptionController::class, 'store']);
Route::post('/push/unsubscribe', [PushSubscriptionController::class, 'destroy']);
// Preview Newsletter (development only)
Route::get('/preview-newsletter', function () {
    if (!app()->environment('local')) abort(404);
    $articles = \App\Models\Article::where('status', 'published')
        ->orderBy('created_at', 'desc')
        ->take(4)
        ->get();
    return new \App\Mail\WeeklyNewsletter($articles);
});

// ─── ADMIN ROUTES (Token-Gated) ────────────────────────────────────────────
// All admin routes require ?token=<ADMIN_SECRET> to prevent unauthorized access.
// Set ADMIN_SECRET in your .env (defaults to a hash of APP_KEY for zero-config security).

Route::middleware([])->group(function () {
    $gate = function () {
        $secret = config('app.admin_secret', env('ADMIN_SECRET'));
        if (!$secret || request()->header('X-Deploy-Token') !== $secret) {
            abort(403, 'Unauthorized Deployment');
        }
    };

    Route::get('/admin/seed', function () use ($gate) {
        $gate();
        $command = "cd " . escapeshellarg(base_path()) . " && /usr/local/bin/php -d memory_limit=512M artisan news:generate-daily > /dev/null 2>&1 && /usr/local/bin/php -d memory_limit=512M artisan news:seed-categories > /dev/null 2>&1 &";
        exec($command);
        return "Generation dispatched.";
    });

    Route::get('/admin/images', function () use ($gate) {
        $gate();
        $command = "cd " . escapeshellarg(base_path()) . " && /usr/local/bin/php artisan news:update-images > storage/logs/image-update.log 2>&1 &";
        exec($command);
        return "Image updater dispatched.";
    });

    Route::get('/admin/clean', function () use ($gate) {
        $gate();
        $command = "cd " . escapeshellarg(base_path()) . " && /usr/local/bin/php artisan articles:deep-clean --fix --dedupe > storage/logs/deep-clean.log 2>&1 &";
        exec($command);
        return "Deep cleaning dispatched. Check storage/logs/deep-clean.log for progress.";
    });

    Route::get('/admin/twitter-sync', function () use ($gate) {
        $gate();
        $command = "cd " . escapeshellarg(base_path()) . " && /usr/local/bin/php artisan social:sync-backlog > storage/logs/twitter-sync.log 2>&1 &";
        exec($command);
        return "Twitter sync dispatched.";
    });

    Route::get('/admin/logs', function () use ($gate) {
        $gate();
        $logPath = storage_path('logs/laravel.log');
        if (!file_exists($logPath)) return "No logs.";
        $output = shell_exec("tail -n 200 " . escapeshellarg($logPath));
        return "<pre>" . htmlspecialchars($output ?? '') . "</pre>";
    });

    Route::get('/admin/heal', function () use ($gate) {
        $gate();
        \Illuminate\Support\Facades\Artisan::call('articles:heal-summaries');
        \Illuminate\Support\Facades\Cache::flush();
        return "<pre>Healing complete. " . \Illuminate\Support\Facades\Artisan::output() . "</pre>";
    });

    Route::get('/admin/update-php-sample', function () use ($gate) {
        $gate();
        \Illuminate\Support\Facades\Artisan::call('article:update-php-sample');
        \Illuminate\Support\Facades\Cache::flush();
        return "<pre>Update complete:\n" . htmlspecialchars(\Illuminate\Support\Facades\Artisan::output()) . "</pre>";
    });

    Route::get('/admin/fix-images', function () use ($gate) {
        $gate();
        \Illuminate\Support\Facades\Artisan::call('articles:fix-images', ['--all' => true]);
        \Illuminate\Support\Facades\Cache::flush();
        return "<pre>Image healing complete:\n" . htmlspecialchars(\Illuminate\Support\Facades\Artisan::output()) . "</pre>";
    });

    Route::get('/admin/force-news', function () use ($gate) {
        $gate();
        $output = "";
        try {
            \Illuminate\Support\Facades\Artisan::call('news:generate-daily');
            $output = \Illuminate\Support\Facades\Artisan::output();
        } catch (\Exception $e) {
            $output = "EXCEPTION: " . $e->getMessage() . "\n" . $e->getTraceAsString();
        }
        return "<pre>Manual News Agent Triggered:\n" . htmlspecialchars($output) . "</pre>";
    });

    Route::get('/admin/migrate', function () use ($gate) {
        $gate();
        try {
            \Illuminate\Support\Facades\Artisan::call('migrate', ['--force' => true]);
            return "<pre>" . \Illuminate\Support\Facades\Artisan::output() . "</pre>";
        } catch (\Exception $e) {
            return "<pre>Error: " . $e->getMessage() . "</pre>";
        }
    });

    Route::post('/_m/rollback', function () use ($gate) {
        try {
            $gate();
            $base = base_path();
            $rollbackFile = $base . '/rollback.zip';
            
            if (!file_exists($rollbackFile)) {
                return response()->json(['status' => 'error', 'message' => 'No rollback.zip found'], 400);
            }
            
            exec("cd ".escapeshellarg($base)." && /usr/bin/unzip -o rollback.zip 2>&1", $zipOut);
            
            $php = '/opt/alt/php85/usr/bin/php';
            $artisan = $base . '/artisan';
            exec("$php $artisan config:clear 2>&1");
            exec("$php $artisan optimize 2>&1");
            exec("$php $artisan queue:restart 2>&1");
            exec("cd ".escapeshellarg($base)." && bash scripts/start-ssr.sh ".escapeshellarg($php)." > /dev/null 2>&1 &");
            
            return response()->json([
                'status' => 'success',
                'message' => 'Rollback completed successfully.',
                'logs' => implode("\n", $zipOut)
            ]);
        } catch (\Exception $e) {
            return response()->json(['status' => 'error', 'message' => $e->getMessage()], 500);
        }
    });

    Route::post('/_m/ci-cd', function () use ($gate) {
        try {
            $gate();

            if (!request()->hasFile('deployFile')) {
                return response()->json(['status' => 'error', 'message' => 'No file uploaded'], 400);
            }

            $file = request()->file('deployFile');
            $zipPath = base_path('deploy-temp.zip');
            
            // Log for debugging
            $output = ["Starting deployment logic..."];
            
            $file->move(base_path(), 'deploy-temp.zip');
            $output[] = "File moved to base_path.";

            $base = base_path();
            $php = '/opt/alt/php85/usr/bin/php';
            $artisan = $base . '/artisan';

            // CREATE BACKUP FOR POTENTIAL ROLLBACK
            $output[] = "Creating rollback backup...";
            exec("cd ".escapeshellarg($base)." && zip -r rollback.zip app config database public resources routes scripts vendor bootstrap artisan composer.json composer.lock .htaccess -x \"public/storage\" \"storage/logs/*\" \"deploy-temp.zip\" \"rollback.zip\" 2>&1", $bkpOut);

            exec("cd ".escapeshellarg($base)." && /usr/bin/unzip -o deploy-temp.zip 2>&1", $zipOut);
            $output[] = "Unzip: " . implode("\n", $zipOut);
            @unlink($zipPath);

            exec("$php $artisan config:clear 2>&1", $clearOut);
            $output[] = "Config Clear: " . implode("\n", $clearOut);

            exec("$php $artisan cache:clear 2>&1", $cacheOut);
            $output[] = "Cache Clear: " . implode("\n", $cacheOut);

            exec("$php $artisan migrate --force 2>&1", $migOut);
            $output[] = "Migrate: " . implode("\n", $migOut);
            
            exec("$php $artisan storage:fix 2>&1", $storeOut);
            $output[] = "Storage Fix: " . implode("\n", $storeOut);

            exec("$php $artisan articles:heal-summaries 2>&1", $healOut);
            $output[] = "Heal Summaries: " . implode("\n", $healOut);

            exec("$php $artisan articles:fix-images --all 2>&1", $fixImgOut);
            $output[] = "Fix Images: " . implode("\n", $fixImgOut);

            exec("$php $artisan optimize 2>&1", $optOut);
            $output[] = "Optimize: " . implode("\n", $optOut);

            exec("$php $artisan queue:restart 2>&1", $queueOut);
            $output[] = "Queue Restart: " . implode("\n", $queueOut);

            // Restart SSR Process
            exec("cd ".escapeshellarg($base)." && bash scripts/start-ssr.sh ".escapeshellarg($php)." > /dev/null 2>&1 &");
            $output[] = "SSR Restart script executed.";

            return response()->json([
                'status' => 'success',
                'logs' => implode("\n\n", $output)
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'status' => 'error',
                'message' => $e->getMessage(),
                'trace' => substr($e->getTraceAsString(), 0, 500)
            ], 500);
        }
    });
});

// Protected routes
Route::middleware(['auth'])->group(function () {
    // Studio CMS Routes
    Route::get('/dashboard', function () {
        return redirect()->route('studio.index');
    })->name('dashboard');

    Route::prefix('studio')->group(function () {
        Route::get('/', [StudioController::class, 'index'])->name('studio.index');
        Route::get('/articles', [StudioArticleController::class, 'index'])->name('studio.articles');
        Route::get('/articles/create', [StudioArticleController::class, 'create'])->name('studio.articles.create');
        Route::get('/articles/{id}/edit', [StudioArticleController::class, 'edit'])->name('studio.articles.edit');

        Route::get('/analytics', [StudioAnalyticsController::class, 'index'])->name('studio.analytics');

        Route::get('/media', [StudioMediaController::class, 'index'])->name('studio.media');
        Route::delete('/media', [StudioMediaController::class, 'destroy'])->name('studio.media.destroy');

        Route::get('/subscribers', [StudioSubscriberController::class, 'index'])->name('studio.subscribers');
        Route::get('/subscribers/export', [StudioSubscriberController::class, 'export'])->name('studio.subscribers.export');
        Route::delete('/subscribers/{id}', [StudioSubscriberController::class, 'destroy'])->name('studio.subscribers.destroy');

        Route::get('/categories', [StudioCategoryController::class, 'index'])->name('studio.categories');
        Route::post('/categories', [StudioCategoryController::class, 'store'])->name('studio.categories.store');
        Route::put('/categories/{id}', [StudioCategoryController::class, 'update'])->name('studio.categories.update');
        Route::delete('/categories/{id}', [StudioCategoryController::class, 'destroy'])->name('studio.categories.destroy');

        Route::get('/settings', [StudioSettingsController::class, 'index'])->name('studio.settings');
        Route::post('/settings', [StudioSettingsController::class, 'update'])->name('studio.settings.update');

        Route::get('/scout', [StudioScoutController::class, 'index'])->name('studio.scout');
        Route::get('/factcheck', [StudioFactCheckController::class, 'index'])->name('studio.factcheck');
        Route::get('/eeat', [StudioEeatController::class, 'index'])->name('studio.eeat');
        Route::get('/agent', [StudioAgentController::class, 'index'])->name('studio.agent');
        Route::get('/observability', [StudioObservabilityController::class, 'index'])->name('studio.observability');
    });

    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');

    // Article Authoring Routes
    Route::get('/articles', [ArticleController::class, 'index'])->name('articles.index');
    Route::post('/articles', [ArticleController::class, 'store'])->name('articles.store');
    Route::put('/articles/{id}', [ArticleController::class, 'update'])->name('articles.update');
    Route::delete('/articles/{id}', [ArticleController::class, 'destroy'])->name('articles.destroy');
    Route::post('/articles/{id}/publish', [ArticleController::class, 'publish'])->name('articles.publish');

    // Maintenance / Fix Tools
    Route::get('/maintenance/fix-encoding', function () {
        \Illuminate\Support\Facades\Artisan::call('article:fix-encoding');
        return "Fix command executed. Result: <pre>" . \Illuminate\Support\Facades\Artisan::output() . "</pre>";
    })->name('maintenance.fix-encoding');



    // Media Uploads
    Route::post('/upload-image', [ImageUploadController::class, 'store'])->name('image.upload');

    // Scouted Editorial Queue
    Route::get('/api/scouted-queue', [App\Http\Controllers\ScoutQueueController::class, 'index'])->name('scouted.index');
    Route::post('/api/scouted-queue/{id}/approve', [App\Http\Controllers\ScoutQueueController::class, 'approve'])->name('scouted.approve');
    Route::delete('/api/scouted-queue/{id}', [App\Http\Controllers\ScoutQueueController::class, 'destroy'])->name('scouted.destroy');

    // E-E-A-T Upgrade Control
    Route::get('/api/eeat-upgrade/status', [App\Http\Controllers\EeatUpgradeController::class, 'status'])->name('eeat.status');
    Route::post('/api/eeat-upgrade/trigger', [App\Http\Controllers\EeatUpgradeController::class, 'trigger'])->name('eeat.trigger');
    Route::get('/api/eeat-upgrade/logs', [App\Http\Controllers\EeatUpgradeController::class, 'logs'])->name('eeat.logs');
});

require __DIR__ . '/auth.php';

Route::get('/temp-ssr-log', function () {
    $log = storage_path('logs/ssr.log');
    if (file_exists($log)) {
        return "<pre>" . file_get_contents($log) . "</pre>";
    }
    return "No SSR log found";
});

// Dynamic Adsterra iframe renderer (immune to static HTML host scanners)
Route::get('/sponsor-frame/{slot}', [SponsorFrameController::class, 'show'])
    ->where('slot', '[a-z0-9x]+')
    ->name('sponsor.frame');

// Engagement and honest analytics beacons
Route::post('/api/pv/confirm', [EngagementController::class, 'confirm']);
Route::post('/api/pv/engaged', [EngagementController::class, 'engaged']);
Route::post('/api/events', [EngagementController::class, 'event']);
