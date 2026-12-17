<?php

namespace App\Services\Admin;

use App\Models\ArticleIndexCheck;
use App\Support\PageUrl;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Morilog\Jalali\Jalalian;

/**
 * گزارش «سلامت مشتری و اثر واقعی سرویس» برای ادمین:
 * پول و بازگشت مشتری (از payments)، تمدید اشتراک‌ها، استفاده از فیچرها و اثرشان روی تمدید،
 * و نتیجه‌ی واقعی محتوای Sevof در گوگل (ایندکس، نمایش، کلیک، جایگاه) برای سایت‌های متصل به سرچ کنسول.
 * همه‌چیز از داده‌ی موجود خوانده می‌شود؛ هیچ چیزی نوشته نمی‌شود. حساب‌های ادمین کنار گذاشته می‌شوند.
 */
class CustomerHealthReport
{
    /** صفحه‌ای که کمتر از این روز قبل از پایان بازه‌ی سرچ کنسول منتشر شده، هنوز «پخته» حساب نمی‌شود. */
    private const MATURE_DAYS = 14;

    /** تمدید به‌موقع: اشتراک بعدی تا این چند روز بعد از پایان قبلی خریده شده باشد. */
    private const RENEW_GRACE_DAYS = 14;

    private array $adminIds;

    private array $paidPlanIds;

    private Collection $launchedAt;

    public function build(): array
    {
        $this->adminIds = DB::table('users')->where('is_admin', true)->pluck('id')->all();
        $this->paidPlanIds = DB::table('plans')->where('is_free', false)->pluck('id')->all();

        $subs = $this->paidSubscriptions();
        $features = $this->featuresByUser();
        $gsc = $this->gscWindows();

        return [
            'generated_at' => now(),
            'money' => $this->money(),
            'renewal' => $this->renewal($subs, $features),
            'content' => $this->content($gsc),
            'refreshes' => $this->refreshes($gsc),
            'products' => $this->products($gsc),
            'audits' => $this->audits(),
            'exit_reasons' => $this->exitReasons(),
        ];
    }

    // ───────────────────────── پول و بازگشت مشتری ─────────────────────────

    private function money(): array
    {
        $payments = DB::table('payments')->where('status', 'success')
            ->whereNotIn('user_id', $this->adminIds)
            ->orderBy('created_at')
            ->get(['user_id', 'plan_id', 'period_months', 'amount', 'discount_id', 'created_at']);

        $byUser = $payments->groupBy('user_id');
        $firstAt = $byUser->map(fn ($g) => Carbon::parse($g->first()->created_at));
        $repeat = $byUser->filter(fn ($g) => $g->count() > 1);
        $plusPlan = DB::table('plans')->where('slug', 'pro')->value('id'); // Sevof's single paid plan

        // ماه‌های شمسی اخیر: درآمد، مشتری جدید، خرید دوباره
        $months = collect(range(5, 0))->map(fn ($i) => $i ? Jalalian::now()->subMonths($i) : Jalalian::now())
            // ماه‌های قبل از اولین فروش نمایش داده نمی‌شوند
            ->filter(fn (Jalalian $m) => $payments->isEmpty() || $m->format('Y/m') >= Jalalian::fromCarbon(Carbon::parse($payments->first()->created_at))->format('Y/m'));
        $monthly = $months->map(function (Jalalian $m) use ($payments, $byUser) {
            $key = $m->format('Y/m');
            $inMonth = $payments->filter(fn ($p) => Jalalian::fromCarbon(Carbon::parse($p->created_at))->format('Y/m') === $key);
            $new = $inMonth->filter(fn ($p) => $byUser[$p->user_id]->first() === $p)->count();

            return [
                'label' => $m->format('%B'),
                'revenue' => (int) $inMonth->sum('amount'),
                'payments' => $inMonth->count(),
                'new' => $new,
                'returning' => $inMonth->count() - $new,
            ];
        })->values();

        // کوهورت: مشتری‌هایی که اولین خریدشان در هر ماه بوده، چند درصدشان دوباره خریده‌اند
        $cohorts = $months->map(function (Jalalian $m) use ($byUser) {
            $key = $m->format('Y/m');
            $group = $byUser->filter(fn ($g) => Jalalian::fromCarbon(Carbon::parse($g->first()->created_at))->format('Y/m') === $key);

            return [
                'label' => $m->format('%B'),
                'customers' => $group->count(),
                'returned' => $group->filter(fn ($g) => $g->count() > 1)->count(),
            ];
        })->values();

        $gaps = $repeat->map(fn ($g) => Carbon::parse($g[0]->created_at)->diffInDays(Carbon::parse($g[1]->created_at)))->sort()->values();
        $signupToPay = DB::table('users')->whereIn('id', $byUser->keys())->pluck('created_at', 'id')
            ->map(fn ($c, $id) => Carbon::parse($c)->diffInDays($firstAt[$id]))->sort()->values();

        $totalUsers = DB::table('users')->where('is_admin', false)->count();
        $last30 = $payments->filter(fn ($p) => Carbon::parse($p->created_at)->gte(now()->subDays(30)));

        return [
            'revenue' => (int) $payments->sum('amount'),
            'payments' => $payments->count(),
            'customers' => $byUser->count(),
            'repeat_customers' => $repeat->count(),
            'returning_revenue' => (int) $payments->filter(fn ($p) => $byUser[$p->user_id]->first() !== $p)->sum('amount'),
            'avg_ltv' => $byUser->count() ? (int) round($payments->sum('amount') / $byUser->count()) : 0,
            'last30_revenue' => (int) $last30->sum('amount'),
            'last30_payments' => $last30->count(),
            'users' => $totalUsers,
            'conversion' => $this->pct($byUser->count(), $totalUsers),
            'median_days_to_first_pay' => $this->median($signupToPay),
            'median_days_between' => $this->median($gaps),
            'upgrades' => $byUser->filter(fn ($g) => $g->first()->plan_id != $plusPlan && $g->contains('plan_id', $plusPlan))->count(),
            'with_discount' => $this->pct($payments->whereNotNull('discount_id')->count(), $payments->count()),
            'periods' => $payments->groupBy('period_months')->map(fn ($g, $m) => ['months' => (int) $m, 'count' => $g->count(), 'revenue' => (int) $g->sum('amount')])->sortKeys()->values(),
            'monthly' => $monthly,
            'cohorts' => $cohorts,
        ];
    }

    // ───────────────────────── تمدید و اثر فیچرها روی تمدید ─────────────────────────

    private function paidSubscriptions(): Collection
    {
        // ردیف‌های قدیمی credit_limit ندارند؛ سقفشان کریدیت ماهانه‌ی پلن × مدت است (مثل Subscription::creditLimit)
        return DB::table('subscriptions')
            ->join('plans', 'plans.id', '=', 'subscriptions.plan_id')
            ->whereIn('subscriptions.plan_id', $this->paidPlanIds)
            ->whereNotIn('subscriptions.user_id', $this->adminIds)
            ->orderBy('subscriptions.created_at')
            ->selectRaw('subscriptions.id, user_id, plan_id, period_months, coalesce(credit_limit, plans.credit * greatest(period_months, 1)) as credit_limit, credit_used, status, starts_at, ends_at, subscriptions.created_at')
            ->get();
    }

    /** برای هر کاربر و فیچر: تعداد استفاده و اولین بار (تا مقایسه فقط استفاده‌ی «قبل از پایان اشتراک» را بشمارد). */
    private function featuresByUser(): Collection
    {
        $count = fn ($table, $where = null, $siteCol = 'site_id') => DB::table($table)
            ->join('sites', 'sites.id', '=', "$table.$siteCol")
            ->when($where, $where)
            ->groupBy('sites.user_id')
            ->selectRaw("sites.user_id, count(*) as n, min($table.created_at) as first")
            ->get()
            ->keyBy('user_id');

        $sets = [
            'wp' => $count('site_connections', fn ($q) => $q->where('site_connections.status', 'connected')),
            'gsc' => $count('site_search_console_properties'),
            'articles' => $count('articles', fn ($q) => $q->where('articles.publish_status', 'published'), 'website_id'),
            'product_seo' => $count('page_product_seo_optimizations', fn ($q) => $q->where('page_product_seo_optimizations.status', 'published')),
            'product_articles' => $count('product_articles', fn ($q) => $q->where('product_articles.publish_status', 'published')),
            'refreshes' => $count('article_refreshes', fn ($q) => $q->where('article_refreshes.status', 'applied')->where('article_refreshes.reason', '!=', 'inbound_link')),
            'audits' => $count('seo_audits', fn ($q) => $q->where('seo_audits.status', 'done')),
        ];

        // تاریخ راه‌اندازی هر فیچر = اولین ردیفش؛ اشتراک‌هایی که قبل از آن تمام شده‌اند در مقایسه‌ی آن فیچر حساب نمی‌شوند
        $this->launchedAt = collect([
            'wp' => 'site_connections', 'gsc' => 'site_search_console_properties', 'articles' => 'articles', 'product_seo' => 'page_product_seo_optimizations',
            'product_articles' => 'product_articles', 'refreshes' => 'article_refreshes', 'audits' => 'seo_audits',
        ])->map(fn ($t) => Carbon::parse(DB::table($t)->min('created_at')));

        $users = collect($sets)->flatMap(fn ($s) => $s->keys())->unique();

        return $users->mapWithKeys(fn ($u) => [$u => collect($sets)->map(fn ($s) => isset($s[$u]) ? ['n' => (int) $s[$u]->n, 'first' => $s[$u]->first] : null)->all()]);
    }

    private function renewal(Collection $subs, Collection $features): array
    {
        $byUser = $subs->groupBy('user_id');
        $now = now();

        $ended = $subs->filter(fn ($s) => $s->ends_at && Carbon::parse($s->ends_at)->lt($now))
            ->map(function ($s) use ($byUser) {
                $later = $byUser[$s->user_id]->filter(fn ($o) => $o->id !== $s->id && $o->created_at > $s->created_at);
                $deadline = Carbon::parse($s->ends_at)->addDays(self::RENEW_GRACE_DAYS);
                $s->on_time = $later->contains(fn ($o) => Carbon::parse($o->created_at)->lte($deadline));
                $s->returned = $later->isNotEmpty();
                $s->usage = $s->credit_limit > 0 ? (float) $s->credit_used / (float) $s->credit_limit : 0.0;

                return $s;
            })->values();

        $rate = fn (Collection $c) => ['n' => $c->count(), 'rate' => $this->pct($c->where('on_time', true)->count(), $c->count())];

        $usageBuckets = collect([
            'زیر ۱۰٪' => [0, 0.1], '۱۰ تا ۴۰٪' => [0.1, 0.4], '۴۰ تا ۸۰٪' => [0.4, 0.8], 'بیش از ۸۰٪' => [0.8, INF],
        ])->map(fn ($r, $label) => ['label' => $label] + $rate($ended->filter(fn ($s) => $s->usage >= $r[0] && $s->usage < $r[1])))->values();

        $labels = [
            'wp' => 'اتصال وردپرس', 'gsc' => 'اتصال سرچ کنسول', 'articles' => 'انتشار مقاله',
            'product_seo' => 'سئوی محصول', 'product_articles' => 'مقاله‌ی محصول', 'refreshes' => 'آپدیت مقاله‌های قدیمی', 'audits' => 'سئو دکتر',
        ];
        $payers = $byUser->keys();
        $featureRows = collect($labels)->map(function ($label, $key) use ($payers, $features, $ended, $rate) {
            $ended = $ended->filter(fn ($s) => Carbon::parse($s->ends_at)->gte($this->launchedAt[$key]->copy()->addDays(7)));
            // فقط استفاده‌ای که قبل از پایان همان اشتراک بوده؛ وگرنه «تمدید کرد چون بیشتر ماند» با «ماند چون استفاده کرد» قاطی می‌شود
            $usedBefore = fn ($s) => ($f = $features[$s->user_id][$key] ?? null) && $f['first'] <= $s->ends_at;

            return [
                'label' => $label,
                'since' => Jalalian::fromCarbon($this->launchedAt[$key])->format('%d %B'),
                'adoption' => $this->pct($payers->filter(fn ($u) => isset($features[$u][$key]))->count(), $payers->count()),
                'with' => $rate($ended->filter($usedBefore)),
                'without' => $rate($ended->reject($usedBefore)),
            ];
        })->values();

        $active = $subs->filter(fn ($s) => $s->status === 'active' && $s->ends_at && Carbon::parse($s->ends_at)->gte($now));
        $usersInfo = DB::table('users')->whereIn('id', $subs->pluck('user_id')->unique())->get(['id', 'name', 'phone', 'email'])->keyBy('id');
        $person = fn ($s) => [
            'user_id' => $s->user_id,
            'name' => $usersInfo[$s->user_id]->name ?? '—',
            'phone' => $usersInfo[$s->user_id]->phone ?? $usersInfo[$s->user_id]->email ?? '',
            'usage' => $s->credit_limit > 0 ? (int) round(100 * $s->credit_used / $s->credit_limit) : 0,
            'ends_at' => Carbon::parse($s->ends_at),
            'months' => (int) $s->period_months,
            'articles' => $features[$s->user_id]['articles']['n'] ?? 0,
            'gsc' => isset($features[$s->user_id]['gsc']),
        ];

        // در خطر: اشتراک فعال که تا ۱۴ روز دیگر تمام می‌شود، اشتراک بعدی ندارد و کم استفاده شده
        $hasQueued = $subs->where('status', 'queued')->pluck('user_id')->flip();
        $atRisk = $active->filter(fn ($s) => Carbon::parse($s->ends_at)->lte($now->copy()->addDays(14)) && ! isset($hasQueued[$s->user_id]))
            ->map($person)->sortBy('usage')->values();
        // از دست رفته: در ۴۵ روز گذشته تمام شده و هنوز برنگشته
        $lost = $ended->filter(fn ($s) => ! $s->returned && Carbon::parse($s->ends_at)->gte($now->copy()->subDays(45))
            && ! $active->contains('user_id', $s->user_id))
            ->unique('user_id')->map($person)->sortByDesc('ends_at')->values();

        $activeUsage = $active->map(fn ($s) => $s->credit_limit > 0 ? $s->credit_used / $s->credit_limit : 0);

        return [
            'ended' => $ended->count(),
            'on_time_rate' => $this->pct($ended->where('on_time', true)->count(), $ended->count()),
            'returned_rate' => $this->pct($ended->where('returned', true)->count(), $ended->count()),
            'by_period' => $ended->groupBy('period_months')->map(fn ($g, $m) => ['months' => (int) $m] + $rate($g))->sortKeys()->values(),
            'by_usage' => $usageBuckets,
            'features' => $featureRows,
            'active' => $active->count(),
            'active_low_usage' => $this->pct($activeUsage->filter(fn ($u) => $u < 0.1)->count(), $active->count()),
            'at_risk' => $atRisk,
            'lost' => $lost,
        ];
    }

    // ───────────────────────── محتوای Sevof در گوگل ─────────────────────────

    /**
     * آخرین بازه‌ی ۲۸ روزه‌ی هر سایت متصل به سرچ کنسول و جمع کل کلیک سایت.
     *
     * @return Collection<int, array{end: Carbon, start: Carbon, totals: array|null}>
     */
    private function gscWindows(): Collection
    {
        $totals = DB::table('site_search_console_properties')->pluck('totals', 'site_id')->map(fn ($t) => json_decode((string) $t, true));

        return DB::table('search_console_page_metrics')
            ->selectRaw('site_id, max(end_date) as end_date')
            ->groupBy('site_id')
            ->get()
            ->mapWithKeys(fn ($r) => [$r->site_id => [
                'end' => Carbon::parse($r->end_date),
                'totals' => $totals[$r->site_id] ?? null,
            ]]);
    }

    /** نتیجه‌ی آدرس‌ها در آخرین بازه‌ی هر سایت؛ کلید = site_id|page_hash */
    private function metricsFor(Collection $items, Collection $gsc): Collection
    {
        $rows = collect();
        $items->filter(fn ($i) => isset($gsc[$i['site_id']]))->groupBy('site_id')->each(function ($group, $siteId) use ($gsc, &$rows) {
            $group->pluck('hash')->filter()->unique()->chunk(800)->each(function ($hashes) use ($siteId, $gsc, &$rows) {
                DB::table('search_console_page_metrics')
                    ->where('site_id', $siteId)
                    ->where('end_date', $gsc[$siteId]['end']->toDateString())
                    ->whereIn('page_hash', $hashes->values())
                    ->get(['page_hash', 'clicks', 'previous_clicks', 'impressions', 'previous_impressions', 'position', 'previous_position'])
                    ->groupBy('page_hash')
                    ->each(function ($r, $hash) use ($siteId, &$rows) {
                        $imp = (int) $r->sum('impressions');
                        $prevImp = (int) $r->sum('previous_impressions');
                        $rows["$siteId|$hash"] = [
                            'clicks' => (int) $r->sum('clicks'),
                            'previous_clicks' => (int) $r->sum('previous_clicks'),
                            'impressions' => $imp,
                            'previous_impressions' => $prevImp,
                            'position' => $imp > 0 ? $r->sum(fn ($x) => $x->position * $x->impressions) / $imp : null,
                            'previous_position' => $prevImp > 0 ? $r->sum(fn ($x) => $x->previous_position * $x->previous_impressions) / $prevImp : null,
                        ];
                    });
            });
        });

        return $rows;
    }

    private function content(Collection $gsc): array
    {
        $cols = ['id', 'title', 'wp_permalink', 'shopify_url', 'published_at'];
        $pick = fn ($r, $siteId, $type) => [
            'type' => $type, 'id' => $r->id, 'site_id' => $siteId, 'title' => $r->title,
            'url' => $r->wp_permalink ?: $r->shopify_url,
            'hash' => PageUrl::hash($r->wp_permalink ?: $r->shopify_url),
            'published_at' => $r->published_at ? Carbon::parse($r->published_at) : null,
        ];
        $published = DB::table('articles')->where('publish_status', 'published')->get(array_merge($cols, ['website_id']))
            ->map(fn ($r) => $pick($r, $r->website_id, 'article'))
            ->concat(DB::table('product_articles')->where('publish_status', 'published')->get(array_merge($cols, ['site_id']))
                ->map(fn ($r) => $pick($r, $r->site_id, 'product_article')))
            ->filter(fn ($i) => $i['hash'] !== null)
            ->values();

        $metrics = $this->metricsFor($published, $gsc);
        $onGsc = $published->filter(fn ($i) => isset($gsc[$i['site_id']]));
        $mature = $onGsc->filter(fn ($i) => $i['published_at'] && $i['published_at']->lte($gsc[$i['site_id']]['end']->copy()->subDays(self::MATURE_DAYS)))
            ->map(fn ($i) => $i + ['m' => $metrics["{$i['site_id']}|{$i['hash']}"] ?? null])
            ->values();

        $withM = $mature->filter(fn ($i) => $i['m'] !== null);
        $imp = $withM->sum(fn ($i) => $i['m']['impressions']);
        $clicks = $withM->sum(fn ($i) => $i['m']['clicks']);
        $posSum = $withM->sum(fn ($i) => ($i['m']['position'] ?? 0) * $i['m']['impressions']);

        $positionBuckets = collect(['۱ تا ۳' => [0, 3.5], '۴ تا ۱۰' => [3.5, 10.5], '۱۱ تا ۲۰' => [10.5, 20.5], '۲۱ تا ۵۰' => [20.5, 50.5], 'بعد از ۵۰' => [50.5, INF]])
            ->map(fn ($r, $label) => ['label' => $label, 'count' => $withM->filter(fn ($i) => $i['m']['position'] !== null && $i['m']['position'] >= $r[0] && $i['m']['position'] < $r[1])->count()])
            ->values();

        // ایندکس (از بررسی روزانه‌ی URL Inspection)
        $checks = ArticleIndexCheck::query()->get(['site_id', 'is_indexed', 'error', 'coverage_state', 'indexing_state', 'robots_txt_state', 'page_fetch_state', 'published_at', 'first_indexed_at', 'checked_at']);
        $checked = $checks->whereNotNull('is_indexed');
        $old = $checked->filter(fn ($c) => $c->published_at && $c->published_at->lt(now()->subDays(30)));
        $reasons = $checks->filter(fn ($c) => $c->is_indexed === false)->map->reason()->filter()->groupBy('title')
            ->map(fn ($g, $t) => ['title' => $t, 'fix' => $g->first()['fix'], 'count' => $g->count()])->sortByDesc('count')->take(6)->values();
        $daysToIndex = $checks->filter(fn ($c) => $c->first_indexed_at && $c->published_at)
            ->map(fn ($c) => max(0, $c->published_at->diffInDays($c->first_indexed_at)))->sort()->values();

        // هر سایت: سهم محتوای Sevof از کل کلیک سایت و روند کل سایت
        $sites = DB::table('sites')->whereIn('id', $mature->pluck('site_id')->unique())->pluck('domain', 'id');
        $siteRows = $mature->groupBy('site_id')->map(function ($g, $siteId) use ($gsc, $sites, $checks) {
            $t = $gsc[$siteId]['totals'] ?? null;
            $siteClicks = (int) ($t['current']['clicks'] ?? 0);
            $prevSiteClicks = (int) ($t['previous']['clicks'] ?? 0);
            $c = $g->sum(fn ($i) => $i['m']['clicks'] ?? 0);
            $sc = $checks->where('site_id', $siteId)->whereNotNull('is_indexed');

            return [
                'domain' => $sites[$siteId] ?? "#$siteId",
                'pages' => $g->count(),
                'indexed' => $sc->count() ? $this->pct($sc->where('is_indexed', true)->count(), $sc->count()) : null,
                'with_impressions' => $this->pct($g->filter(fn ($i) => ($i['m']['impressions'] ?? 0) > 0)->count(), $g->count()),
                'clicks' => $c,
                'impressions' => $g->sum(fn ($i) => $i['m']['impressions'] ?? 0),
                'share' => $siteClicks > 0 ? $this->pct($c, $siteClicks) : null,
                'site_trend' => $prevSiteClicks > 0 ? round(100 * ($siteClicks - $prevSiteClicks) / $prevSiteClicks) : null,
            ];
        })->sortByDesc('clicks')->values();

        $siteTrends = $gsc->map(fn ($w) => $w['totals'])->filter(fn ($t) => ($t['previous']['clicks'] ?? 0) >= 20);

        return [
            'published' => $published->count(),
            'published_on_gsc' => $onGsc->count(),
            'mature' => $mature->count(),
            'with_impressions' => $this->pct($withM->filter(fn ($i) => $i['m']['impressions'] > 0)->count(), $mature->count()),
            'with_clicks' => $this->pct($withM->filter(fn ($i) => $i['m']['clicks'] > 0)->count(), $mature->count()),
            'top10' => $this->pct($withM->filter(fn ($i) => $i['m']['position'] !== null && $i['m']['position'] < 10.5)->count(), $mature->count()),
            'clicks' => $clicks,
            'previous_clicks' => $withM->sum(fn ($i) => $i['m']['previous_clicks']),
            'impressions' => $imp,
            'previous_impressions' => $withM->sum(fn ($i) => $i['m']['previous_impressions']),
            'ctr' => $imp > 0 ? round(100 * $clicks / $imp, 2) : 0,
            'position' => $imp > 0 ? round($posSum / $imp, 1) : null,
            'positions' => $positionBuckets,
            'by_month' => $mature->groupBy(fn ($i) => Jalalian::fromCarbon($i['published_at'])->format('Y/m'))->sortKeys()
                ->map(fn ($g, $k) => [
                    'label' => Jalalian::fromCarbon($g->first()['published_at'])->format('%B'),
                    'count' => $g->count(),
                    'with_impressions' => $this->pct($g->filter(fn ($i) => ($i['m']['impressions'] ?? 0) > 0)->count(), $g->count()),
                    'with_clicks' => $this->pct($g->filter(fn ($i) => ($i['m']['clicks'] ?? 0) > 0)->count(), $g->count()),
                ])->values()->take(-6)->values(),
            'top_pages' => $withM->sortByDesc(fn ($i) => $i['m']['clicks'] * 100000 + $i['m']['impressions'])->take(12)
                ->map(fn ($i) => ['title' => $i['title'], 'url' => $i['url'], 'domain' => $sites[$i['site_id']] ?? '', 'type' => $i['type']] + $i['m'])->values(),
            'sites' => $siteRows,
            'index' => [
                'checked' => $checked->count(),
                'indexed' => $this->pct($checked->where('is_indexed', true)->count(), $checked->count()),
                'old_checked' => $old->count(),
                'old_indexed' => $this->pct($old->where('is_indexed', true)->count(), $old->count()),
                'unchecked' => $checks->whereNull('is_indexed')->count(),
                'median_days' => $this->median($daysToIndex),
                'reasons' => $reasons,
            ],
            'site_trend' => [
                'sites' => $siteTrends->count(),
                'growing' => $siteTrends->filter(fn ($t) => $t['current']['clicks'] > $t['previous']['clicks'] * 1.05)->count(),
                'declining' => $siteTrends->filter(fn ($t) => $t['current']['clicks'] < $t['previous']['clicks'] * 0.95)->count(),
                'clicks' => (int) $siteTrends->sum(fn ($t) => $t['current']['clicks']),
                'previous_clicks' => (int) $siteTrends->sum(fn ($t) => $t['previous']['clicks']),
            ],
        ];
    }

    // ───────────────────────── قبل/بعد: آپدیت مقاله‌های قدیمی و سئوی محصول ─────────────────────────

    /**
     * صفحه‌هایی که قبل از شروع بازه‌ی فعلی تغییر کرده‌اند: کل بازه‌ی فعلی «بعد از تغییر» است
     * و بازه‌ی قبلی (۲۸ روز پیش‌تر) بیشترش «قبل از تغییر».
     */
    private function beforeAfter(Collection $items, Collection $gsc, int $minDays): array
    {
        $items = $items->filter(fn ($i) => isset($gsc[$i['site_id']]) && $i['changed_at']
            && $i['changed_at']->lte($gsc[$i['site_id']]['end']->copy()->subDays($minDays)));
        $metrics = $this->metricsFor($items, $gsc);
        $m = $items->map(fn ($i) => $metrics["{$i['site_id']}|{$i['hash']}"] ?? null)->filter()
            ->filter(fn ($x) => $x['impressions'] + $x['previous_impressions'] > 0);

        return [
            'min_days' => $minDays,
            'measured' => $m->count(),
            'clicks' => $m->sum('clicks'),
            'previous_clicks' => $m->sum('previous_clicks'),
            'impressions' => $m->sum('impressions'),
            'previous_impressions' => $m->sum('previous_impressions'),
            'improved' => $m->filter(fn ($x) => $x['impressions'] > $x['previous_impressions'] * 1.1)->count(),
            'declined' => $m->filter(fn ($x) => $x['impressions'] < $x['previous_impressions'] * 0.9)->count(),
            'position_better' => $m->filter(fn ($x) => $x['position'] && $x['previous_position'] && $x['position'] < $x['previous_position'] - 0.5)->count(),
            'position_worse' => $m->filter(fn ($x) => $x['position'] && $x['previous_position'] && $x['position'] > $x['previous_position'] + 0.5)->count(),
        ];
    }

    private function refreshes(Collection $gsc): array
    {
        $applied = DB::table('article_refreshes')
            ->join('site_wordpress_articles as w', 'w.id', '=', 'article_refreshes.wordpress_article_id')
            ->where('article_refreshes.status', 'applied')
            ->where('article_refreshes.reason', '!=', 'inbound_link')
            ->get(['article_refreshes.site_id', 'w.url', 'article_refreshes.applied_at'])
            ->map(fn ($r) => ['site_id' => $r->site_id, 'hash' => PageUrl::hash($r->url), 'changed_at' => $r->applied_at ? Carbon::parse($r->applied_at) : null]);
        $statuses = DB::table('article_refreshes')->where('reason', '!=', 'inbound_link')->select('status', DB::raw('count(*) c'))->groupBy('status')->pluck('c', 'status');

        return [
            'applied' => (int) ($statuses['applied'] ?? 0),
            'discarded' => (int) ($statuses['discarded'] ?? 0) + (int) ($statuses['reverted'] ?? 0),
            'failed' => (int) ($statuses['failed'] ?? 0),
            'sites' => $applied->pluck('site_id')->unique()->count(),
            // آپدیت‌ها از آبان شروع شده‌اند؛ با ۱۴ روز، دست‌کم نیمی از بازه‌ی فعلی بعد از آپدیت است
            'effect' => $this->beforeAfter($applied, $gsc, 14),
        ];
    }

    private function products(Collection $gsc): array
    {
        $statuses = DB::table('page_product_seo_optimizations')->select('status', DB::raw('count(*) c'))->groupBy('status')->pluck('c', 'status');
        $published = DB::table('page_product_seo_optimizations as o')
            ->join('site_products as p', 'p.id', '=', 'o.site_product_id')
            ->where('o.status', 'published')
            ->get(['o.site_id', 'p.url', 'o.published_at'])
            ->map(fn ($r) => ['site_id' => $r->site_id, 'hash' => PageUrl::hash($r->url), 'changed_at' => $r->published_at ? Carbon::parse($r->published_at) : null]);
        $all = (int) $statuses->sum();

        return [
            'published' => (int) ($statuses['published'] ?? 0),
            'ready' => (int) ($statuses['ready'] ?? 0) + (int) ($statuses['approved'] ?? 0),
            'skipped' => (int) ($statuses['skipped'] ?? 0),
            'failed_rate' => $this->pct((int) ($statuses['failed'] ?? 0), $all),
            'sites' => $published->pluck('site_id')->unique()->count(),
            'effect' => $this->beforeAfter($published, $gsc, 27),
        ];
    }

    private function audits(): array
    {
        $done = DB::table('seo_audits')->where('status', 'done')->whereNotNull('score')->orderBy('id')->get(['site_id', 'score', 'autofix', 'created_at']);
        $bySite = $done->groupBy('site_id');
        $repeat = $bySite->filter(fn ($g) => $g->count() > 1);
        $statuses = DB::table('seo_audits')->select('status', DB::raw('count(*) c'))->groupBy('status')->pluck('c', 'status');

        return [
            'done' => $done->count(),
            'failed_rate' => $this->pct((int) ($statuses['failed'] ?? 0), (int) $statuses->sum()),
            'sites' => $bySite->count(),
            'avg_score' => $bySite->count() ? (int) round($bySite->avg(fn ($g) => $g->last()->score)) : null,
            'repeat_sites' => $repeat->count(),
            'avg_gain' => $repeat->count() ? round($repeat->avg(fn ($g) => $g->last()->score - $g->first()->score), 1) : null,
            'improved_sites' => $repeat->filter(fn ($g) => $g->last()->score > $g->first()->score)->count(),
            'with_autofix' => $done->whereNotNull('autofix')->count(),
        ];
    }

    private function exitReasons(): Collection
    {
        return DB::table('subscription_exit_surveys')
            ->where('created_at', '>=', now()->subDays(90))
            ->whereNotNull('reason_key')
            ->select('reason_key', DB::raw('count(*) c'))
            ->groupBy('reason_key')
            ->orderByDesc('c')
            ->limit(8)
            ->pluck('c', 'reason_key');
    }

    private function pct(int|float $part, int|float $whole): ?float
    {
        return $whole > 0 ? round(100 * $part / $whole, 1) : null;
    }

    private function median(Collection $sorted): ?float
    {
        $n = $sorted->count();

        return $n ? (float) ($n % 2 ? $sorted[intdiv($n, 2)] : ($sorted[$n / 2 - 1] + $sorted[$n / 2]) / 2) : null;
    }
}
