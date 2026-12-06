<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

// // Schedule exchange rates fetch daily at 12:00 PM
// Schedule::command('exchange-rates:fetch')->dailyAt('12:00');

// // Schedule bank rates fetch every 3 hours
// Schedule::command('bank-rates:fetch')->everyThreeHours();

// // Schedule crypto prices fetch every 5 minutes
// Schedule::command('crypto:fetch-prices')->everyFiveMinutes();

// // Schedule stock prices fetch every minute during market hours (9:30 AM - 4:00 PM ET)
// Schedule::command('stock:fetch-prices')->everyMinute()
//     ->between('09:30', '16:00')
//     ->weekdays()
//     ->withoutOverlapping()
//     ->runInBackground();



// Personal Alert Checks - NOT SCHEDULED.
//
// The alerts half of alert.az is unused: the price fetchers above are
// commented out, there are no personal_alerts rows, and nothing processes the
// CheckAlerts jobs this would dispatch. Running it every minute simply piled
// 1440 undrained rows a day into the jobs table - 62,000 of them by 2026-10-27,
// and another 4,200 within two days of clearing those.
//
// Re-enabling needs three things together, or the backlog just returns: the
// price fetchers above, a queue worker for THIS app, and the stale jobs
// cleared first.
//
// if (app()->environment('production')) {
//     Schedule::exec('/usr/local/bin/ea-php82 ' . base_path('artisan') . ' alerts:check')
//         ->everyMinute()->withoutOverlapping()
//         ->appendOutputTo(storage_path('logs/alerts.log'));
// } else {
//     Schedule::command('alerts:check')
//         ->everyMinute()->withoutOverlapping()
//         ->appendOutputTo(storage_path('logs/alerts.log'));
// }

// // Check crypto alerts more frequently during trading hours
// Schedule::command('alerts:check --type=crypto')->everyThirtySeconds()
//     ->between('09:00', '17:00')
//     ->weekdays()
//     ->withoutOverlapping()
//     ->runInBackground();


// // Check weather alerts every 10 minutes
// Schedule::command('alerts:check --type=weather')->everyTenMinutes()
//     ->withoutOverlapping()
//     ->runInBackground();

// // Check stock alerts every minute during market hours
// Schedule::command('alerts:check --type=stock')->everyMinute()
//     ->between('09:30', '16:00')
//     ->weekdays()
//     ->withoutOverlapping()
//     ->runInBackground();

// // Check currency alerts every 5 minutes
// Schedule::command('alerts:check --type=currency')->everyFiveMinutes()
//     ->withoutOverlapping()
//     ->runInBackground();

// Run automated SMS campaigns every minute
if (app()->environment('production')) {
    Schedule::exec('/usr/local/bin/ea-php82 ' . base_path('artisan') . ' campaigns:run-automated')
        ->everyMinute()
        ->withoutOverlapping()
        ->appendOutputTo(storage_path('logs/campaigns.log'));
} else {
    Schedule::command('campaigns:run-automated')
        ->everyMinute()
        ->withoutOverlapping()
        ->appendOutputTo(storage_path('logs/campaigns.log'));
}

// Durable fallback outbox. Only explicitly rejected WhatsApp deliveries are eligible.
\Illuminate\Support\Facades\Artisan::command('campaigns:resume-fallbacks', function () {
    \App\Models\CampaignDelivery::where('state', 'fallback')->orderBy('id')->chunkById(100, function ($deliveries) {
        foreach ($deliveries as $delivery) app(\App\Services\CampaignDeliveryService::class)->resume($delivery);
    });
})->purpose('Resume confirmed WhatsApp fallbacks within campaign run windows');
\Illuminate\Support\Facades\Schedule::command('campaigns:resume-fallbacks')->everyMinute()->withoutOverlapping();

// After Sayt's 11:09 and 11:15 domain reminder runs (application timezone).
\Illuminate\Support\Facades\Schedule::command('campaigns:audit-service-targets')->dailyAt('11:20')->withoutOverlapping();
