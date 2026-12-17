<?php

namespace App\Jobs\Taxonomy;

use App\Models\Taxonomy\TaxonomySeoOptimization;
use App\Services\Taxonomy\CategorySeoPublishService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;

class PublishCategorySeoToWpJob implements ShouldQueue, ShouldBeUnique
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $timeout = 120;
    public int $tries = 1;
    public bool $failOnTimeout = true;

    /** جلوگیری از ارسال دوباره با دو کلیک پشت‌سرهم */
    public int $uniqueFor = 300;

    public function __construct(public int $optimizationId) {}

    /** مثل سئوی محصول: برای هر سایت یکی‌یکی، تا ضدربات هاست درخواست‌ها را 418 نکند. */
    public function middleware(): array
    {
        $siteId = TaxonomySeoOptimization::whereKey($this->optimizationId)->value('site_id');

        return [(new WithoutOverlapping('wp-category-seo-site-'.$siteId))->releaseAfter(15)->expireAfter($this->timeout + 30)];
    }

    public function retryUntil(): \DateTimeInterface
    {
        return now()->addMinutes(30);
    }

    public function uniqueId(): string
    {
        return (string) $this->optimizationId;
    }

    public function handle(CategorySeoPublishService $service): void
    {
        $optimization = TaxonomySeoOptimization::with(['term', 'site.connection', 'site.shopifyConnection'])->find($this->optimizationId);

        if (! $optimization) {
            return;
        }

        $service->publish($optimization);

        sleep(2); // short gap before the next request to the same site (this job still holds the lock)
    }

    public function failed(\Throwable $e): void
    {
        TaxonomySeoOptimization::whereKey($this->optimizationId)->update([
            'status' => TaxonomySeoOptimization::STATUS_READY,
            'wp_sync_status' => 'failed',
            'publish_error' => mb_substr($e->getMessage(), 0, 500),
        ]);
    }
}
