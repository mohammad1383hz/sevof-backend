<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\InsufficientCreditException;
use App\Http\Controllers\Controller;
use App\Jobs\SeoAuditFixJob;
use App\Jobs\SeoAutoFixJob;
use App\Models\SeoAiAnswer;
use App\Models\SeoAudit;
use App\Models\SeoAuditIssue;
use App\Models\Site;
use App\Services\SeoAudit\IssueCatalog;
use App\Services\SeoAudit\SeoAuditFixService;
use App\Services\SeoAudit\SeoAuditService;
use App\Services\SeoAudit\SeoAutoFixService;
use App\Services\SubscriptionService;
use App\Services\Wp\SiteSeoService;
use App\Services\Wp\WordPressConnectionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * «سئو دکتر»: اسکن رایگان سایت، گزارش ایرادها و رفع آن‌ها (رفع کریدیت می‌خواهد).
 */
class SeoAuditController extends Controller
{
    public function show(Request $request, Site $site, SeoAuditService $audits, SeoAuditFixService $fixes, SubscriptionService $subscriptions, SeoAutoFixService $agent): JsonResponse
    {
        $this->authorizeSite($request, $site);
        $audit = $audits->latest($site);
        $user = $request->user();
        $previous = $audit ? SeoAudit::where('site_id', $site->id)->where('id', '<', $audit->id)->where('status', SeoAudit::STATUS_DONE)->latest('id')->first() : null;

        $failed = $audit ? $audits->lastFailed($site, $audit) : null;

        return response()->json(['data' => [
            'audit' => $audit ? $this->auditPayload($audit) : null,
            'last_failed' => $failed ? ['error' => $failed->error, 'max_pages' => $failed->max_pages, 'finished_at' => $failed->finished_at?->toIso8601String()] : null,
            'previous' => $previous ? ['score' => $previous->score, 'issues' => $previous->summary['issues'] ?? null, 'finished_at' => $previous->finished_at?->toIso8601String()] : null,
            'groups' => $audit && $audit->status === SeoAudit::STATUS_DONE ? $this->groups($audit, $site, $fixes, $agent) : [],
            'categories' => IssueCatalog::CATEGORIES,
            'domain' => $site->domain,
            // اندازه‌های اسکن؛ کامل (بیشتر از free_max_pages) فقط با اشتراک پولی
            'scan' => [
                'sizes' => array_map(fn (int $pages) => ['pages' => $pages, 'allowed' => $pages <= (int) config('seobot.audit.free_max_pages', 50) || $subscriptions->hasActivePaidPlan($user)], config('seobot.audit.scan_sizes', [20, 50, 500])),
                'max_pages' => (int) config('seobot.audit.max_pages', 2000),
                'min_pages' => (int) config('seobot.audit.min_pages', 10),
                // بیشترین عددی که همین کاربر می‌تواند وارد کند
                'user_max_pages' => $subscriptions->hasActivePaidPlan($user) ? (int) config('seobot.audit.max_pages', 2000) : (int) config('seobot.audit.free_max_pages', 50),
            ],
            'can_fix' => $subscriptions->hasAvailableCredit($user),
            'advice_credit' => round($agent->creditPerFix('advice', $site), 1),
            // a Shopify store is fixed through the Admin API and needs no WordPress plugin
            'platform' => ($shopify = (bool) $site->shopifyConnection?->isConnected()) ? 'shopify' : 'wordpress',
            'connected' => $shopify || ($site->connection?->isConnected() ?? false),
            'plugin' => [
                'version' => $site->connection?->plugin_version,
                'min_version' => SiteSeoService::MIN_PLUGIN_VERSION,
                'outdated' => ! $shopify && app(SiteSeoService::class)->outdated($site),
                // نسخه‌ای که همه‌ی رفع‌ها را دارد و بعد از هر تغییر کش صفحه را پاک می‌کند تا رفع روی سایت دیده شود
                'latest_version' => SiteSeoService::LATEST_VERSION,
                'needs_update' => ! $shopify && app(SiteSeoService::class)->outdated($site, SiteSeoService::LATEST_VERSION),
            ],
            // ایجنت «رفع همه»: آخرین اجرای این سایت (ممکن است روی اسکن قبل از اسکن تأیید باشد)
            'autofix' => SeoAutoFixService::present(SeoAudit::where('site_id', $site->id)->whereNotNull('autofix')->latest('id')->first()),
            'plan' => $audit && $audit->status === SeoAudit::STATUS_DONE ? array_diff_key($agent->plan($audit), ['issue_ids' => 1]) : null,
        ]]);
    }

    public function start(Request $request, Site $site, SeoAuditService $audits, SubscriptionService $subscriptions): JsonResponse
    {
        $this->authorizeSite($request, $site);
        // اندازه‌ی آماده یا عدد دلخواه کاربر، بین min_pages و سقف
        $validated = $request->validate(['pages' => ['nullable', 'integer', 'min:'.(int) config('seobot.audit.min_pages', 10), 'max:'.(int) config('seobot.audit.max_pages', 2000)]]);
        // پیش‌فرض اسکن سریع؛ کاربر رایگان تا free_max_pages، اسکن کامل با اشتراک
        $pages = (int) ($validated['pages'] ?? min(config('seobot.audit.scan_sizes', [20])));

        if ($pages > (int) config('seobot.audit.free_max_pages', 50) && ! $subscriptions->hasActivePaidPlan($request->user())) {
            return response()->json(['code' => 'needs_plan', 'message' => 'Scanning more than '.config('seobot.audit.free_max_pages', 50).' pages needs an active plan; up to '.config('seobot.audit.free_max_pages', 50).' main pages are free.'], 402);
        }

        try {
            $audit = $audits->start($site, $pages);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['data' => $this->auditPayload($audit)], 202);
    }

    /** «توقف و دیدن نتیجه تا اینجا» برای اسکنی که در حال اجراست. */
    public function stop(Request $request, Site $site, SeoAuditService $audits): JsonResponse
    {
        $this->authorizeSite($request, $site);
        $audit = $audits->latest($site);
        abort_unless($audit && $audit->isRunning(), 409, 'No scan is running.');

        return response()->json(['data' => $this->auditPayload($audits->stop($audit))]);
    }

    public function issues(Request $request, Site $site, SeoAuditService $audits, SeoAuditFixService $fixes): JsonResponse
    {
        $this->authorizeSite($request, $site);
        $code = (string) $request->query('code');
        abort_unless(isset(IssueCatalog::ISSUES[$code]), 422, 'Invalid issue code.');
        $audit = $audits->latest($site);
        abort_unless($audit, 404, 'No scan has been run yet.');

        $issues = $audit->issues()->with('page:id,url,final_url,status_code,depth,inlinks,title')->where('code', $code)->orderBy('id')->paginate(50);

        return response()->json([
            'data' => $issues->getCollection()->map(fn (SeoAuditIssue $issue) => $this->issuePayload($issue, $site, $fixes))->values(),
            'meta' => ['current_page' => $issues->currentPage(), 'last_page' => $issues->lastPage(), 'total' => $issues->total()],
        ]);
    }

    /** شروع رفع: یک ایراد، چند ایراد یا همه‌ی ایرادهای قابل رفعِ یک نوع (رفع گروهی). */
    public function fix(Request $request, Site $site, SeoAuditService $audits, SeoAuditFixService $fixes): JsonResponse
    {
        $this->authorizeSite($request, $site);
        $validated = $request->validate([
            'code' => ['nullable', 'string', 'max:60'],
            'issue_ids' => ['nullable', 'array', 'max:500'],
            'issue_ids.*' => ['integer'],
            // کاربر متن تازه خواسته؛ بدون آن جواب قبلی هوش مصنوعی (بدون کریدیت) استفاده می‌شود
            'fresh' => ['nullable', 'boolean'],
        ]);
        $audit = $audits->latest($site);
        abort_unless($audit && $audit->status === SeoAudit::STATUS_DONE, 409, 'The site scan has to finish first.');

        $query = $audit->issues()->with('page');
        if (! empty($validated['issue_ids'])) {
            $query->whereIn('id', $validated['issue_ids']);
        } elseif (isset(IssueCatalog::ISSUES[$validated['code'] ?? '']) && IssueCatalog::fixType($validated['code']) !== null) {
            $query->where('code', $validated['code']);
        } else {
            return response()->json(['message' => 'No issue was selected to fix.'], 422);
        }

        try {
            $result = $fixes->queue($site, $query->get(), (bool) ($validated['fresh'] ?? false));
        } catch (InsufficientCreditException $e) {
            return response()->json(['code' => 'no_credit', 'message' => $e->getMessage()], 402);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        if ($result['queued'] === 0) {
            return response()->json(['message' => 'None of these issues can be fixed from here, or they are already being fixed.'] + $result, 422);
        }

        return response()->json(['data' => $result], 202);
    }

    /** اعمال پیشنهاد آماده روی سایت؛ برای عنوان و توضیحات، متن ویرایش‌شده‌ی کاربر هم پذیرفته می‌شود. */
    public function apply(Request $request, Site $site, SeoAuditService $audits, SubscriptionService $subscriptions): JsonResponse
    {
        $this->authorizeSite($request, $site);
        $validated = $request->validate([
            'issue_ids' => ['required', 'array', 'min:1', 'max:500'],
            'issue_ids.*' => ['integer'],
            'value' => ['nullable', 'string', 'max:300'],
        ]);

        if (! $subscriptions->hasAvailableCredit($request->user())) {
            return response()->json(['code' => 'no_credit', 'message' => 'An active plan is needed to apply changes to the site.'], 402);
        }

        $audit = $audits->latest($site);
        abort_unless($audit, 404);
        $issues = $audit->issues()->whereIn('id', $validated['issue_ids'])->where('fix_status', SeoAuditIssue::FIX_READY)->get();

        foreach ($issues as $issue) {
            $fix = (array) $issue->fix;

            // ویرایش دستی کاربر فقط برای اعمال تکی عنوان/توضیحات
            if (isset($validated['value']) && $issues->count() === 1 && in_array($fix['type'] ?? '', ['meta_title', 'meta_description'], true)) {
                $value = trim(preg_replace('/\s+/u', ' ', strip_tags($validated['value'])));
                abort_if($value === '', 422, 'The text is empty.');
                $fix['proposal']['value'] = $value;
                // متن ویرایش‌شده‌ی کاربر جای جواب هوش مصنوعی در حافظه می‌نشیند
                SeoAiAnswer::remember($site->id, SeoAuditFixService::metaKey($issue, $fix['type']), ['value' => $value]);
            }

            $issue->update(['fix_status' => SeoAuditIssue::FIX_APPLYING, 'fix_error' => null, 'fix' => $fix]);
            SeoAuditFixJob::dispatch($issue->id, 'apply');
        }

        return response()->json(['data' => ['queued' => $issues->count()]], 202);
    }

    public function discard(Request $request, Site $site, SeoAuditIssue $issue): JsonResponse
    {
        $this->authorizeIssue($request, $site, $issue);
        abort_unless(in_array($issue->fix_status, [SeoAuditIssue::FIX_READY, SeoAuditIssue::FIX_FAILED, SeoAuditIssue::FIX_REVERTED], true), 409, 'This suggestion cannot be dismissed.');
        $issue->update(['fix_status' => null, 'fix' => null, 'fix_error' => null]);

        return response()->json(['data' => ['ok' => true]]);
    }

    /** راهنمای هوش مصنوعی مخصوص همین ایراد و همین صفحه (برای همه‌ی ایرادها). */
    public function advice(Request $request, Site $site, SeoAuditIssue $issue, SeoAuditFixService $fixes): JsonResponse
    {
        $this->authorizeIssue($request, $site, $issue);
        abort_if(($issue->advice['status'] ?? null) === 'generating', 409, 'The guide is being prepared.');

        try {
            $fixes->startAdvice($issue, $site);
        } catch (InsufficientCreditException $e) {
            return response()->json(['code' => 'no_credit', 'message' => $e->getMessage()], 402);
        }

        return response()->json(['data' => ['ok' => true]], 202);
    }

    /** «رفع همه با یک کلیک»: ایجنت همه‌ی ایرادهای قابل‌رفع را به ترتیب اهمیت درست می‌کند و بعد دوباره اسکن می‌کند. */
    public function autofix(Request $request, Site $site, SeoAuditService $audits, SeoAutoFixService $agent): JsonResponse
    {
        $this->authorizeSite($request, $site);
        $audit = $audits->latest($site);
        abort_unless($audit, 404, 'No scan has been run yet.');

        try {
            // فقط ایرادهایی که کاربر تیک زده (codes)؛ بدون آن همه‌ی موارد قابل رفع
            $codes = array_values(array_filter((array) $request->input('codes', []), fn ($c) => is_string($c) && isset(IssueCatalog::ISSUES[$c])));
            $audit = $agent->start($audit, $codes ?: null);
        } catch (InsufficientCreditException $e) {
            return response()->json(['code' => 'no_credit', 'message' => $e->getMessage()], 402);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['data' => SeoAutoFixService::present($audit)], 202);
    }

    public function autofixStop(Request $request, Site $site, SeoAutoFixService $agent): JsonResponse
    {
        $this->authorizeSite($request, $site);
        $audit = SeoAudit::where('site_id', $site->id)->findOrFail((int) $request->input('audit_id'));
        $agent->stop($audit);

        return response()->json(['data' => SeoAutoFixService::present($audit->refresh())], 202);
    }

    /** نسخه‌ی افزونه را همین حالا از خود سایت می‌پرسد (بعد از به‌روزرسانی از داخل وردپرس). */
    public function pluginRefresh(Request $request, Site $site, WordPressConnectionService $connections, SiteSeoService $siteSeo): JsonResponse
    {
        $this->authorizeSite($request, $site);
        $connection = $site->connection;

        if ($connection?->isConnected() && $connection->wp_url) {
            $connections->testConnection($connection);
            $site->setRelation('connection', $connection->fresh());
        }

        return response()->json(['data' => [
            'version' => $site->connection?->plugin_version,
            'outdated' => $siteSeo->outdated($site),
            'needs_update' => $siteSeo->outdated($site, SiteSeoService::LATEST_VERSION),
        ]]);
    }

    public function autofixRevert(Request $request, Site $site): JsonResponse
    {
        $this->authorizeSite($request, $site);
        $audit = SeoAudit::where('site_id', $site->id)->findOrFail((int) $request->input('audit_id'));
        abort_unless(SeoAutoFixService::present($audit)['can_revert'] ?? false, 409, 'There is nothing to revert, or the agent is still working.');

        $state = (array) $audit->autofix;
        $state['status'] = 'reverting';
        $audit->update(['autofix' => $state]);
        SeoAutoFixJob::dispatch($audit->id, 'revert');

        return response()->json(['data' => ['ok' => true]], 202);
    }

    public function revert(Request $request, Site $site, SeoAuditIssue $issue): JsonResponse
    {
        $this->authorizeIssue($request, $site, $issue);
        abort_unless($issue->fix_status === SeoAuditIssue::FIX_APPLIED, 409, 'This change has not been applied.');
        $issue->update(['fix_status' => SeoAuditIssue::FIX_APPLYING, 'fix_error' => null]);
        SeoAuditFixJob::dispatch($issue->id, 'revert');

        return response()->json(['data' => ['ok' => true]], 202);
    }

    // ===============================================================

    protected function auditPayload(SeoAudit $audit): array
    {
        $queued = $audit->isRunning() ? $audit->pages()->count() : null;
        $checks = (array) $audit->site_checks;

        // حین اسکن: آخرین صفحه‌های خوانده‌شده برای نمایش زنده
        $recent = $audit->isRunning()
            ? $audit->pages()->whereNotNull('fetched_at')->orderByDesc('fetched_at')->orderByDesc('id')->limit(8)
                ->get(['id', 'url', 'status_code', 'load_ms', 'title', 'data', 'redirects'])
                ->map(fn ($p) => [
                    'id' => $p->id,
                    'url' => $p->url,
                    'status' => $p->status_code,
                    'ms' => $p->load_ms,
                    'title' => $p->title,
                    'redirected' => ! empty($p->redirects),
                    'blocked' => (bool) ($p->data['robots_blocked'] ?? false),
                    'issues' => $p->data['live'] ?? null,
                ])->values()
            : [];

        return [
            'site_checks' => $checks === [] ? null : array_diff_key($checks, ['robots' => 1]) + ['robots_found' => ($checks['robots'] ?? null) !== null],
            'recent' => $recent,
            'id' => $audit->id,
            'status' => $audit->status,
            'score' => $audit->score,
            'start_url' => $audit->start_url,
            'pages_crawled' => $audit->pages_crawled,
            'pages_found' => $queued,
            'max_pages' => $audit->max_pages,
            'summary' => $audit->summary,
            'error' => $audit->error,
            'started_at' => $audit->started_at?->toIso8601String(),
            'finished_at' => $audit->finished_at?->toIso8601String(),
        ];
    }

    protected function groups(SeoAudit $audit, Site $site, SeoAuditFixService $fixes, SeoAutoFixService $agent): array
    {
        $counts = $audit->issues()->selectRaw('code, count(*) as total')->groupBy('code')->pluck('total', 'code');
        $severityOrder = ['error' => 0, 'warning' => 1, 'notice' => 2];
        $groups = [];
        // قبلاً اعمال شده یا از اینجا رفع‌شدنی نیست: دوباره «رفع خودکار» پیشنهاد نمی‌شود
        $done = $fixes->doneBefore($audit);

        foreach ($counts as $code => $total) {
            if (! isset(IssueCatalog::ISSUES[$code])) {
                continue;
            }

            $meta = IssueCatalog::get($code);
            $fixable = 0;
            $viaProduct = 0;
            $couldFix = 0;
            $statuses = [];
            $images = 0;
            $isImage = str_starts_with($code, 'img_');

            // یک اسکن بزرگ هزاران ایراد از یک کد دارد؛ همه را یک‌جا گرفتن حافظه‌ی PHP را
            // تمام می‌کرد (سایتی با ۲۰۰۰ صفحه و ۱۷۸۳ تصویر بدون alt). پس تکه‌تکه می‌خوانیم.
            if ($meta['fix'] !== null || $isImage) {
                $audit->issues()->with('page:id,url,final_url')->where('code', $code)
                    ->select(['id', 'seo_audit_id', 'seo_audit_page_id', 'code', 'fix_status', 'details'])
                    ->chunkById(300, function ($issues) use (&$fixable, &$viaProduct, &$couldFix, &$statuses, &$images, $meta, $isImage, $done, $fixes, $site) {
                        foreach ($issues as $issue) {
                            if ($isImage) {
                                // ایرادهای تصویر: تعداد خود تصویرها، تا کاربر ببیند «۲۰ تصویر alt ندارد»
                                $images += $issue->details['count'] ?? count((array) ($issue->details['images'] ?? []));
                            }

                            if ($meta['fix'] === null) {
                                continue;
                            }

                            if (! $issue->fix_status && isset($done[SeoAuditFixService::repeatKey($issue)])) {
                                continue;
                            }
                            $availability = $fixes->availability($issue, $site);
                            $fixable += in_array($availability['via'], ['wp_post', 'site', 'site_meta', 'site_media', 'shopify'], true) ? 1 : 0;
                            $viaProduct += $availability['via'] === 'product_seo' ? 1 : 0;
                            $couldFix += $fixes->couldFix($issue, $site) ? 1 : 0;
                            if ($issue->fix_status) {
                                $statuses[$issue->fix_status] = ($statuses[$issue->fix_status] ?? 0) + 1;
                            }
                        }
                    });
            }

            $groups[] = $meta + [
                'count' => (int) $total,
                'site_level' => str_starts_with($code, 'site_') || in_array($code, ['schema_org_missing', 'no_seo_plugin', 'plain_permalinks'], true),
                'ai' => isset(SeoAutoFixService::AI_TOKENS[(string) $meta['fix']]),
                'fixable' => $fixable,
                'via_product_seo' => $viaProduct,
                // بعد از اتصال افزونه‌ی به‌روز، Sevof این تعداد را خودش رفع می‌کند
                'could_fix' => $couldFix,
                'images' => $isImage ? (int) $images : null,
                'fix_statuses' => $statuses,
                'credit_per_fix' => round($agent->creditPerFix((string) $meta['fix'], $site), 1),
            ];
        }

        usort($groups, fn ($a, $b) => [$severityOrder[$a['severity']], -$a['count']] <=> [$severityOrder[$b['severity']], -$b['count']]);

        return $groups;
    }

    protected function issuePayload(SeoAuditIssue $issue, Site $site, SeoAuditFixService $fixes): array
    {
        $availability = $fixes->availability($issue, $site);

        return [
            'id' => $issue->id,
            'url' => $issue->page?->url,
            'final_url' => $issue->page?->final_url,
            'page_title' => $issue->page?->title,
            'status_code' => $issue->page?->status_code,
            'details' => $issue->details,
            'fix_via' => $availability['via'],
            'not_fixable_reason' => $availability['reason'],
            'fix' => SeoAuditFixService::present($issue),
            'advice' => $issue->advice,
        ];
    }

    protected function authorizeSite(Request $request, Site $site): void
    {
        abort_if($site->user_id !== $request->user()->id, 403, 'Access denied.');
    }

    protected function authorizeIssue(Request $request, Site $site, SeoAuditIssue $issue): void
    {
        $this->authorizeSite($request, $site);
        abort_unless($issue->audit()->where('site_id', $site->id)->exists(), 404);
    }
}
