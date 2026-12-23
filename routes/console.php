<?php

use App\Console\Commands\RunAutopilotAgents;
use App\Services\Shopify\ShopifyTokenService;
use Illuminate\Support\Facades\Schedule;

Schedule::command(RunAutopilotAgents::class)
    ->everyMinute()
    ->withoutOverlapping(5)   // حداکثر ۵ دقیقه قفل
    ->runInBackground();
// دوری که دیسپچ شد ولی مقاله‌ای نساخت، تا ۳ بار (ساعتی) بی‌صدا دوباره اجرا می‌شود
Schedule::command('autopilot:catch-up')
    ->hourly()
    ->onOneServer()
    ->withoutOverlapping(30);
Schedule::command('products:refresh --queue')
    ->dailyAt('03:00')
    ->timezone('UTC')
    ->onOneServer()
    ->withoutOverlapping(30);
// hourly only so SERP-key failures get retried; shouldRun() still keeps it to once a day (weekly for sites with clusters)
Schedule::command('agent:keyword-research --stagger=30')
    ->hourly()
    ->withoutOverlapping();
// اول داده‌ی سرچ کنسول تازه می‌شود، بعد اتوماسیون از روی داده‌ی تازه مقاله‌ها را به‌روز می‌کند
Schedule::command('search-console:sync-all')
    ->dailyAt('04:30')
    ->timezone('UTC')
    ->onOneServer()
    ->withoutOverlapping(30);
Schedule::command('articles:auto-refresh')
    ->dailyAt('07:00')
    ->timezone('UTC')
    ->onOneServer()
    ->withoutOverlapping(30);
// Every night the titles of each site's own new posts are read so no duplicate idea is created (list only; staggered)
Schedule::call(function () {
    $delay = 0;
    \App\Models\SiteConnection::where('status', \App\Models\SiteConnection::STATUS_CONNECTED)
        ->whereNotNull('wp_url')
        ->with('site')
        ->each(function ($connection) use (&$delay) {
            if ($connection->site && app(\App\Services\Wp\PastPostsService::class)->syncIfStale($connection->site, $delay)) {
                $delay += 10;
            }
        });
})
    ->name('past-posts:sync-all')
    ->dailyAt('02:00')
    ->timezone('UTC')
    ->onOneServer()
    ->withoutOverlapping(30);
// Expire subscriptions that hit their plan's article cap (× 1/3/6 months) and turn off their Agent
Schedule::command('subscriptions:enforce-article-limits')
    ->dailyAt('00:30')
    ->timezone('UTC')
    ->onOneServer()
    ->withoutOverlapping(30);
// وضعیت ایندکس مقاله‌های تولیدشده در گوگل (فقط برای پنل ادمین)
Schedule::command('search-console:check-indexing')
    ->dailyAt('05:30')
    ->timezone('UTC')
    ->onOneServer()
    ->withoutOverlapping(30);
// renewal email to users whose plan ended yesterday
Schedule::command('subscriptions:notify-expired')
    ->dailyAt('15:00')
    ->timezone('UTC')
    ->onOneServer()
    ->withoutOverlapping(30);

// Shopify refresh tokens expire after 90 days without use
Schedule::call(fn () => app(ShopifyTokenService::class)->refreshIdle())
    ->name('shopify:refresh-idle-tokens')
    ->dailyAt('02:00')
    ->timezone('UTC')
    ->onOneServer();
