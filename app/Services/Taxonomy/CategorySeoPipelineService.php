<?php

namespace App\Services\Taxonomy;

use App\Models\SiteProduct;
use App\Models\SiteProductCategory;
use App\Models\SiteTaxonomyTerm;
use App\Models\Taxonomy\TaxonomySeoOptimization;
use App\Models\User;
use App\Services\SearchConsoleInsightsService;
use App\Services\Shopify\ShopifyCollectionTerms;
use App\Services\SubscriptionService;
use App\Support\ContentLanguage;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * اجرای فلو تا مرحله‌ی پیش‌نمایش برای دسته‌بندی/برند:
 * ساخت snapshot (ترم + زیردسته‌ها + نمونه محصولات + کوئری‌های سرچ کنسول) → یک فراخوانی AI → کنترل کیفیت.
 */
class CategorySeoPipelineService
{
    private const NO_CREDIT = 'Your plan does not have enough credits left.';

    public function __construct(
        protected CategorySeoContentGenerator $generator,
        protected SubscriptionService $subscriptions,
        protected SearchConsoleInsightsService $insights,
    ) {}

    /**
     * @param  list<int>  $optimizationIds
     */
    public function run(array $optimizationIds): void
    {
        $items = TaxonomySeoOptimization::with(['term', 'site'])->whereIn('id', $optimizationIds)->get();
        $user = $items->isEmpty() ? null : User::find($items->first()->site->user_id);

        if (! $user) {
            $this->failAll($optimizationIds, new \RuntimeException('The owner of this site was not found.'));

            return;
        }

        foreach ($items as $item) {
            if (! $item->term) {
                $item->update(['status' => TaxonomySeoOptimization::STATUS_FAILED, 'error' => 'This category is no longer on the site.']);

                continue;
            }

            if (! $this->subscriptions->hasAvailableCredit($user)) {
                $item->update(['status' => TaxonomySeoOptimization::STATUS_FAILED, 'error' => self::NO_CREDIT]);

                continue;
            }

            $item->update([
                'status' => TaxonomySeoOptimization::STATUS_ANALYZING,
                'missing_fields' => $this->missing($item->term),
            ]);

            try {
                $result = $this->generator->generate(
                    $this->snapshot($item),
                    TaxonomySeoOptimization::FIELDS,
                    $user,
                    ContentLanguage::forSite($item->site),
                );

                $item->update([
                    'result' => $result,
                    'status' => TaxonomySeoOptimization::STATUS_READY,
                    'error' => null,
                ]);
            } catch (Throwable $e) {
                Log::warning('[CategorySeo] writing category content failed', [
                    'optimization_id' => $item->id,
                    'error' => $e->getMessage(),
                ]);

                $item->update(['status' => TaxonomySeoOptimization::STATUS_FAILED, 'error' => $e->getMessage()]);
            }
        }
    }

    /** فیلدهایی که همین حالا روی سایت خالی‌اند (فقط برای نمایش به کاربر، نه برای تصمیم تولید). */
    public function missing(SiteTaxonomyTerm $term): array
    {
        $missing = [];

        // متن کمتر از ۶۰ کلمه عملاً برای سئو مثل نداشتن متن است
        $words = preg_split('/\s+/u', trim(strip_tags((string) $term->description)), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        if (count($words) < 60) {
            $missing[] = 'description';
        }

        if (trim((string) $term->meta_title) === '') {
            $missing[] = 'seo_title';
        }

        if (trim((string) $term->meta_description) === '') {
            $missing[] = 'meta_description';
        }

        if (trim((string) $term->focus_keyword) === '') {
            $missing[] = 'focus_keyword';
        }

        return $missing;
    }

    /**
     * کوئری‌های سرچ کنسول همین صفحه (پرنمایش‌ترین‌ها). خالی یعنی سایت سرچ کنسول ندارد
     * یا گوگل هنوز این صفحه را برای جست‌وجویی نشان نداده است.
     *
     * @return list<array{query:string,clicks:int,impressions:int,ctr:float,position:?float}>
     */
    public function queries(SiteTaxonomyTerm $term, ?int $limit = null): array
    {
        $hash = $term->pageHash();

        if ($hash === null) {
            return [];
        }

        return $this->insights
            ->queriesForPage($term->site, $hash, $limit ?? (int) config('category_seo.queries_limit', 15))
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    public function snapshot(TaxonomySeoOptimization $item): array
    {
        $term = $item->term;

        $parent = $term->parent_external_id
            ? SiteTaxonomyTerm::where('site_id', $term->site_id)
                ->where('taxonomy', $term->taxonomy)
                ->where('external_id', $term->parent_external_id)
                ->value('name')
            : null;

        $children = SiteTaxonomyTerm::where('site_id', $term->site_id)
            ->where('taxonomy', $term->taxonomy)
            ->where('parent_external_id', $term->external_id)
            ->orderByDesc('items_count')
            ->limit(25)
            ->get(['name', 'url'])
            ->map(fn ($c) => ['name' => $c->name, 'url' => (string) $c->url])
            ->all();

        // کوئری‌های انتخابی کاربر؛ اگر چیزی انتخاب نکرده، پرنمایش‌ترین‌های همین صفحه
        $queries = $item->queries;

        if (! is_array($queries) || $queries === []) {
            $queries = $this->queries($term);
        }

        return [
            'id' => $term->id,
            'name' => $term->name,
            'label' => $term->label(),
            'parent' => $parent,
            'items_count' => $term->items_count,
            'children' => $children,
            'products' => $this->products($term),
            'description' => $term->description,
            'meta_title' => $term->meta_title,
            'meta_description' => $term->meta_description,
            'focus_keyword' => $term->focus_keyword,
            'queries' => $queries,
            'site_name' => $item->site->name ?? null,
            'custom_prompt' => $item->custom_prompt,
        ];
    }

    /**
     * نمونه محصولات همین دسته (فقط برای دسته‌بندی محصولات؛ برند و برچسب در جدول دسته‌ها نگاشت ندارند).
     *
     * @return list<array{name:string,url:string,price:?string}>
     */
    protected function products(SiteTaxonomyTerm $term): array
    {
        $externalId = match ($term->taxonomy) {
            'product_cat' => (string) $term->external_id,
            // site_product_categories keep the collection GID (ShopifyProductSync)
            ShopifyCollectionTerms::TAXONOMY => 'gid://shopify/Collection/'.$term->external_id,
            default => null,
        };

        if ($externalId === null) {
            return [];
        }

        $categoryId = SiteProductCategory::where('site_id', $term->site_id)
            ->where('external_id', $externalId)
            ->value('id');

        if (! $categoryId) {
            return [];
        }

        return SiteProduct::where('site_id', $term->site_id)
            ->where('category_id', $categoryId)
            ->where(fn ($q) => $q->whereNull('stock_status')->orWhere('stock_status', '!=', 'outofstock'))
            ->orderByDesc('id')
            ->limit(20)
            ->get(['name', 'url', 'price'])
            ->map(fn ($p) => ['name' => (string) $p->name, 'url' => (string) $p->url, 'price' => $p->price !== null ? (string) $p->price : null])
            ->all();
    }

    protected function failAll(array $ids, Throwable $e): void
    {
        Log::warning('[CategorySeo] pipeline run failed', ['error' => $e->getMessage()]);

        TaxonomySeoOptimization::whereIn('id', $ids)->update([
            'status' => TaxonomySeoOptimization::STATUS_FAILED,
            'error' => $e->getMessage(),
        ]);
    }
}
