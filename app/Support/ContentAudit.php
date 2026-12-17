<?php

namespace App\Support;

use Carbon\CarbonInterface;
use Morilog\Jalali\Jalalian;

/**
 * بررسی سئوی یک مقاله بدون AI: لینک داخلی، سال‌های قدیمی، تازگی، طول و ساختار.
 * هم برای تشخیص «این مقاله آپدیت لازم دارد» در فهرست، هم برای گفتن ایرادها به AI هنگام بازنویسی.
 */
final class ContentAudit
{
    /** مقاله‌ای که بیشتر از این به‌روز نشده، از نظر تازگی قدیمی حساب می‌شود. */
    public const STALE_DAYS = 365;

    public const THIN_WORDS = 500;

    public const HIGH = 'high';

    public const MEDIUM = 'medium';

    /** تیتری که بخش پرسش‌های متداول را نشان می‌دهد. */
    public const FAQ_HEADING = '(?:سوال|سؤال|پرسش|FAQ|Frequently asked|Common questions|Questions fréquentes|Foire aux questions|Häufig gestellte Fragen|Preguntas frecuentes|Perguntas frequentes|Domande frequenti|Sıkça sorulan|Sık sorulan|الأسئلة الشائعة|الأسئلة المتكررة|Veelgestelde vragen)';

    public const CONCLUSION_HEADING = '(?:جمع[\s‌]?بندی|نتیجه[\s‌]?گیری|سخن پایانی|کلام آخر|حرف آخر|conclusion)';

    /** مقاله‌های صفحه‌ی اول گوگل معمولاً بیشتر از این‌اند؛ کمتر از آن یعنی احتمالاً زیرموضوعی جا افتاده. */
    public const SHORT_WORDS = 1200;

    /** پاراگرافی بلندتر از این روی موبایل دیوار متن است و خواننده رهایش می‌کند. */
    public const LONG_PARAGRAPH_WORDS = 120;

    /**
     * @return array{words:int, internal_links:int, external_links:int, headings:int, outdated_years:array<int, int>, internal_urls:array<int, string>, has_faq:bool, lists:int}
     */
    public static function audit(string $content, string $format, ?string $siteDomain): array
    {
        $links = self::links($content, $format, $siteDomain);
        $text = self::plainText($content, $format);

        return [
            'words' => self::words($text),
            'internal_links' => count($links['internal']),
            'external_links' => $links['external'],
            'headings' => $format === RefreshBlocks::HTML
                ? preg_match_all('/<h[2-4][\s>]/i', $content)
                : preg_match_all('/^\s{0,3}#{2,4}\s/m', $content),
            'outdated_years' => self::outdatedYears($text),
            'internal_urls' => array_slice($links['internal'], 0, 100),
            // بلوک FAQ افزونه‌های سئو هم پرسش‌های متداول است
            'has_faq' => $format === RefreshBlocks::HTML
                ? (bool) preg_match('/<h[2-4]\b[^>]*>(?:(?!<\/h[2-4]).)*?'.self::FAQ_HEADING.'|wp:(?:rank-math|yoast)\/faq-block|FAQPage/isu', $content)
                : (bool) preg_match('/^\s{0,3}#{2,4}\s.*'.self::FAQ_HEADING.'/miu', $content),
            'lists' => $format === RefreshBlocks::HTML
                ? preg_match_all('/<(?:ul|ol)[\s>]/i', $content)
                : preg_match_all('/^\s{0,3}(?:[-*+]|\d+[.)])\s+\S/m', $content),
            'has_conclusion' => $format === RefreshBlocks::HTML
                ? (bool) preg_match('/<h[2-4]\b[^>]*>(?:(?!<\/h[2-4]).)*?'.self::CONCLUSION_HEADING.'/isu', $content)
                : (bool) preg_match('/^\s{0,3}#{2,4}\s.*'.self::CONCLUSION_HEADING.'/miu', $content),
            // عنوان مقاله را قالب H1 می‌کند؛ H1 داخل متن یعنی دو H1 روی صفحه
            'h1' => $format === RefreshBlocks::HTML ? preg_match_all('/<h1[\s>]/i', $content) : preg_match_all('/^\s{0,3}#\s/m', $content),
            'images_without_alt' => $format === RefreshBlocks::HTML ? count(PostHtml::imagesWithoutAlt($content)) : preg_match_all('/!\[\s*\]\(/u', $content),
            'long_paragraphs' => count(array_filter(self::paragraphs($content, $format), fn (string $p) => self::words($p) > self::LONG_PARAGRAPH_WORDS)),
        ];
    }

    /** @return array<int, string> متن ساده‌ی هر پاراگراف */
    protected static function paragraphs(string $content, string $format): array
    {
        if ($format === RefreshBlocks::HTML) {
            preg_match_all('/<p\b[^>]*>([\s\S]*?)<\/p\s*>/i', $content, $m);

            return array_map(fn (string $p) => self::plainText($p, $format), $m[1]);
        }

        $blocks = preg_split('/\n[ \t]*\n/', $content) ?: [];

        return array_map(fn (string $p) => self::plainText($p, $format), array_filter($blocks, fn (string $b) => ! preg_match('/^\s*(#|[-*+]\s|\d+[.)]\s|\||!\[)/', $b)));
    }

    /**
     * کارهای مشخصی که به‌روزرسانی این مقاله باید انجام دهد (برای AI)، علاوه بر ایرادهای issues.
     * audit قدیمی که کلید تازه را ندارد، آن کار را «نامعلوم» حساب می‌کند و نمی‌خواهد.
     *
     * @param  array<string, mixed>  $audit  خروجی audit
     * @return array<int, string>
     */
    public static function refreshTasks(array $audit, string $format): array
    {
        $words = (int) ($audit['words'] ?? 0);
        $tasks = [];

        if (($audit['has_faq'] ?? true) === false && $words >= 300) {
            $tasks[] = $format === RefreshBlocks::HTML
                ? 'مقاله بخش پرسش‌های متداول ندارد: یک بخش تازه بساز با insert_after روی آخرین بلوکِ بخشی که درست قبل از جمع‌بندی است (اگر جمع‌بندی ندارد، آخرین بلوک مقاله). محتوا با <h2>سوالات متداول</h2> شروع شود، بعد ۵ سؤال واقعی جستجوکننده‌ها (اول از جستجوهای سرچ کنسول، بعد سؤال‌هایی که معمولاً در «سؤالات مرتبط» گوگل برای این موضوع می‌آید) هر کدام با <h3> و جواب مستقیم ۴۰ تا ۸۰ کلمه‌ای در <p>. سؤال تکراریِ حرف‌های خود مقاله نباشد.'
                : 'مقاله بخش پرسش‌ها ندارد: در آخرین بخش پیش از جمع‌بندی، ۵ سؤال واقعی جستجوکننده‌ها را هر کدام با ### و یک جواب مستقیم ۴۰ تا ۸۰ کلمه‌ای اضافه کن.';
        }

        if ((int) ($audit['lists'] ?? 1) === 0 && $words >= 400) {
            $tasks[] = 'مقاله هیچ فهرستی ندارد: دست‌کم یک جا که مراحل، معیارهای انتخاب یا مقایسه آمده را با فهرست (ul/ol یا -) خواناتر کن؛ در replace همان پاراگراف یا در متن تازه.';
        }

        if (($audit['has_conclusion'] ?? true) === false && $words >= 600 && $format === RefreshBlocks::HTML) {
            $tasks[] = 'مقاله جمع‌بندی ندارد: یک بخش کوتاه آخر مقاله اضافه کن (insert_after روی آخرین بلوک مقاله، بعد از پرسش‌های متداول اگر آن را هم می‌سازی) که با <h2>جمع‌بندی</h2> شروع شود: نکته‌های اصلی در دو سه جمله یا یک فهرست کوتاه، و قدم بعدی خواننده (اگر مقاله تجاری است، استعلام یا سفارش از همین سایت).';
        }

        if ((int) ($audit['long_paragraphs'] ?? 0) > 0) {
            $tasks[] = self::fa((int) $audit['long_paragraphs']).' پاراگراف خیلی بلند (بیش از '.self::fa(self::LONG_PARAGRAPH_WORDS).' کلمه) دارد: مهم‌ترین‌هایشان را در replace به دو سه پاراگراف کوتاه‌تر یا یک فهرست بشکن، بدون حذف حرفی.';
        }

        if ($words > 0 && $words < self::SHORT_WORDS) {
            $tasks[] = 'متن کوتاه است ('.self::fa($words).' کلمه): زیرموضوع‌هایی که جستجوکننده لازم دارد و در مقاله نیست را با ۲ تا ۳ بخش تازه (زیرتیتر h3/### و متن) اضافه کن؛ حدود '
                .self::fa(min(900, max(300, self::SHORT_WORDS - $words))).' کلمه‌ی مفید تازه، نه پرحرفی.';
        }

        return $tasks;
    }

    /**
     * لینک‌های یکتای داخلی (همین دامنه یا آدرس نسبی) و تعداد لینک‌های بیرونی؛ لینک فایل و تصویر حساب نمی‌شود.
     *
     * @return array{internal: array<int, string>, external: int}
     */
    public static function links(string $content, string $format, ?string $siteDomain): array
    {
        $pattern = $format === RefreshBlocks::HTML
            ? '/<a\b[^>]*\bhref\s*=\s*["\']([^"\']+)["\']/i'
            : '/\]\((\S+?)\)/u';
        preg_match_all($pattern, $content, $m);

        $domain = self::host($siteDomain);
        $internal = [];
        $external = 0;

        foreach ($m[1] as $href) {
            $href = trim(html_entity_decode($href, ENT_QUOTES | ENT_HTML5, 'UTF-8'));

            if ($href === '' || str_starts_with($href, '#') || preg_match('/^(mailto|tel|javascript):/i', $href)
                || preg_match('/\.(jpe?g|png|gif|webp|svg|pdf|zip|mp4|mp3)(\?|$)/i', $href) || str_contains($href, '/wp-content/uploads/')) {
                continue;
            }

            $host = str_starts_with($href, '/') && ! str_starts_with($href, '//') ? $domain : self::host(parse_url($href, PHP_URL_HOST) ?: null);

            if ($domain !== null && $host === $domain) {
                // www، اسلش آخر و # فرقی در صفحه‌ی مقصد نمی‌سازد
                $key = PageUrl::hash(str_starts_with($href, '/') ? 'https://'.$domain.$href : $href) ?? $href;
                $internal[$key] ??= strtok($href, '#');
            } elseif ($host !== null) {
                $external++;
            }
        }

        return ['internal' => array_values($internal), 'external' => $external];
    }

    /** لینک داخلی پیشنهادی برای این طول متن: حدوداً یکی برای هر ۴۰۰ کلمه، بین ۲ تا ۸. */
    public static function recommendedLinks(int $words): int
    {
        return max(2, min(8, (int) ceil($words / 400)));
    }

    /**
     * سال‌های گذشته‌ای که در متن آمده (هجری شمسی ۱۳۹۰ به بعد، میلادی ۲۰۱۰ به بعد).
     *
     * @return array<int, int>
     */
    public static function outdatedYears(string $text, ?CarbonInterface $now = null): array
    {
        ['jalali_year' => $jy, 'gregorian_year' => $gy] = self::today($now);
        preg_match_all('/(?<!\d)(1[34]\d\d|20\d\d)(?!\d)/', self::latin($text), $m);

        $years = array_filter(array_map('intval', $m[1]), fn (int $y) => ($y >= 1390 && $y < $jy) || ($y >= 2010 && $y < $gy));
        $years = array_values(array_unique($years));
        rsort($years);

        return $years;
    }

    /**
     * @return array{jalali:string, gregorian:string, jalali_year:int, gregorian_year:int}
     */
    public static function today(?CarbonInterface $now = null): array
    {
        $now ??= now();
        $jalali = Jalalian::fromCarbon($now->copy());

        return [
            'jalali' => $jalali->format('j F Y'),
            'gregorian' => $now->format('Y-m-d'),
            'jalali_year' => $jalali->getYear(),
            'gregorian_year' => (int) $now->format('Y'),
        ];
    }

    /**
     * ایرادهای سئو برای نمایش و برای AI. audit خالی یعنی متن هنوز خوانده نشده؛ فقط ایرادهای عنوان و تاریخ گفته می‌شود.
     *
     * @param  array<string, mixed>|null  $audit  خروجی audit
     * @return array<int, array{code:string, severity:string, label:string, detail:string}>
     */
    public static function issues(?array $audit, string $title, ?CarbonInterface $updatedAt, ?CarbonInterface $now = null): array
    {
        $now ??= now();
        $issues = [];
        $titleYears = self::outdatedYears($title, $now);
        $today = self::today($now);

        if ($titleYears !== []) {
            // a Gregorian year in the title is compared with the current Gregorian year, not the Jalali one
            $current = $titleYears[0] >= 1900 ? $today['gregorian_year'] : $today['jalali_year'];
            $issues[] = self::issue('outdated_year_title', self::HIGH, 'Outdated year in title',
                'The title mentions '.$titleYears[0].', so users and Google see the article as old (current year: '.$current.').');
        }

        if ($audit !== null) {
            $words = (int) ($audit['words'] ?? 0);
            $links = (int) ($audit['internal_links'] ?? 0);
            $recommended = self::recommendedLinks($words);

            if ($links === 0) {
                $issues[] = self::issue('no_internal_links', self::HIGH, 'No internal links',
                    'This article links to no other page on the site; for its length it needs about '.$recommended.' relevant internal links.');
            } elseif ($links < $recommended) {
                $issues[] = self::issue('weak_internal_links', self::MEDIUM, 'Few internal links',
                    'It has '.$links.' internal links; about '.$recommended.' relevant links would suit its length.');
            }

            $textYears = array_values(array_diff((array) ($audit['outdated_years'] ?? []), $titleYears));
            if ($textYears !== []) {
                $issues[] = self::issue('outdated_year_text', self::MEDIUM, 'Mentions past years',
                    'The text mentions '.implode(', ', array_slice($textYears, 0, 3)).'; update it if it describes the current situation.');
            }

            if ($words > 0 && $words < self::THIN_WORDS) {
                $issues[] = self::issue('thin_content', self::MEDIUM, 'Thin content',
                    "Only {$words} words; it probably doesn't answer everything searchers want to know.");
            }

            if (($audit['has_faq'] ?? true) === false && $words >= self::THIN_WORDS) {
                $issues[] = self::issue('no_faq', self::MEDIUM, 'No FAQ section',
                    "It doesn't give short, direct answers to searchers' common questions; an FAQ section helps readers and makes FAQ schema possible.");
            }

            if ((int) ($audit['h1'] ?? 0) > 0) {
                $issues[] = self::issue('h1_in_content', self::MEDIUM, 'Extra H1 heading',
                    "The article text has its own H1 while the article title is already the page's H1; two H1s blur the page structure for Google. The update turns it into an H2.");
            }

            if ((int) ($audit['images_without_alt'] ?? 0) > 0) {
                $issues[] = self::issue('img_alt_missing', self::MEDIUM, 'Images without alt',
                    (int) $audit['images_without_alt'].' images in the text have no alt text; Google cannot tell what they show and they do not appear in image search.');
            }

            if ($words >= 600 && (int) ($audit['headings'] ?? 0) === 0) {
                $issues[] = self::issue('no_headings', self::MEDIUM, 'No headings',
                    'Long text without headings is hard for users and Google to scan.');
            }
        }

        if ($updatedAt && $updatedAt->diffInDays($now) > self::STALE_DAYS) {
            $months = (int) floor($updatedAt->diffInMonths($now));
            $issues[] = self::issue('stale', self::MEDIUM, 'Not updated in a long time',
                "This article hasn't changed in {$months} months; Google prefers fresh content.");
        }

        return $issues;
    }

    /**
     * «آپدیت لازم دارد»: یک ایراد جدی یا دو ایراد متوسط.
     *
     * @param  array<int, array{severity:string}>  $issues
     */
    public static function needsUpdate(array $issues): bool
    {
        $high = count(array_filter($issues, fn ($i) => $i['severity'] === self::HIGH));

        return $high > 0 || count($issues) - $high >= 2;
    }

    public static function plainText(string $content, string $format): string
    {
        $text = $format === RefreshBlocks::HTML
            ? strip_tags((string) preg_replace('/<(script|style)\b[\s\S]*?<\/\1>|\[\/?[A-Za-z][\w-]*(?:\s[^\]]*)?\]/i', ' ', $content))
            : (string) preg_replace('/!\[[^\]]*\]\([^)]*\)|\]\([^)]*\)|[#*_>`\[\]]/u', ' ', $content);

        return trim((string) preg_replace('/\s+/u', ' ', html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8')));
    }

    protected static function fa(int|string $value): string
    {
        return AutopilotScheduleText::toPersianDigits($value);
    }

    protected static function latin(string $text): string
    {
        return strtr($text, ['۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9']);
    }

    protected static function words(string $text): int
    {
        return $text === '' ? 0 : count(preg_split('/\s+/u', $text));
    }

    protected static function host(?string $host): ?string
    {
        if (! $host) {
            return null;
        }

        $host = mb_strtolower(trim((string) (parse_url(str_contains($host, '//') ? $host : '//'.$host, PHP_URL_HOST) ?: $host)));

        return preg_replace('/^www\./', '', $host);
    }

    /** @return array{code:string, severity:string, label:string, detail:string} */
    protected static function issue(string $code, string $severity, string $label, string $detail): array
    {
        return compact('code', 'severity', 'label', 'detail');
    }
}
