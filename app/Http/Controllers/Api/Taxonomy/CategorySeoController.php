<?php

namespace App\Http\Controllers\Api\Taxonomy;

use App\Http\Controllers\Controller;
use App\Jobs\Taxonomy\PublishCategorySeoToWpJob;
use App\Jobs\Taxonomy\RunCategorySeoPipelineJob;
use App\Jobs\Taxonomy\SyncSiteTaxonomyTermsJob;
use App\Models\Site;
use App\Models\SiteTaxonomyTerm;
use App\Models\Taxonomy\TaxonomySeoOptimization;
use App\Services\Products\PageProduct\ProductContentSanitizer;
use App\Services\SearchConsoleInsightsService;
use App\Services\SubscriptionService;
use App\Services\Taxonomy\CategorySeoPipelineService;
use App\Services\Wp\Taxonomy\TaxonomyTermsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\Rule;

/**
 * سئوی دسته‌بندی‌ها و برندها: انتخاب دسته → کوئری‌های سرچ کنسول → نوشتن متن با AI →
 * پیش‌نمایش و ویرایش → تأیید → انتشار روی وردپرس.
 */
class CategorySeoController extends Controller
{
    protected const PER_PAGE = 20;

    /** سقف‌ها باید با فرانت و پلاگین یکی باشند. */
    private const MAX_INTRO = 600;
    private const MAX_DESCRIPTION = 60000;
    private const MAX_SEO_TITLE = 120;
    private const MAX_META_DESCRIPTION = 400;
    private const MAX_FOCUS_KEYWORD = 190;
    private const MAX_FAQ_ITEMS = 8;

    /** فهرست نتایج (آخرین نوبت یا نوبت خواسته‌شده). */
    public function index(Request $request, Site $site): JsonResponse
    {
        $this->authorizeSiteAccess($request, $site);

        $current = (int) TaxonomySeoOptimization::where('site_id', $site->id)->max('batch');
        $batch = $request->filled('batch') ? (int) $request->query('batch') : $current;

        // بدون batch: نوبت آخر + هر نتیجه‌ی منتشرنشده از نوبت‌های قبل (وگرنه نوبت جدید آن‌ها را پنهان می‌کرد)
        $items = TaxonomySeoOptimization::where('site_id', $site->id)
            ->when($request->filled('batch'), fn ($q) => $q->where('batch', $batch), fn ($q) => $q->where(fn ($w) => $w
                ->where('batch', $current)
                ->orWhereNotIn('status', [TaxonomySeoOptimization::STATUS_PUBLISHED, TaxonomySeoOptimization::STATUS_FAILED])))
            ->with('term:id,name,url,taxonomy,items_count')
            ->orderByDesc('id')
            ->get();

        return response()->json([
            'batch' => $batch,
            'data' => $items->map(fn (TaxonomySeoOptimization $o) => $this->row($o))->values(),
        ]);
    }

    /**
     * فهرست دسته‌بندی/برند/برچسب سایت برای انتخاب، با آمار سرچ کنسول و وضعیت متن فعلی.
     */
    public function terms(Request $request, Site $site, SubscriptionService $subscriptions, SearchConsoleInsightsService $insights, TaxonomyTermsService $service): JsonResponse
    {
        $this->authorizeSiteAccess($request, $site);

        $validated = $request->validate([
            'taxonomy' => ['nullable', 'string', Rule::in(array_keys(SiteTaxonomyTerm::LABELS))],
            'search' => 'nullable|string|max:100',
            'filter' => ['nullable', Rule::in(['all', 'no_text', 'has_text', 'optimized'])],
            'sort' => ['nullable', Rule::in(['impressions', 'items', 'name'])],
            'page' => 'nullable|integer|min:1',
        ]);

        $taxonomies = SiteTaxonomyTerm::where('site_id', $site->id)
            ->selectRaw('taxonomy, COUNT(*) as total')
            ->groupBy('taxonomy')
            ->pluck('total', 'taxonomy')
            ->map(fn ($total, $taxonomy) => [
                'taxonomy' => $taxonomy,
                'label' => SiteTaxonomyTerm::LABELS[$taxonomy] ?? $taxonomy,
                'count' => (int) $total,
            ])
            ->values()
            ->all();

        $taxonomy = $validated['taxonomy'] ?? ($taxonomies[0]['taxonomy'] ?? 'product_cat');

        // نتیجه‌ی باز (منتشرنشده) و منتشرشده‌ی هر ترم، برای نشان‌دادن وضعیت در فهرست
        $states = TaxonomySeoOptimization::where('site_id', $site->id)
            ->selectRaw('site_taxonomy_term_id, MAX(status = ?) as published, MAX(status NOT IN (?, ?)) as open', [
                TaxonomySeoOptimization::STATUS_PUBLISHED,
                TaxonomySeoOptimization::STATUS_PUBLISHED,
                TaxonomySeoOptimization::STATUS_FAILED,
            ])
            ->groupBy('site_taxonomy_term_id')
            ->get()
            ->keyBy('site_taxonomy_term_id');

        $query = SiteTaxonomyTerm::where('site_id', $site->id)->where('taxonomy', $taxonomy);

        if ($search = trim((string) ($validated['search'] ?? ''))) {
            $query->where('name', 'like', '%'.$search.'%');
        }

        $filter = $validated['filter'] ?? 'all';

        if ($filter === 'optimized') {
            $query->whereIn('id', $states->filter(fn ($s) => (int) $s->published === 1)->keys()->all() ?: [0]);
        } elseif ($filter === 'no_text') {
            $query->where(fn ($q) => $q->whereNull('description')->orWhereRaw("CHAR_LENGTH(description) < 300"));
        } elseif ($filter === 'has_text') {
            $query->whereRaw("CHAR_LENGTH(COALESCE(description, '')) >= 300");
        }

        $metrics = $insights->pageMetrics($site);

        $sort = $validated['sort'] ?? 'items';

        // مرتب‌سازی بر اساس نمایش گوگل روی مجموعه‌ی همین صفحه انجام می‌شود (آمار در جدول نیست)
        $paginator = $query
            ->when($sort === 'name', fn ($q) => $q->orderBy('name'))
            ->when($sort !== 'name', fn ($q) => $q->orderByDesc('items_count')->orderBy('name'))
            ->paginate(self::PER_PAGE, ['*'], 'page', $validated['page'] ?? 1);

        $rows = collect($paginator->items())->map(function (SiteTaxonomyTerm $term) use ($metrics, $states) {
            $metric = $metrics[(string) $term->pageHash()] ?? null;
            $state = $states[$term->id] ?? null;
            $words = count(preg_split('/\s+/u', trim(strip_tags((string) $term->description)), -1, PREG_SPLIT_NO_EMPTY) ?: []);

            return [
                'id' => $term->id,
                'name' => $term->name,
                'url' => $term->url,
                'taxonomy' => $term->taxonomy,
                'items_count' => $term->items_count,
                'description_words' => $words,
                'has_seo_title' => trim((string) $term->meta_title) !== '',
                'has_meta_description' => trim((string) $term->meta_description) !== '',
                'clicks' => $metric['clicks'] ?? null,
                'impressions' => $metric['impressions'] ?? null,
                'position' => $metric['position'] ?? null,
                'published' => (bool) ((int) ($state->published ?? 0)),
                'in_progress' => (bool) ((int) ($state->open ?? 0)),
            ];
        });

        if ($sort === 'impressions') {
            $rows = $rows->sortByDesc(fn ($r) => $r['impressions'] ?? -1)->values();
        }

        return response()->json([
            'data' => $rows->all(),
            'taxonomy' => $taxonomy,
            'taxonomies' => $taxonomies,
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'total' => $paginator->total(),
            ],
            'limits' => $this->limits($request, $subscriptions),
            'sync' => $this->syncStatus($site),
            'unavailable_reason' => $service->unavailableReason($site),
            'has_search_console' => $insights->property($site) !== null,
        ]);
    }

    /** شروع همگام‌سازی فهرست دسته‌بندی‌ها از سایت (پس‌زمینه). */
    public function syncTerms(Request $request, Site $site, TaxonomyTermsService $service): JsonResponse
    {
        $this->authorizeSiteAccess($request, $site);

        if ($reason = $service->unavailableReason($site)) {
            return response()->json(['message' => $reason], 422);
        }

        $status = $this->syncStatus($site);

        if (($status['state'] ?? null) === 'running') {
            return response()->json(['message' => 'به‌روزرسانی فهرست همین حالا در جریان است.', 'sync' => $status], 409);
        }

        Cache::put(SyncSiteTaxonomyTermsJob::statusKey($site->id), ['state' => 'running'], 900);
        SyncSiteTaxonomyTermsJob::dispatch($site->id);

        return response()->json(['message' => 'به‌روزرسانی فهرست دسته‌بندی‌ها آغاز شد.', 'sync' => ['state' => 'running']], 202);
    }

    public function syncTermsStatus(Request $request, Site $site): JsonResponse
    {
        $this->authorizeSiteAccess($request, $site);

        return response()->json(['sync' => $this->syncStatus($site)]);
    }

    /**
     * کوئری‌های سرچ کنسول همین صفحه‌ی دسته، برای انتخاب کاربر پیش از نوشتن متن.
     * (ترم با آی‌دی داخلی می‌آید؛ مالکیت سایت بررسی می‌شود.)
     */
    public function queries(Request $request, Site $site, int $term, CategorySeoPipelineService $pipeline): JsonResponse
    {
        $this->authorizeSiteAccess($request, $site);

        $model = SiteTaxonomyTerm::where('site_id', $site->id)->findOrFail($term);

        return response()->json([
            'data' => $pipeline->queries($model, 30),
            'term' => ['id' => $model->id, 'name' => $model->name, 'url' => $model->url],
        ]);
    }

    /** شروع نوشتن متن برای دسته‌های انتخاب‌شده. */
    public function store(Request $request, Site $site, SubscriptionService $subscriptions): JsonResponse
    {
        $this->authorizeSiteAccess($request, $site);

        $max = (int) config('category_seo.max_terms', 50);

        $validated = $request->validate([
            'term_ids' => 'required|array|min:1|max:'.$max,
            'term_ids.*' => 'integer|distinct',
            'queries' => 'nullable|array|max:30',
            'queries.*' => 'string|max:200',
            'custom_prompt' => 'nullable|string|max:1000',
        ]);

        $termIds = array_values(array_map('intval', $validated['term_ids']));
        $customPrompt = trim((string) ($validated['custom_prompt'] ?? '')) ?: null;
        $queries = array_values(array_filter(array_map('trim', (array) ($validated['queries'] ?? []))));

        if (($customPrompt !== null || $queries !== []) && count($termIds) !== 1) {
            return response()->json(['message' => 'انتخاب کوئری و دستور دلخواه فقط وقتی یک دسته‌بندی انتخاب شده ممکن است.'], 422);
        }

        $terms = SiteTaxonomyTerm::where('site_id', $site->id)->whereIn('id', $termIds)->get();

        if ($terms->count() !== count($termIds)) {
            return response()->json(['message' => 'برخی از دسته‌بندی‌های انتخاب‌شده معتبر نیستند. فهرست را تازه کنید.'], 422);
        }

        if (! $subscriptions->getActiveSubscription($request->user())) {
            return response()->json(['message' => 'اشتراک فعالی برای شما یافت نشد.'], 402);
        }

        if (! $subscriptions->hasAvailableCredit($request->user())) {
            return response()->json(['message' => 'کریدیت باقی‌مانده‌ی اشتراک شما کافی نیست.'], 402);
        }

        // دسته‌ای که نتیجه‌ی منتشرنشده دارد دوباره هزینه نمی‌شود
        $open = TaxonomySeoOptimization::where('site_id', $site->id)
            ->whereIn('site_taxonomy_term_id', $termIds)
            ->whereNotIn('status', [TaxonomySeoOptimization::STATUS_PUBLISHED, TaxonomySeoOptimization::STATUS_FAILED])
            ->pluck('site_taxonomy_term_id')
            ->all();

        $alreadyOpen = count(array_intersect($termIds, $open));
        $termIds = array_values(array_diff($termIds, $open));

        if ($termIds === []) {
            return response()->json([
                'message' => 'این دسته‌بندی‌ها از قبل در فهرست نتایج هستند و هنوز منتشر نشده‌اند؛ از همان فهرست بررسی و منتشرشان کنید.',
                'code' => 'already_in_progress',
            ], 422);
        }

        $limits = $this->limits($request, $subscriptions);

        if ($limits['is_free'] && count($termIds) > $limits['remaining']) {
            return response()->json([
                'message' => $limits['remaining'] === 0
                    ? "سهمیه‌ی رایگان شما ({$limits['free_limit']} دسته‌بندی) تمام شده است. برای ادامه، پلن خود را به پرو ارتقا دهید."
                    : "در پلن رایگان فقط {$limits['remaining']} دسته‌بندی دیگر می‌توانید بنویسید. تعداد انتخاب‌ها را کم کنید یا پلن خود را ارتقا دهید.",
                'code' => 'free_limit_reached',
                'limits' => $limits,
            ], 402);
        }

        $batch = (int) TaxonomySeoOptimization::where('site_id', $site->id)->max('batch') + 1;
        $ids = [];

        foreach ($termIds as $termId) {
            $ids[] = TaxonomySeoOptimization::create([
                'site_id' => $site->id,
                'site_taxonomy_term_id' => $termId,
                'batch' => $batch,
                'status' => TaxonomySeoOptimization::STATUS_PENDING,
                'custom_prompt' => $customPrompt,
                // کوئری‌های انتخابی کاربر؛ خالی یعنی خود سیستم پرنمایش‌ترین‌ها را بردارد
                'queries' => $queries === [] ? null : array_map(fn ($q) => ['query' => $q], $queries),
            ])->id;
        }

        foreach (array_chunk($ids, RunCategorySeoPipelineJob::CHUNK) as $chunk) {
            RunCategorySeoPipelineJob::dispatch($chunk);
        }

        return response()->json([
            'message' => $alreadyOpen > 0
                ? 'نوشتن متن '.count($ids).' دسته‌بندی آغاز شد. '.$alreadyOpen.' مورد از قبل در فهرست نتایج بود.'
                : 'نوشتن متن سئوی دسته‌بندی‌ها آغاز شد.',
            'batch' => $batch,
            'added' => count($ids),
            'already_open' => $alreadyOpen,
        ], 202);
    }

    /** پیش‌نمایش: متن فعلی سایت در برابر متن پیشنهادی. */
    public function show(Request $request, Site $site, TaxonomySeoOptimization $optimization): JsonResponse
    {
        $this->authorizeSiteAccess($request, $site);
        abort_if($optimization->site_id !== $site->id, 404);

        $term = $optimization->term;

        return response()->json(['data' => $this->row($optimization) + [
            'current' => [
                'description' => $term?->description,
                'seo_title' => $term?->meta_title,
                'meta_description' => $term?->meta_description,
                'focus_keyword' => $term?->focus_keyword,
            ],
            'proposed' => $optimization->result,
            'queries' => $optimization->queries ?? [],
        ]]);
    }

    /** ویرایش دستی نتیجه پیش از تأیید. */
    public function update(Request $request, Site $site, TaxonomySeoOptimization $optimization): JsonResponse
    {
        $this->authorizeSiteAccess($request, $site);
        abort_if($optimization->site_id !== $site->id, 404);

        if (! in_array($optimization->status, [TaxonomySeoOptimization::STATUS_READY, TaxonomySeoOptimization::STATUS_APPROVED], true)) {
            return response()->json(['message' => 'این مورد قابل ویرایش نیست.'], 422);
        }

        if ($optimization->wp_sync_status === 'syncing') {
            return response()->json(['message' => 'این مورد در حال ارسال به سایت است؛ کمی بعد دوباره تلاش کنید.'], 409);
        }

        $validated = $request->validate([
            'intro' => 'sometimes|required|string|max:'.self::MAX_INTRO,
            'description' => 'sometimes|required|string|max:'.self::MAX_DESCRIPTION,
            'seo_title' => 'sometimes|required|string|max:'.self::MAX_SEO_TITLE,
            'meta_description' => 'sometimes|required|string|max:'.self::MAX_META_DESCRIPTION,
            'focus_keyword' => 'sometimes|required|string|max:'.self::MAX_FOCUS_KEYWORD,
            'faq' => 'sometimes|array|max:'.self::MAX_FAQ_ITEMS,
            'faq.*.question' => 'required|string|max:300',
            'faq.*.answer' => 'required|string|max:1500',
        ]);

        if ($validated === []) {
            return response()->json(['message' => 'تغییری ارسال نشده است.'], 422);
        }

        $result = (array) $optimization->result;
        $edited = (array) ($result['edited_fields'] ?? []);

        foreach ($validated as $field => $value) {
            // همان پاک‌سازی تولید: HTML محدود برای متن، تک‌خطی برای بقیه
            $result[$field] = match ($field) {
                'description' => ProductContentSanitizer::html((string) $value),
                'faq' => ProductContentSanitizer::faq((array) $value, self::MAX_FAQ_ITEMS),
                default => ProductContentSanitizer::plainLine((string) $value),
            };

            if ($result[$field] === '' || $result[$field] === []) {
                return response()->json(['message' => 'مقدار «'.$field.'» بعد از پاک‌سازی خالی شد.'], 422);
            }

            $edited[] = $field;
        }

        $result['edited_fields'] = array_values(array_unique($edited));

        $optimization->update(['result' => $result]);

        return response()->json(['message' => 'تغییرات ذخیره شد.', 'data' => ['proposed' => $result]]);
    }

    /** تأیید کاربر و ارسال فیلدهای انتخاب‌شده به وردپرس. */
    public function approve(Request $request, Site $site, TaxonomySeoOptimization $optimization, TaxonomyTermsService $service): JsonResponse
    {
        $this->authorizeSiteAccess($request, $site);
        abort_if($optimization->site_id !== $site->id, 404);

        if (! in_array($optimization->status, [TaxonomySeoOptimization::STATUS_READY, TaxonomySeoOptimization::STATUS_APPROVED], true)) {
            return response()->json(['message' => 'این مورد آماده‌ی تأیید نیست.'], 422);
        }

        if ($optimization->wp_sync_status === 'syncing') {
            return response()->json(['message' => 'این مورد در حال ارسال به سایت است.'], 409);
        }

        $validated = $request->validate([
            'fields' => 'required|array|min:1',
            'fields.*' => ['string', Rule::in(TaxonomySeoOptimization::FIELDS)],
        ]);

        $fields = array_values(array_intersect($validated['fields'], array_keys((array) $optimization->result)));

        if ($fields === []) {
            return response()->json(['message' => 'فیلد قابل تأییدی انتخاب نشده است.'], 422);
        }

        if ($reason = $service->unavailableReason($site)) {
            return response()->json(['message' => $reason], 422);
        }

        $optimization->update([
            'approved_fields' => $fields,
            'status' => TaxonomySeoOptimization::STATUS_APPROVED,
            'wp_sync_status' => 'not_synced',
            'publish_error' => null,
        ]);

        PublishCategorySeoToWpJob::dispatch($optimization->id);

        return response()->json(['message' => 'تغییرات تأیید شد و در حال ارسال به سایت است.'], 202);
    }

    /** تلاش دوباره برای موردی که خطا خورده. */
    public function retry(Request $request, Site $site, TaxonomySeoOptimization $optimization, SubscriptionService $subscriptions): JsonResponse
    {
        $this->authorizeSiteAccess($request, $site);
        abort_if($optimization->site_id !== $site->id, 404);

        if ($optimization->status !== TaxonomySeoOptimization::STATUS_FAILED) {
            return response()->json(['message' => 'فقط موارد خطادار قابل تلاش دوباره هستند.'], 422);
        }

        if (! $subscriptions->getActiveSubscription($request->user())) {
            return response()->json(['message' => 'اشتراک فعالی برای شما یافت نشد.'], 402);
        }

        if (! $subscriptions->hasAvailableCredit($request->user())) {
            return response()->json(['message' => 'کریدیت باقی‌مانده‌ی اشتراک شما کافی نیست.'], 402);
        }

        $optimization->update(['status' => TaxonomySeoOptimization::STATUS_PENDING, 'error' => null]);

        RunCategorySeoPipelineJob::dispatch([$optimization->id]);

        return response()->json(['message' => 'تلاش دوباره آغاز شد.'], 202);
    }

    /**
     * @return array<string, mixed>
     */
    protected function row(TaxonomySeoOptimization $o): array
    {
        return [
            'id' => $o->token,
            'status' => $o->status,
            'error' => $o->error,
            'missing_fields' => $o->missing_fields ?? [],
            'wp_sync_status' => $o->wp_sync_status,
            'publish_error' => $o->publish_error,
            'published_at' => $o->published_at?->toIso8601String(),
            'term' => [
                'id' => $o->term?->id,
                'name' => $o->term?->name,
                'url' => $o->term?->url,
                'taxonomy' => $o->term?->taxonomy,
                'label' => $o->term?->label(),
                'items_count' => $o->term?->items_count,
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function syncStatus(Site $site): array
    {
        $cached = (array) Cache::get(SyncSiteTaxonomyTermsJob::statusKey($site->id), []);
        $last = SiteTaxonomyTerm::where('site_id', $site->id)->max('synced_at');

        return $cached + [
            'state' => $last ? 'done' : 'never',
            'last_synced_at' => $last,
            'terms' => SiteTaxonomyTerm::where('site_id', $site->id)->count(),
        ];
    }

    protected function authorizeSiteAccess(Request $request, Site $site): void
    {
        abort_if($site->user_id !== $request->user()->id, 403, 'دسترسی مجاز نیست.');
    }

    /**
     * سقف انتخاب بر اساس پلن: پلن رایگان در مجموع config('category_seo.free_limit') دسته.
     *
     * @return array{is_free:bool, max_selectable:int, free_limit:?int, used:?int, remaining:?int}
     */
    protected function limits(Request $request, SubscriptionService $subscriptions): array
    {
        $max = (int) config('category_seo.max_terms', 50);

        if ($subscriptions->hasActivePaidPlan($request->user())) {
            return ['is_free' => false, 'max_selectable' => $max, 'free_limit' => null, 'used' => null, 'remaining' => null];
        }

        $freeLimit = (int) config('category_seo.free_limit', 2);

        $used = TaxonomySeoOptimization::whereIn('site_id', Site::where('user_id', $request->user()->id)->select('id'))
            ->where('status', '!=', TaxonomySeoOptimization::STATUS_FAILED)
            ->count();

        $remaining = max(0, $freeLimit - $used);

        return [
            'is_free' => true,
            'max_selectable' => min($max, $remaining),
            'free_limit' => $freeLimit,
            'used' => $used,
            'remaining' => $remaining,
        ];
    }
}
