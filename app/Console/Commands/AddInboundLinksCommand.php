<?php

namespace App\Console\Commands;

use App\Jobs\AddInboundLinksJob;
use App\Models\Article;
use App\Models\ArticleRefresh;
use App\Support\PageUrl;
use Illuminate\Console\Command;

/**
 * مقاله‌های منتشرشده‌ای که هنوز هیچ لینکی از پست‌های قدیمی سایت نگرفته‌اند، در صف لینک‌گیری می‌روند.
 * پیش‌فرض بدون AI (فقط وقتی عبارت کلیدی عیناً در پست هست)، چون کاربر این را درخواست نکرده و کریدیتش نباید خرج شود.
 */
class AddInboundLinksCommand extends Command
{
    protected $signature = 'articles:inbound-links
        {--site= : فقط همین site_id}
        {--limit=100 : حداکثر مقاله در این اجرا}
        {--ai : اجازه‌ی نوشتن جمله با AI (کریدیت کاربر)}
        {--dry : فقط تعداد را نشان بده}';

    protected $description = 'لینک از پست‌های قدیمی مرتبط به مقاله‌های منتشرشده‌ی یوتیکس که لینک ورودی ندارند';

    public function handle(): int
    {
        $linked = ArticleRefresh::where('reason', ArticleRefresh::REASON_INBOUND_LINK)
            ->where('status', ArticleRefresh::STATUS_APPLIED)
            ->pluck('after')
            ->map(fn ($after) => PageUrl::hash($after['links'][0]['url'] ?? null))
            ->filter()
            ->flip();

        $articles = Article::where('publish_status', 'published')
            ->whereNotNull('wp_permalink')
            ->when($this->option('site'), fn ($q, $site) => $q->where('website_id', $site))
            ->latest('id')
            ->get(['id', 'wp_permalink'])
            ->reject(fn (Article $a) => $linked->has(PageUrl::hash($a->wp_permalink)))
            ->take((int) $this->option('limit'));

        $this->info($articles->count().' مقاله بدون لینک ورودی'.($this->option('dry') ? '' : ' در صف رفت (هر ۲۰ ثانیه یکی).'));

        if (! $this->option('dry')) {
            // پشت‌سرهم ولی با فاصله، تا سایت‌ها زیر بار درخواست نروند
            $articles->values()->each(fn (Article $a, int $i) => AddInboundLinksJob::dispatch($a->id, (bool) $this->option('ai'))
                ->delay(now()->addSeconds($i * 20))
                ->onConnection('redis-background'));
        }

        return self::SUCCESS;
    }
}
