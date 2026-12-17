<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

/*
|--------------------------------------------------------------------------
| Console Routes
|--------------------------------------------------------------------------
|
| This file is where you may define all of your Closure based console
| commands. Each Closure is bound to a command instance allowing a
| simple approach to interacting with each command's IO methods.
|
*/

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

use Illuminate\Support\Facades\Schedule;

// Generate AI-powered news every 3 hours (8 articles/day) to balance fresh coverage with API quota efficiency
Schedule::job(new \App\Jobs\GenerateNewsJob)->everyThreeHours()->withoutOverlapping(60);

// Schedule weekly newsletter
Schedule::command('newsletter:send-weekly')->weeklyOn(5, '09:00');

// Auto-seed missing images (if unsplash limits were hit previously)
// Schedule::command('news:update-images')->dailyAt('02:00')->withoutOverlapping();

// Run queue worker via cron for cPanel shared hosting
Schedule::command('queue:work --stop-when-empty --max-time=280 --tries=3')->everyMinute()->withoutOverlapping(5);

// Automatically publish missing articles to social media
Schedule::command('social:sync-backlog')->everyThirtyMinutes()->withoutOverlapping(30);

// Auto-heal any recent published articles missing valid ES/PT translations
Schedule::command('articles:pre-translate --limit=5')->everyThirtyMinutes()->withoutOverlapping(30);
