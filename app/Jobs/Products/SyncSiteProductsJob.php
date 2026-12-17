<?php

namespace App\Jobs\Products;

use App\Models\Site;
use App\Services\Products\SiteProductService;
use App\Services\Products\SiteProductUpdateService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

class SyncSiteProductsJob implements ShouldQueue, ShouldBeUnique
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 2;
    public int $timeout = 870; // sync بزرگ؛ زیر timeout worker products (900) و retry_after (960)
    public int $uniqueFor = 900; // تا یک سایت هم‌زمان دو بار sync نشود

    public function __construct(public int $siteId, public bool $force = false)
    {
        $this->onConnection('redis-background')->onQueue('products'); // worker جدا؛ صف کاربران را پر نکند
    }

    public function uniqueId(): string
    {
        return (string) $this->siteId;
    }

    public function backoff(): array
    {
        return [120];
    }

    public function handle(SiteProductService $service): void
    {
        $site = Site::find($this->siteId);

        if ($site && ! empty($site->url) && ($this->force
            || ! $site->products_synced_at
            || ! $site->products_synced_at->gt(now()->subHours(SiteProductUpdateService::REFRESH_AFTER_HOURS)))) {
            $service->sync($site); // ووکامرس: ۱۰۰ تای اخیر (یا products_limit کاربر پولی) | crawl: ۵۰ تای اخیر
        }

        Cache::forget(self::progressKey($this->siteId));
    }

    /** وجود این کلید = افزودن محصولی که کاربر خواسته هنوز تمام نشده (برای نوار پیشرفت فرانت) */
    public static function progressKey(int $siteId): string
    {
        return "site-products-sync:{$siteId}";
    }

    public function failed(Throwable $e): void
    {
        Cache::forget(self::progressKey($this->siteId));

        Log::error('[SyncSiteProductsJob] خطا در آپدیت محصولات', [
            'site_id' => $this->siteId,
            'error' => $e->getMessage(),
        ]);
    }
}
