<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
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
        if ($this->app->environment('production')
            || request()->server('HTTP_X_FORWARDED_PROTO') === 'https'
            || str_starts_with((string) config('app.url'), 'https://')) {
            URL::forceScheme('https');
        }

        // Rate limiters to protect Auth, OTP/SMS credits, and public APIs at scale
        RateLimiter::for('login', function (Request $request) {
            $phone = strtolower(trim((string) $request->input('phone', '')));
            return [
                Limit::perMinute(10)->by($request->ip() . '|' . $phone),
                Limit::perMinute(30)->by('ip|' . $request->ip()),
            ];
        });

        RateLimiter::for('otp', function (Request $request) {
            $phone = strtolower(trim((string) $request->input('phone', $request->user()?->id ?? '')));
            return [
                Limit::perMinute(3)->by('otp-phone|' . $phone),
                Limit::perMinute(8)->by('otp-ip|' . $request->ip()),
            ];
        });

        RateLimiter::for('api-public', function (Request $request) {
            return Limit::perMinute(120)->by($request->ip());
        });
    }
}
