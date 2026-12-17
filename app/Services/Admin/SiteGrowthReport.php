<?php

namespace App\Services\Admin;

use App\Services\GoogleSearchConsoleService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * رشد واقعی سایت‌های متصل به سرچ کنسول، از کلیک روزانه‌ی کل سایت (search_console_daily):
 *  - «ماه اخیر»: ۲۸ روز آخر در برابر ۲۸ روز قبلش (فصل و نوسان گوگل هم در آن هست)،
 *  - «از شروع یوتیکس»: ۲۸ روز آخر در برابر ۲۸ روزِ قبل از اضافه شدن سایت به یوتیکس.
 * سایتی که کمتر از MIN_CLICKS کلیک در دوره‌ی پایه داشته «داده‌ی کم» است و در درصدها شمرده نمی‌شود
 * (از ۳ به ۹ کلیک یعنی ۲۰۰٪، ولی چیزی نمی‌گوید).
 */
class SiteGrowthReport
{
    public const MIN_CLICKS = 20;

    /** درصد تغییری که کمتر از آن «ثابت» حساب می‌شود */
    public const STABLE_BAND = 10;

    /** برای ویترین: رشد و پایه‌ی حداقلی که یک نتیجه را قابل نمایش می‌کند */
    public const SHOWCASE_MIN_GROWTH = 30;
    public const SHOWCASE_MIN_BASELINE = 30;

    /** @param  Collection|null  $daily  ردیف‌های site_id, date, clicks, impressions, position (پیش‌فرض از جدول) */
    public function build(?Collection $daily = null): array
    {
        $daily ??= DB::table('search_console_daily')
            ->where('date', '>=', now()->subDays(GoogleSearchConsoleService::DAILY_HISTORY_DAYS + 10)->toDateString())
            ->get(['site_id', 'date', 'clicks', 'impressions', 'position']);

        $bySite = $daily->groupBy('site_id');
        $siteIds = $bySite->keys()->all();
        // سایت‌های حساب‌های ادمین (مثل خود youtix.site) مشتری نیستند
        $sites = DB::table('sites')->whereIn('id', $siteIds)
            ->whereNotIn('user_id', DB::table('users')->where('is_admin', true)->select('id'))
            ->get(['id', 'domain', 'niche', 'user_id', 'created_at'])->keyBy('id');
        $users = DB::table('users')->whereIn('id', $sites->pluck('user_id')->unique())->get(['id', 'name', 'phone', 'email'])->keyBy('id');
        $paid = DB::table('subscriptions')->join('plans', 'plans.id', '=', 'subscriptions.plan_id')
            ->where('plans.is_free', false)->where('subscriptions.status', 'active')->where('subscriptions.ends_at', '>=', now())
            ->pluck('subscriptions.user_id')->flip();
        $activity = $this->activity($siteIds);

        $rows = $bySite->map(fn (Collection $days, $siteId) => $this->site($days, $sites->get($siteId), $activity[$siteId] ?? [], $users, $paid))
            ->filter()
            ->values();

        return [
            'generated_at' => now(),
            'connected' => DB::table('site_search_console_properties')->count(),
            'with_history' => $rows->count(),
            'history_from' => $daily->min('date'),
            'recent' => $this->summary($rows, 'recent'),
            'since' => $this->summary($rows, 'since'),
            'since_active' => $this->summary($rows->where('active', true), 'since'),
            'since_inactive' => $this->summary($rows->where('active', false), 'since'),
            'showcase' => $this->showcase($rows),
            // اول سایت‌هایی که قضاوت‌پذیرند (به ترتیب رشد از شروع، بعد ماه اخیر)، «داده‌ی کم»ها آخر
            'sites' => $rows->sortBy([
                fn ($a, $b) => $this->judged($b) <=> $this->judged($a),
                fn ($a, $b) => ($b['since']['change'] ?? $b['recent']['change'] ?? -INF) <=> ($a['since']['change'] ?? $a['recent']['change'] ?? -INF),
            ])->values(),
        ];
    }

    protected function site(Collection $days, ?object $site, array $activity, Collection $users, Collection $paid): ?array
    {
        if (! $site || $days->isEmpty()) {
            return null;
        }

        $byDate = $days->keyBy(fn ($d) => (string) $d->date);
        $end = Carbon::parse($days->max('date'));
        $window = fn (Carbon $from, Carbon $to) => $this->window($byDate, $from, $to);

        $last = $window($end->copy()->subDays(27), $end);
        $prev = $window($end->copy()->subDays(55), $end->copy()->subDays(28));

        // شروع یوتیکس = روزی که سایت اضافه شد؛ «بعد» فقط وقتی معنا دارد که ۲۸ روز کامل از آن گذشته باشد
        $start = Carbon::parse($site->created_at)->startOfDay();
        $before = $window($start->copy()->subDays(28), $start->copy()->subDay());
        $since = $start->lte($end->copy()->subDays(27)) && $before['days'] >= 20 ? $this->compare($last, $before) : null;

        $weekly = collect(range(25, 0))->map(fn ($w) => $window($end->copy()->subDays($w * 7 + 6), $end->copy()->subDays($w * 7))['clicks'])->values();
        $monthly = collect(range(15, 0))->map(function ($m) use ($end, $window) {
            $from = $end->copy()->subMonthsNoOverflow($m)->startOfMonth();
            $w = $window($from, $from->copy()->endOfMonth()->min($end));

            // میانگین روزانه، تا ماه جاری که هنوز تمام نشده «افت» دیده نشود
            return ['month' => $from->format('Y-m'), 'clicks' => $w['clicks'], 'impressions' => $w['impressions'], 'days' => $w['days'],
                'per_day' => $w['days'] ? round($w['clicks'] / $w['days'], 1) : 0];
        })->filter(fn ($m) => $m['days'] > 0)->values();

        $user = $users->get($site->user_id);

        return [
            'site_id' => $site->id,
            'domain' => $site->domain,
            'niche' => $site->niche,
            'owner' => $user->name ?? null,
            'phone' => $user->phone ?? $user->email ?? null,
            'paid' => isset($paid[$site->user_id]),
            'joined' => $start,
            'activity' => $activity,
            'active' => ($activity['articles'] ?? 0) + ($activity['refreshes'] ?? 0) + ($activity['product_seo'] ?? 0) > 0,
            // برای ویترین: یک محصول یا یک آپدیت، رشد سایت را به یوتیکس نسبت نمی‌دهد
            'substantial' => ($activity['articles'] ?? 0) >= 3 || ($activity['refreshes'] ?? 0) >= 3 || ($activity['product_seo'] ?? 0) >= 10,
            'recent' => $this->compare($last, $prev),
            'since' => $since,
            'before' => $before,
            'last' => $last,
            'weekly' => $weekly,
            'monthly' => $monthly,
        ];
    }

    protected function judged(array $row): bool
    {
        return ($row['since']['verdict'] ?? $row['recent']['verdict']) !== 'low_data';
    }

    /** @return array{clicks:int, impressions:int, position:?float, days:int} */
    protected function window(Collection $byDate, Carbon $from, Carbon $to): array
    {
        $clicks = $impressions = $days = 0;
        $posSum = 0.0;
        for ($d = $from->copy(); $d->lte($to); $d->addDay()) {
            $row = $byDate->get($d->toDateString());
            if ($row) {
                $days++;
                $clicks += (int) $row->clicks;
                $impressions += (int) $row->impressions;
                $posSum += (float) $row->position * (int) $row->impressions;
            }
        }

        return ['clicks' => $clicks, 'impressions' => $impressions, 'position' => $impressions > 0 ? round($posSum / $impressions, 1) : null, 'days' => $days];
    }

    /** @return array{clicks_before:int, clicks_after:int, change:?float, impressions_change:?float, position_before:?float, position_after:?float, verdict:string} */
    protected function compare(array $after, array $before): array
    {
        $pct = fn ($a, $b) => $b > 0 ? round(100 * ($a - $b) / $b, 1) : null;
        $change = $pct($after['clicks'], $before['clicks']);

        $verdict = match (true) {
            $before['clicks'] < self::MIN_CLICKS => 'low_data',
            $change >= self::STABLE_BAND => 'growing',
            $change <= -self::STABLE_BAND => 'declining',
            default => 'stable',
        };

        return [
            'clicks_before' => $before['clicks'],
            'clicks_after' => $after['clicks'],
            'change' => $change,
            'impressions_before' => $before['impressions'],
            'impressions_after' => $after['impressions'],
            'impressions_change' => $pct($after['impressions'], $before['impressions']),
            'position_before' => $before['position'],
            'position_after' => $after['position'],
            'verdict' => $verdict,
        ];
    }

    public const BUCKETS = ['افت بیش از ۳۰٪', 'افت ۱۰ تا ۳۰٪', 'ثابت (±۱۰٪)', 'رشد ۱۰ تا ۳۰٪', 'رشد ۳۰ تا ۱۰۰٪', 'رشد بیش از ۱۰۰٪'];

    public static function bucket(float $change): int
    {
        return match (true) {
            $change <= -30 => 0,
            $change <= -self::STABLE_BAND => 1,
            $change < self::STABLE_BAND => 2,
            $change < 30 => 3,
            $change < 100 => 4,
            default => 5,
        };
    }

    protected function summary(Collection $rows, string $key): array
    {
        $cmp = $rows->pluck($key)->filter();
        $judged = $cmp->where('verdict', '!=', 'low_data');
        $count = fn ($v) => $judged->where('verdict', $v)->count();
        $pct = fn ($n) => $judged->count() ? round(100 * $n / $judged->count(), 1) : null;
        $changes = $judged->pluck('change')->filter(fn ($c) => $c !== null)->sort()->values();

        return [
            'sites' => $cmp->count(),
            'judged' => $judged->count(),
            'low_data' => $cmp->count() - $judged->count(),
            'growing' => $count('growing'),
            'stable' => $count('stable'),
            'declining' => $count('declining'),
            'growing_pct' => $pct($count('growing')),
            'stable_pct' => $pct($count('stable')),
            'declining_pct' => $pct($count('declining')),
            'median_change' => $changes->isEmpty() ? null : round((float) $changes->median(), 1),
            'clicks_before' => (int) $judged->sum('clicks_before'),
            'clicks_after' => (int) $judged->sum('clicks_after'),
            // برای پخش: چند سایت در هر بازه‌ی تغییر (مرزها همان مرز رشد/ثابت/افت)
            'buckets' => collect(self::BUCKETS)->map(fn ($label, $i) => ['label' => $label, 'count' => $changes->filter(fn ($c) => self::bucket($c) === $i)->count()])->values(),
        ];
    }

    /**
     * نتیجه‌های قابل نمایش: رشد واقعی از شروع یوتیکس (یا اگر هنوز ۲۸ روز نگذشته، ماه اخیر)، با پایه‌ی کافی
     * و کار واقعی یوتیکس روی سایت؛ به ترتیب بیشترین کلیک اضافه.
     */
    protected function showcase(Collection $rows): Collection
    {
        return $rows->filter(fn ($r) => $r['substantial'])
            ->map(function ($r) {
                $basis = $r['since'] ? 'since' : 'recent';
                $c = $r[$basis];

                return $c && $c['verdict'] === 'growing' && $c['change'] >= self::SHOWCASE_MIN_GROWTH && $c['clicks_before'] >= self::SHOWCASE_MIN_BASELINE
                    ? $r + ['basis' => $basis, 'gain' => $c['clicks_after'] - $c['clicks_before']]
                    : null;
            })
            ->filter()
            ->sortByDesc('gain')
            ->values();
    }

    /** کار یوتیکس روی هر سایت: مقاله‌ی منتشرشده، آپدیت مقاله‌ی قدیمی، سئوی محصول. @return array<int, array> */
    protected function activity(array $siteIds): array
    {
        $count = fn (string $table, string $col, $where) => DB::table($table)->whereIn($col, $siteIds)->where($where)->groupBy($col)->pluck(DB::raw('count(*)'), $col);

        $articles = $count('articles', 'website_id', fn ($q) => $q->where('publish_status', 'published'));
        $productArticles = $count('product_articles', 'site_id', fn ($q) => $q->where('publish_status', 'published'));
        $refreshes = $count('article_refreshes', 'site_id', fn ($q) => $q->where('status', 'applied')->where('reason', '!=', 'inbound_link'));
        $productSeo = $count('page_product_seo_optimizations', 'site_id', fn ($q) => $q->where('status', 'published'));

        $out = [];
        foreach ($siteIds as $id) {
            $out[$id] = [
                'articles' => (int) ($articles[$id] ?? 0) + (int) ($productArticles[$id] ?? 0),
                'refreshes' => (int) ($refreshes[$id] ?? 0),
                'product_seo' => (int) ($productSeo[$id] ?? 0),
            ];
        }

        return $out;
    }
}
