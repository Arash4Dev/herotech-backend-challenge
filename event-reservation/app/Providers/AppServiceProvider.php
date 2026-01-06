<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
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
        // AUTH_ENABLED production guard
        // Ensures misconfiguration causes fail-to-boot, not silent security hole
        if ($this->app->environment('production') && ! config('auth.enabled', true)) {
            throw new \RuntimeException(
                'Security misconfiguration: AUTH_ENABLED must be true in production. '.
                'Set AUTH_ENABLED=true in .env or remove the variable to use default.'
            );
        }

        $this->configureRateLimiting();
    }

    /**
     * Configure rate limiters for the application.
     *
     * @see Requirements 6.1-6.5
     */
    private function configureRateLimiting(): void
    {
        // Rate limiter for reservation creation: 10/min per user
        RateLimiter::for('reserve', function (Request $request) {
            $key = $request->user()?->id ?? $request->ip();

            return Limit::perMinute(10)->by("reserve:{$key}");
        });

        // Rate limiter for cancellation: 10/min per user
        RateLimiter::for('cancel', function (Request $request) {
            $key = $request->user()?->id ?? $request->ip();

            return Limit::perMinute(10)->by("cancel:{$key}");
        });

        // Rate limiter for read endpoints: 60/min per user
        RateLimiter::for('read', function (Request $request) {
            $key = $request->user()?->id ?? $request->ip();

            return Limit::perMinute(60)->by("read:{$key}");
        });

        // Default API rate limiter
        RateLimiter::for('api', function (Request $request) {
            $key = $request->user()?->id ?? $request->ip();

            return Limit::perMinute(60)->by("api:{$key}");
        });
    }
}
