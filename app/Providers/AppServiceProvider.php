<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        \Illuminate\Support\Facades\Event::listen(
            \Illuminate\Mail\Events\MessageSending::class,
            [\App\Services\EmailDelivery::class, 'guard']
        );

        // Sanctum updates last_used_at only after successful authentication.
        \Laravel\Sanctum\Sanctum::authenticateAccessTokensUsing(static function ($token, bool $valid): bool {
            if (!$valid || $token->name !== 'auth-token') {
                return $valid;
            }

            $minutes = $token->tokenable->is_admin ? 120 : 30 * 24 * 60;
            $lastActivity = $token->last_used_at ?? $token->created_at;

            return $lastActivity && $lastActivity->gt(now()->subMinutes($minutes));
        });

        // Rate limiter for SMS sending (queue jobs)
        RateLimiter::for('sms', function ($job) {
            return Limit::perSecond(config('app.sms_rate_limit_per_second', 10));
        });
    }
}
