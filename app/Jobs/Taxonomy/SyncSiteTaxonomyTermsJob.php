<?php

namespace App\Jobs\Taxonomy;

use App\Models\Site;
use App\Services\Wp\Taxonomy\TaxonomyTermsService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * همگام‌سازی فهرست دسته‌بندی/برند/برچسب سایت از افزونه. وضعیت در کش می‌ماند تا فرانت
 * بتواند «در حال به‌روزرسانی…» و خطای احتمالی را نشان دهد.
 */
class SyncSiteTaxonomyTermsJob implements ShouldQueue, ShouldBeUnique
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    // کاربر خودش شروعش می‌کند و چند درخواست HTTP به سایت می‌زند: صف interactive (worker timeout ۴۰۰)
    public int $timeout = 300;
    public int $tries = 1;
    public bool $failOnTimeout = true;
    public int $uniqueFor = 900;

    public function __construct(public int $siteId)
    {
        $this->onConnection('redis-background');
        $this->onQueue('interactive');
    }

    public function uniqueId(): string
    {
        return (string) $this->siteId;
    }

    public static function statusKey(int $siteId): string
    {
        return 'category-seo-terms-sync-'.$siteId;
    }

    public function handle(TaxonomyTermsService $service): void
    {
        $site = Site::with(['connection', 'shopifyConnection'])->find($this->siteId);

        if (! $site) {
            return;
        }

        Cache::put(self::statusKey($this->siteId), ['state' => 'running'], 900);

        try {
            $counts = $service->sync($site);
            Cache::put(self::statusKey($this->siteId), ['state' => 'done', 'terms' => $counts['terms'], 'at' => now()->toIso8601String()], 900);
        } catch (\Throwable $e) {
            Log::warning('category_seo.terms_sync_failed', ['site_id' => $this->siteId, 'error' => $e->getMessage()]);
            Cache::put(self::statusKey($this->siteId), ['state' => 'failed', 'error' => mb_substr($e->getMessage(), 0, 300)], 900);
        }
    }

    public function failed(\Throwable $e): void
    {
        Cache::put(self::statusKey($this->siteId), ['state' => 'failed', 'error' => mb_substr($e->getMessage(), 0, 300)], 900);
    }
}
