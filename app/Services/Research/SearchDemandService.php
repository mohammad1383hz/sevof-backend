<?php

namespace App\Services\Research;

use App\Models\Site;
use App\Services\SearchConsoleInsightsService;
use App\Support\ContentLanguage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * آیا کسی واقعاً عبارت هدف هر ایده را جستجو می‌کند؟
 * API حجم جستجو نداریم؛ سه شاهد واقعی به ترتیب قوت:
 *  ۱) جستجوهای سرچ کنسول خود سایت (عدد نمایش واقعی)،
 *  ۲) پیشنهادهای خودکار گوگل که قبلاً برای Entity گرفته شده،
 *  ۳) یک پرسش autocomplete برای ایده‌هایی که هیچ شاهدی ندارند.
 * گوگل فقط عبارتی را پیشنهاد می‌دهد که جستجوی معناداری دارد؛ پس «در پیشنهادها هست» یعنی تقاضا هست.
 * هیچ هوش مصنوعی صدا زده نمی‌شود.
 */
class SearchDemandService
{
    public const SOURCE_GSC = 'search_console';
    public const SOURCE_SUGGEST = 'google_suggest';
    public const SOURCE_PARTIAL = 'partial_suggest';
    public const SOURCE_NONE = 'none';

    public function __construct(protected EntityKeywordSuggestionService $suggest) {}

    /**
     * @param  array<int, array>  $ideas  هر ایده با title و search_phrase (عبارتی که AI گفته هدف گرفته)
     * @param  array<int, array>  $keywords  پیشنهادهای ذخیره‌شده‌ی گوگل (base_keyword)
     * @return array<int, array> همان ایده‌ها با کلید demand
     */
    public function score(Site $site, array $ideas, array $keywords, int $maxProbes = 5): array
    {
        $gsc = $this->gscQueries($site);
        $suggested = collect($keywords)
            ->pluck('base_keyword')
            ->filter()
            ->map(fn ($k) => $this->norm((string) $k))
            ->filter()
            ->unique()
            ->values()
            ->all();
        $probes = 0;
        $language = ContentLanguage::forSite($site);

        foreach ($ideas as &$idea) {
            $phrase = trim((string) ($idea['search_phrase'] ?? ''));
            $target = $phrase !== '' ? $phrase : (string) ($idea['title'] ?? '');
            $idea['demand'] = $this->evaluate($target, $gsc, $suggested, $probes < $maxProbes ? $language : null, $probes);
        }
        unset($idea);

        return $ideas;
    }

    /** @param  array<string, int>  $gsc  جستجوی نرمال‌شده => نمایش */
    protected function evaluate(string $target, array $gsc, array $suggested, ?string $probeLanguage, int &$probes): array
    {
        $t = $this->norm($target);

        // ۱) سرچ کنسول: جستجوهایی که دست‌کم ۷۵٪ کلمه‌های اصلی همین عبارت را دارند.
        // «نگهداری سردخانه» شاهد «سردخانه زیرصفر برای داروهای حساس» نیست؛ فقط نشان می‌دهد موضوع کلی جستجو دارد.
        $core = $this->core($t);
        $matches = [];
        $topic = 0;
        foreach ($gsc as $query => $impressions) {
            $overlap = $this->overlap($core, $this->core($query));
            if ($overlap >= 0.75) {
                $matches[$query] = $impressions;
            } elseif ($overlap >= 0.5) {
                $topic += $impressions;
            }
        }
        if ($matches !== []) {
            arsort($matches);
            $impressions = array_sum($matches);

            return [
                'phrase' => $target,
                'source' => self::SOURCE_GSC,
                'impressions' => $impressions,
                'queries' => array_slice(array_keys($matches), 0, 5),
                // ۱۰ نمایش ≈ ۷۵، ۱۰۰ ≈ ۹۰، ۱۰۰۰ و بیشتر = ۱۰۰
                'score' => (int) min(100, 60 + round(15 * log10(max(1, $impressions)))),
            ];
        }

        // ۲) پیشنهادهای گوگل که قبلاً برای Entity گرفته شده
        foreach ($suggested as $keyword) {
            if ($this->overlap($core, $this->core($keyword)) >= 0.75) {
                return ['phrase' => $target, 'source' => self::SOURCE_SUGGEST, 'matched' => $keyword, 'score' => 70];
            }
        }

        $topicOnly = $topic > 0 ? ['phrase' => $target, 'source' => self::SOURCE_PARTIAL, 'topic_impressions' => $topic, 'score' => 35] : null;

        // ۳) یک پرسش autocomplete زنده (رایگان از پایتون، وگرنه JustSerp)
        if ($probeLanguage === null || $t === '') {
            return $topicOnly ?? ['phrase' => $target, 'source' => null, 'score' => null];
        }

        $probes++;
        try {
            $suggestions = collect($this->autocomplete($target, $probeLanguage))
                ->map(fn ($s) => $this->norm((string) (is_array($s) ? ($s['value'] ?? '') : $s)))
                ->filter()
                ->values();
        } catch (Throwable $e) {
            Log::warning('SearchDemandService: autocomplete probe failed', ['phrase' => $target, 'error' => $e->getMessage()]);

            return $topicOnly ?? ['phrase' => $target, 'source' => null, 'score' => null];
        }

        $best = $suggestions->map(fn ($s) => $this->overlap($core, $this->core($s)))->max() ?? 0;
        if ($best >= 0.75) {
            return ['phrase' => $target, 'source' => self::SOURCE_SUGGEST, 'matched' => $t, 'score' => 65];
        }

        // گوگل عبارت را پیشنهاد نمی‌دهد ولی شکل نزدیکش را دارد، یا موضوع کلی در سرچ کنسول دیده شده: تقاضای ضعیف
        if ($best >= 0.5 || $topicOnly) {
            return ($topicOnly ?? ['phrase' => $target, 'source' => self::SOURCE_PARTIAL, 'score' => 35]) + ['suggestions' => $suggestions->take(3)->all()];
        }

        return ['phrase' => $target, 'source' => self::SOURCE_NONE, 'suggestions' => $suggestions->take(3)->all(), 'score' => 10];
    }

    protected function autocomplete(string $query, string $language): array
    {
        return $this->suggest->fetchAutocomplete($query, $language);
    }

    /** @return array<string, int> */
    protected function gscQueries(Site $site): array
    {
        // آخرین بازه‌ی هر سایت؛ جمع روی همه‌ی بازه‌ها عددها را دو برابر نشان می‌داد
        $end = DB::table('search_console_query_metrics')->where('site_id', $site->id)->max('end_date');
        if (! $end) {
            return [];
        }

        $rows = DB::table('search_console_query_metrics')
            ->where('site_id', $site->id)
            ->where('end_date', $end)
            ->selectRaw('query, SUM(impressions) as impressions')
            ->groupBy('query')
            ->orderByDesc('impressions')
            ->limit(2000)
            ->pluck('impressions', 'query');

        $out = [];
        foreach ($rows as $query => $impressions) {
            $q = $this->norm((string) $query);
            if ($q !== '') {
                $out[$q] = ($out[$q] ?? 0) + (int) $impressions;
            }
        }

        return $out;
    }

    /** کلمه‌هایی که موضوع را می‌سازند؛ حرف ربط و کلمه‌ی نیت (قیمت، راهنمای خرید، ...) شمرده نمی‌شوند. */
    protected const NOT_CORE = ['و', 'در', 'با', 'از', 'به', 'برای', 'که', 'را', 'یا', 'تا', 'این', 'آن', 'چه', 'چرا', 'ایا', 'آیا', 'چطور', 'چگونه', 'کدام', 'است', 'هست', 'می', 'ها', 'های', 'کنیم', 'کند',
        'قیمت', 'خرید', 'راهنمای', 'راهنما', 'بهترین', 'مقایسه', 'انواع', 'آموزش', 'اموزش', 'روش', 'نحوه', 'علت', 'چیست', 'اشتباهات', 'رایج', 'نکات', 'مزایا', 'معایب', 'تفاوت', 'ارزان', 'مناسب', 'انتخاب'];

    protected function core(string $normalized): array
    {
        return array_values(array_unique(array_diff($this->words($normalized), self::NOT_CORE)));
    }

    /** چه سهمی از کلمه‌های اصلی عبارت در جستجو هست؛ جستجوی کلی‌تر از عبارت نمره‌ی کامل نمی‌گیرد. */
    protected function overlap(array $phraseCore, array $queryCore): float
    {
        if ($phraseCore === [] || $queryCore === []) {
            return 0.0;
        }

        return count(array_intersect($phraseCore, $queryCore)) / count($phraseCore);
    }

    protected function words(string $normalized): array
    {
        return array_values(array_filter(explode(' ', $normalized), fn ($w) => $w !== ''));
    }

    protected function norm(string $text): string
    {
        $text = SearchConsoleInsightsService::normalizeText($text);
        $text = strtr($text, ['أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ئ' => 'ی', 'ؤ' => 'و']);

        return trim((string) preg_replace('/\s+/u', ' ', (string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', $text)));
    }
}
