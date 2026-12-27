<?php

namespace App\Providers;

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
    }
}
