<?php

namespace App\Jobs\Products\PageProduct;

use App\Models\PageProduct\PageProductSeoOptimization;
use App\Services\Wp\PageProduct\PageProductSeoWpPublishService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;

class PublishPageProductSeoToWpJob implements ShouldQueue, ShouldBeUnique
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    // timeout باید از timeout درخواست HTTP به وردپرس بیشتر و retry_after صف بزرگ‌تر از این باشد (مثلاً 180)
    public int $timeout = 120;
    public int $tries = 1;
    public bool $failOnTimeout = true;

    /** جلوگیری از انتشار هم‌زمانِ دوباره با دو کلیک پشت‌سرهم */
    public int $uniqueFor = 300;

    /** تا این زمان (unix) جواب 418/429 هاست دوباره امتحان می‌شود، بعد همان خطا می‌ماند */
    public int $deadline = 0; // ۰ برای jobهایی که پیش از این تغییر در صف بودند

    public function __construct(public int $optimizationId)
    {
        $this->deadline = now()->addHours(2)->timestamp;
    }

    /**
     * parstajhizat.ir: ده‌ها محصولِ تأییدشده با ۶ worker هم‌زمان (~۱۰۰ درخواست در دقیقه) به سایت می‌رفت و
     * ضدربات هاست بعد از ۱۰–۲۰ درخواست بقیه را 418 می‌داد. پس برای هر سایت یکی‌یکی و با فاصله ارسال می‌شود.
     */
    public function middleware(): array
    {
        $siteId = PageProductSeoOptimization::whereKey($this->optimizationId)->value('site_id');

        return [(new WithoutOverlapping('wp-product-seo-site-'.$siteId))->releaseAfter(15)->expireAfter($this->timeout + 30)];
    }

    // آزادسازی‌های WithoutOverlapping و صبرِ 418 نباید با $tries = 1 job را fail کنند
    public function retryUntil(): \DateTimeInterface
    {
        return now()->setTimestamp($this->deadline + 600);
    }

    public function uniqueId(): string
    {
        return (string) $this->optimizationId;
    }

    public function handle(PageProductSeoWpPublishService $service): void
    {
        $optimization = PageProductSeoOptimization::find($this->optimizationId);

        if (! $optimization) {
            return;
        }

        $cooldownKey = 'wp-product-seo-cooldown-'.$optimization->site_id;

        if ($wait = Cache::get($cooldownKey)) {
            $this->release(max(15, $wait - time()));

            return;
        }

        $result = $service->updateProduct($optimization);

        if (in_array($result['status_code'] ?? null, [418, 429], true) && time() < $this->deadline) {
            Cache::put($cooldownKey, time() + 180, 180);
            $optimization->update([
                'status' => PageProductSeoOptimization::STATUS_APPROVED,
                'wp_sync_status' => 'syncing',
                'publish_error' => 'The site\'s host is temporarily rate-limiting requests; it will be resent automatically in a few minutes.',
            ]);
            $this->release(180);

            return;
        }

        sleep(2); // فاصله‌ی کوتاه تا درخواست بعدیِ همین سایت (قفل هنوز دست این job است)
    }

    public function failed(\Throwable $e): void
    {
        PageProductSeoOptimization::whereKey($this->optimizationId)->update([
            'status' => PageProductSeoOptimization::STATUS_READY,
            'wp_sync_status' => 'failed',
            'publish_error' => mb_substr($e->getMessage(), 0, 500),
        ]);
    }
}
