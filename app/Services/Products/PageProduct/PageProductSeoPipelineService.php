<?php

namespace App\Services\Products\PageProduct;

use App\Models\PageProduct\PageProductSeoOptimization;
use App\Models\SiteProduct;
use App\Models\SiteProductCategory;
use App\Models\User;
use App\Services\SubscriptionService;
use App\Services\Products\SiteProductService;
use App\Services\Wp\PageProduct\PageProductSeoWpPublishService;
use App\Support\ContentLanguage;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * اجرای فلو تا مرحله‌ی پیش‌نمایش:
 * نقص‌ها (Laravel) → تولید (یک فراخوانی AI برای هر محصول) → کنترل کیفیت.
 *
 * سرچ اینترنتی و کلاسیفایر حذف شده‌اند؛ همه‌ی محصولات از یک مسیر می‌گذرند
 * و اطلاعات بر اساس داده‌ی خود محصول و دانش مطمئن مدل تولید می‌شود.
 */
class PageProductSeoPipelineService
{
    private const NO_CREDIT = 'You don\'t have enough credit left.';

    /** @var array<int, list<string>> نمونه‌های توضیح کوتاه هر سایت در همین اجرا */
    private array $shortSamples = [];

    public function __construct(
        protected PageProductGapDetectionService $gaps,
        protected PageProductContentGeneratorService $generator,
        protected SubscriptionService $subscriptions,
        protected PageProductSeoPublisherResolver $publishers,
    ) {
    }

    /**
     * @param  list<int>  $optimizationIds
     */
    public function run(array $optimizationIds): void
    {
        $items = PageProductSeoOptimization::with(['product.category', 'site.shopifyConnection'])->whereIn('id', $optimizationIds)->get();

        // مصرف توکن و کریدیت روی اشتراک صاحب سایت ثبت می‌شود
        $user = $items->isEmpty() ? null : User::find($items->first()->site->user_id);

        if (! $user) {
            $this->failAll($optimizationIds, new \RuntimeException('This site\'s user was not found.'));

            return;
        }

        $categories = SiteProductCategory::whereIn('id', $items->pluck('product.category_id')->filter()->unique())
            ->pluck('name', 'id')
            ->all();

        // محصولاتی که سئویشان قبلاً منتشر شده، دوباره عنوان/متای سئو نمی‌خواهند
        $seoDone = PageProductSeoOptimization::where('status', PageProductSeoOptimization::STATUS_PUBLISHED)
            ->whereIn('site_product_id', $items->pluck('site_product_id'))
            ->pluck('site_product_id')
            ->flip()
            ->all();

        $snapshots = [];
        $missingMap = [];

        foreach ($items as $item) {
            if (! $item->product) {
                $item->update(['status' => PageProductSeoOptimization::STATUS_FAILED, 'error' => 'Product not found.']);

                continue;
            }

            // platform comes from the site's connection; Shopify has no short description/focus keyword
            $snapshot = $this->gaps->snapshot($item->product, $categories, $this->publishers->isShopify($item->site));

            if ($this->publishers->platform($item->site) === PageProductSeoPublisherResolver::WORDPRESS) {
                $snapshot = $this->withLiveData($snapshot, $item, isset($seoDone[$item->site_product_id]));
            } elseif (! isset($seoDone[$item->site_product_id])) {
                // Shopify: the synced product carries its current SEO title/description (seo{title,description})
                $shopifySeo = (array) data_get($item->product->raw_data, 'seo', []);
                $snapshot['existing_seo'] = [
                    'meta_title' => trim((string) ($shopifySeo['title'] ?? '')),
                    'meta_description' => trim((string) ($shopifySeo['description'] ?? '')),
                    'focus_keyword' => '',
                    'source' => 'shopify',
                ];
            }

            $missing = $this->gaps->missing($snapshot, isset($seoDone[$item->site_product_id]));

            // کاربر دستور داده: توضیحات حتماً (حتی اگر فعلی کامل باشد) طبق دستورش نوشته می‌شود
            if ($item->custom_prompt) {
                $snapshot['custom_prompt'] = $item->custom_prompt;
                $missing = in_array('description', $missing, true) ? $missing : [...$missing, 'description'];
            }

            if (in_array('short_description', $missing, true)) {
                $snapshot['short_style_samples'] = $this->shortStyleSamples($item->site_id, $item->site_product_id);
            }

            if ($missing === []) {
                $item->update(['status' => PageProductSeoOptimization::STATUS_SKIPPED, 'missing_fields' => []]);

                continue;
            }

            $item->update(['status' => PageProductSeoOptimization::STATUS_ANALYZING, 'missing_fields' => $missing]);

            $snapshots[$item->id] = $snapshot;
            $missingMap[$item->id] = $missing;
        }

        if ($snapshots === []) {
            return;
        }

        if (! $this->subscriptions->hasAvailableCredit($user)) {
            PageProductSeoOptimization::whereIn('id', array_keys($snapshots))->update([
                'status' => PageProductSeoOptimization::STATUS_FAILED,
                'error' => self::NO_CREDIT,
            ]);

            return;
        }

        foreach ($items->whereIn('id', array_keys($snapshots)) as $item) {
            // قبل از هر تولید، کریدیت چک می‌شود تا مصرف از اشتراک بیشتر نشود
            if (! $this->subscriptions->hasAvailableCredit($user)) {
                $item->update(['status' => PageProductSeoOptimization::STATUS_FAILED, 'error' => self::NO_CREDIT]);

                continue;
            }

            try {
                $result = $this->generator->generate(
                    $snapshots[$item->id],
                    $missingMap[$item->id],
                    $user,
                    ContentLanguage::forSite($item->site),
                );

                $item->update([
                    'needs_search' => false,
                    'search_data' => null,
                    'result' => $result,
                    'status' => PageProductSeoOptimization::STATUS_READY,
                    'error' => null,
                ]);
            } catch (Throwable $e) {
                Log::warning('[PageProductSeo] بهینه‌سازی محصول ناموفق بود', [
                    'optimization_id' => $item->id,
                    'error' => $e->getMessage(),
                ]);

                $item->update(['status' => PageProductSeoOptimization::STATUS_FAILED, 'error' => $e->getMessage()]);
            }
        }
    }

    /**
     * وضعیت واقعی سایت، چون داده‌ی همگام‌سازی (Store API) عنوان/متای سئو، ویژگی‌های سفارشی و FAQ قالب را ندارد:
     *  ۱) پلاگین یوتیکس (دقیق، با کلمه‌ی کلیدی)؛
     *  ۲) بدون پلاگین (کاربر رایگان/پلاگین قدیمی): صفحه‌ی عمومی محصول، همان چیزی که گوگل می‌بیند.
     */
    protected function withLiveData(array $snapshot, PageProductSeoOptimization $item, bool $seoDone): array
    {
        $seo = $seoDone ? null : app(PageProductSeoWpPublishService::class)->existingSeo($item->product, $item->site->connection);
        $snapshot['focus_keyword'] = $seo['focus_keyword'] ?? null;

        $needPage = ! $seoDone || $snapshot['attributes'] === [] || ! $snapshot['has_faq'];
        $html = $needPage ? app(SiteProductService::class)->publicPageHtml((string) $item->product->url) : null;
        $page = $html !== null ? $this->gaps->pageSignals($html, (string) $snapshot['name']) : null;

        if ($page !== null) {
            $snapshot['page_has_specs'] = $page['has_specs'];
            $snapshot['page_has_faq'] = $page['has_faq'];
        }

        if (! $seoDone) {
            // عنوان و متا: همان که روی صفحه چاپ شده (Yoast با قالب پیش‌فرض فیلد خودش را خالی می‌گذارد ولی عنوان درست چاپ می‌کند)؛
            // کلمه‌ی کلیدی روی صفحه نیست و فقط از پلاگین می‌آید
            $snapshot['existing_seo'] = [
                'meta_title' => ($page['seo']['meta_title'] ?? '') ?: (string) ($seo['meta_title'] ?? ''),
                'meta_description' => ($page['seo']['meta_description'] ?? '') ?: (string) ($seo['meta_description'] ?? ''),
                'focus_keyword' => (string) ($seo['focus_keyword'] ?? ''),
                'source' => $seo !== null ? 'plugin' : 'page',
            ];
        }

        return $snapshot;
    }

    /**
     * توضیح کوتاه چند محصول دیگر همین فروشگاه که خود فروشنده نوشته (نه یوتیکس)،
     * تا توضیح کوتاه تازه همان قالب را داشته باشد (مثلاً لیست بولت به‌جای یک جمله).
     *
     * @return list<string>
     */
    protected function shortStyleSamples(int $siteId, int $exceptId): array
    {
        $minWords = (int) config('page_product_seo.min_short_description_words', 8);

        return $this->shortSamples[$siteId] ??= SiteProduct::where('site_id', $siteId)
            ->where('id', '!=', $exceptId)
            ->whereNotNull('short_description')
            ->where('short_description', '!=', '')
            ->whereNotIn('id', PageProductSeoOptimization::where('status', PageProductSeoOptimization::STATUS_PUBLISHED)->select('site_product_id'))
            ->latest('id')
            ->limit(40)
            ->pluck('short_description')
            ->filter(fn ($s) => count(preg_split('/\s+/u', trim(strip_tags((string) $s)), -1, PREG_SPLIT_NO_EMPTY)) >= $minWords)
            ->take(3)
            ->values()
            ->all();
    }

    protected function failAll(array $ids, Throwable $e): void
    {
        Log::warning('[PageProductSeo] pipeline failed', ['error' => $e->getMessage()]);

        PageProductSeoOptimization::whereIn('id', $ids)->update([
            'status' => PageProductSeoOptimization::STATUS_FAILED,
            'error' => $e->getMessage(),
        ]);
    }
}
