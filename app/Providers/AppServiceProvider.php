<?php

namespace App\Providers;

use App\Services\Catalog\DatabaseSearch;
use App\Services\Catalog\SearchEngine;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\URL;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(SearchEngine::class, DatabaseSearch::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        if (app()->environment('production')) {
            URL::forceScheme('https');
        }

        RateLimiter::for('api', fn (Request $request) => Limit::perMinute(120)->by($this->rateLimitKey($request)));
        RateLimiter::for('auth', fn (Request $request) => Limit::perMinute(5)->by($this->rateLimitKey($request)));
        RateLimiter::for('webhook', fn (Request $request) => Limit::perMinute(60)->by($request->ip()));
        RateLimiter::for('search', fn (Request $request) => Limit::perMinute(60)->by($this->rateLimitKey($request)));
        RateLimiter::for('analytics', fn (Request $request) => Limit::perMinute(60)->by($this->rateLimitKey($request)));
        RateLimiter::for('coupon', fn (Request $request) => Limit::perMinute(20)->by($this->rateLimitKey($request)));
        RateLimiter::for('checkout', fn (Request $request) => Limit::perMinute(20)->by($this->rateLimitKey($request)));
        RateLimiter::for('tracking', fn (Request $request) => Limit::perMinute(30)->by($this->rateLimitKey($request)));
        RateLimiter::for('chat', fn (Request $request) => Limit::perMinute(30)->by($this->rateLimitKey($request)));
    }

    private function rateLimitKey(Request $request): string
    {
        $identity = Str::lower((string) $request->user()?->getAuthIdentifier());

        return $identity !== '' ? $identity.'|'.$request->ip() : $request->ip();
    }
}
