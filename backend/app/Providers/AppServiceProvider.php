<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        // Outside production, surface lazy loading and silently dropped attributes as errors.
        Model::shouldBeStrict(! $this->app->isProduction());

        Password::defaults(fn () => $this->app->isProduction()
            ? Password::min(8)->letters()->numbers()->uncompromised()
            : Password::min(8)->letters()->numbers());

        $this->configureRateLimiting();
    }

    private function configureRateLimiting(): void
    {
        // General API traffic: per user when signed in, otherwise per IP.
        RateLimiter::for('api', fn (Request $request) => Limit::perMinute(config('ecocycle.rate_limits.api'))
            ->by($request->user()?->id ?: $request->ip()));

        // Login/register: per email+IP, so guessing one account's password is capped
        // without letting an attacker lock that account out from other IPs.
        RateLimiter::for('auth', fn (Request $request) => Limit::perMinute(config('ecocycle.rate_limits.auth'))
            ->by(Str::lower((string) $request->input('email')).'|'.$request->ip()));
    }
}
