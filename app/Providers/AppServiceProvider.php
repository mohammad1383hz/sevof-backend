<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Facades\URL;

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
        // پیش‌فرض ۱ میلیون: preg_replace روی صفحه‌ی ۲.۳ مگابایتی (zirforosh.com) null برمی‌گرداند و کل صفحه «خالی» خوانده می‌شد
        ini_set('pcre.backtrack_limit', '10000000');

        // Per store. A plain "throttle:120,1" would ask the JWT guard for a user and choke on Shopify's token.
        RateLimiter::for('shopify-app', fn (Request $request) => Limit::perMinute(120)
            ->by((string) $request->attributes->get('shopify_shop')));
    }
}
