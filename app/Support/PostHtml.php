<?php

namespace App\Support;

use App\Services\SeoAudit\SeoAuditFixService;

/**
 * کار امن با HTML خام پست‌های قدیمی وردپرس برای بازنویسی با AI:
 * - split: بخش‌بندی روی تیترهای H2 (یا H3 اگر H2 نیست) که کنار هم گذاشتنشان دقیقاً همان HTML اصلی است
 * - mask: هر چیزی که AI نباید دست بزند (تصویر، ویدیو، جدول، کد، شورت‌کد، نشانه‌های ویرایشگر بلوکی،
 *   تیتر H2 و آدرس لینک‌ها) با نشانه‌ی {{KEEP_n}} / {{A_n}} عوض می‌شود و بعد عیناً برمی‌گردد
 * - problems: خروجی AI فقط وقتی پذیرفته می‌شود که همه‌ی نشانه‌ها سر جایشان باشد و تگ خطرناکی نساخته باشد
 */
final class PostHtml
{
    /** تگ‌هایی که AI در متن تازه اجازه‌ی ساختنشان را ندارد. */
    // h2 جای درستش را ArticleRefreshService::headingProblems می‌سنجد (فقط شروع بخش تازه)
    protected const FORBIDDEN_TAGS = 'script|style|iframe|object|embed|form|input|button|svg|link|meta|img|picture|video|audio|table|h1';

    /** تگ‌های متنی که باز و بسته شدنشان باید جفت باشد. */
    protected const BALANCED_TAGS = ['p', 'ul', 'ol', 'li', 'strong', 'em', 'b', 'i', 'h2', 'h3', 'h4', 'blockquote'];

    /**
     * @return array<int, array{id:int, type:string, heading:string, html:string}>
     */
    public static function split(string $html): array
    {
        $tag = preg_match('/<h2[\s>]/i', $html) ? 'h2' : 'h3';
        preg_match_all('/<'.$tag.'[\s>]/i', $html, $matches, PREG_OFFSET_CAPTURE);

        $cuts = [0];
        foreach ($matches[0] as [, $offset]) {
            // در ویرایشگر بلوکی، نشانه‌ی <!-- wp:heading --> قبل از تیتر هم جزو همان بخش است
            if (preg_match('/<!--\s*wp:heading\b[^>]*-->\s*$/', substr($html, 0, $offset), $comment, PREG_OFFSET_CAPTURE)) {
                $offset = $comment[0][1];
            }
            $cuts[] = $offset;
        }

        $cuts = array_values(array_unique($cuts));
        sort($cuts);
        $cuts[] = strlen($html);

        $sections = [];
        for ($i = 0; $i < count($cuts) - 1; $i++) {
            $part = substr($html, $cuts[$i], $cuts[$i + 1] - $cuts[$i]);

            if ($part === '') {
                continue;
            }

            $heading = preg_match('/^\s*(?:<!--\s*wp:heading\b[^>]*-->\s*)?<'.$tag.'\b[^>]*>(.*?)<\/'.$tag.'>/is', $part, $h)
                ? trim(html_entity_decode(strip_tags($h[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8'))
                : '';
            $id = count($sections);

            $sections[] = [
                'id' => $id,
                'type' => self::sectionType($id, $heading),
                'heading' => $heading !== '' ? $heading : ($id === 0 ? 'مقدمه' : 'بخش '.($id + 1)),
                'html' => $part,
            ];
        }

        return $sections;
    }

    /**
     * سالِ متن تیترِ اول بخش (همان تیتری که بخش با آن شروع می‌شود) عوض می‌شود؛ تگ و attributeها دست نمی‌خورند.
     *
     * @param  array<string, string>  $pairs  خروجی StaleYears::pairs
     */
    public static function retitle(string $sectionHtml, array $pairs): string
    {
        return (string) preg_replace_callback(
            '/<(h[1-4])\b[^>]*>[\s\S]*?<\/\1\s*>/i',
            fn (array $m) => (string) preg_replace_callback('/>([^<]+)/', fn (array $t) => '>'.StaleYears::apply($t[1], $pairs), $m[0]),
            $sectionHtml,
            1,
        );
    }

    /**
     * FAQPage از بخش پرسش‌های متداول (تیتر H2) و سؤال‌های h3/h4 زیر آن؛ null اگر پرسشی نیست یا پست از قبل
     * اسکیمای FAQ دارد (بلوک FAQ رنک‌مث/یوست)، چون دو FAQPage روی یک صفحه با هم تداخل دارند.
     * shortcut: سؤالی که با <p><strong> نوشته شده (نه تیتر) خوانده نمی‌شود؛ اگر رایج شد اضافه شود.
     */
    public static function faqSchema(string $html): ?array
    {
        if (preg_match('/wp:(?:rank-math|yoast)\/faq-block|FAQPage/i', $html)
            || ! preg_match('/<h2\b[^>]*>(?:(?!<\/h2).)*?'.ContentAudit::FAQ_HEADING.'(?:(?!<\/h2).)*<\/h2\s*>/isu', $html, $m, PREG_OFFSET_CAPTURE)) {
            return null;
        }

        $rest = preg_split('/<h2[\s>]/i', substr($html, $m[0][1] + strlen($m[0][0])))[0];
        preg_match_all('/<(h[34])\b[^>]*>(.*?)<\/\1\s*>(.*?)(?=<h[34][\s>]|\z)/is', $rest, $pairs, PREG_SET_ORDER);

        $items = [];
        foreach ($pairs as [, , $question, $answer]) {
            [$question, $answer] = [ContentAudit::plainText($question, RefreshBlocks::HTML), ContentAudit::plainText($answer, RefreshBlocks::HTML)];

            if ($question === '' || mb_strlen($answer) < 20 || isset($items[$question])) {
                continue;
            }

            $items[$question] = ['@type' => 'Question', 'name' => $question, 'acceptedAnswer' => ['@type' => 'Answer', 'text' => $answer]];
        }

        return $items === [] ? null : ['@context' => 'https://schema.org', '@type' => 'FAQPage', 'mainEntity' => array_slice(array_values($items), 0, 10)];
    }

    /**
     * تگ‌های img یکتای متن که alt ندارند یا alt خالی دارند (تصویر data: و ردیاب‌ها نه).
     *
     * @return array<int, array{tag:string, src:string, file:string}>
     */
    public static function imagesWithoutAlt(string $html): array
    {
        preg_match_all('/<img\b[^>]*>/i', $html, $m);
        $images = [];

        foreach (array_unique($m[0]) as $tag) {
            $src = SeoAuditFixService::attribute($tag, 'src') ?? SeoAuditFixService::attribute($tag, 'data-src');
            $alt = SeoAuditFixService::attribute($tag, 'alt');

            if ($src !== null && ! str_starts_with($src, 'data:') && ($alt === null || trim($alt) === '')) {
                $images[] = ['tag' => $tag, 'src' => $src, 'file' => rawurldecode(basename((string) parse_url($src, PHP_URL_PATH)))];
            }
        }

        return $images;
    }

    /**
     * جدولی که قالب برایش اسکرول افقی ندارد، در موبایل از صفحه بیرون می‌زند: داخل div با overflow-x:auto می‌رود.
     * جدول بلوک گوتنبرگ (figure.wp-block-table) و جدولی که از قبل در قاب اسکرول است دست نمی‌خورد.
     */
    public static function scrollableTables(string $html): string
    {
        return (string) preg_replace_callback('/<table\b[\s\S]*?<\/table\s*>/i', function (array $m) use ($html) {
            $before = substr($html, max(0, $m[0][1] - 400), min(400, $m[0][1]));

            return preg_match('/<(?:figure|div)\b[^>]*(?:wp-block-table|overflow)[^>]*>\s*$/i', $before)
                ? $m[0][0]
                : '<div style="overflow-x:auto">'.$m[0][0].'</div>';
        }, $html, -1, $count, PREG_OFFSET_CAPTURE);
    }

    /** H1 داخل متن H2 می‌شود (عنوان مقاله H1 صفحه است)؛ نشانه‌ی تیتر گوتنبرگ هم سطح ۲ می‌گیرد. */
    public static function demoteH1(string $html): string
    {
        $html = (string) preg_replace('/(<!--\s*wp:heading\s*\{[^}]*"level"\s*:\s*)1\b/', '${1}2', $html);

        return (string) preg_replace('/<(\/?)h1(?=[\s>])/i', '<$1h2', $html);
    }

    /**
     * پرسش‌های متداولِ متن تازه (تیتر H2 پرسش‌ها + جفت‌های H3/جواب) آکاردئون یوتیکس می‌شوند. H2 و H3 سر جایشان
     * می‌مانند تا اسکیمای FAQ و بررسی سئو مثل قبل پیدایشان کنند؛ بدون خط جدید، تا wpautop چیزی داخلش نگذارد.
     */
    public static function sevofFaq(string $html): string
    {
        if (str_contains($html, 'sevof-faq')
            || ! preg_match('/<h2\b[^>]*>(?:(?!<\/h2).)*?'.ContentAudit::FAQ_HEADING.'(?:(?!<\/h2).)*<\/h2\s*>/isu', $html, $m, PREG_OFFSET_CAPTURE)) {
            return $html;
        }

        $start = $m[0][1] + strlen($m[0][0]);
        $rest = substr($html, $start);
        $end = preg_match('/<h2[\s>]/i', $rest, $next, PREG_OFFSET_CAPTURE) ? $next[0][1] : strlen($rest);
        $faq = substr($rest, 0, $end);

        if (preg_match_all('/<h3\b[^>]*>(.*?)<\/h3\s*>(.*?)(?=<h3[\s>]|\z)/is', $faq, $pairs, PREG_SET_ORDER | PREG_OFFSET_CAPTURE) < 2) {
            return $html;
        }

        $items = implode('', array_map(
            fn (array $p) => '<details class="sevof-faq-item"><summary class="sevof-faq-question"><h3>'.trim($p[1][0]).'</h3></summary>'
                .'<div class="sevof-faq-answer">'.trim((string) preg_replace('/\s*\n\s*/', ' ', $p[2][0])).'</div></details>',
            $pairs,
        ));
        $trailing = preg_match('/\s*$/', $faq, $space) ? $space[0] : '';

        return substr($html, 0, $start).substr($faq, 0, $pairs[0][0][1]).'<div class="sevof-faq">'.$items.'</div>'.$trailing.substr($rest, $end);
    }

    /** @param  array<int, string>  $sectionsHtml  به ترتیب */
    public static function join(array $sectionsHtml): string
    {
        return implode('', $sectionsHtml);
    }

    /**
     * @return array{0: string, 1: array<string, string>} [HTML نشانه‌گذاری‌شده، نشانه => متن اصلی]
     */
    public static function mask(string $html): array
    {
        $map = [];
        $n = 0;
        $keep = function (array $m) use (&$map, &$n) {
            $token = '{{KEEP_'.(++$n).'}}';
            $map[$token] = $m[0];

            return $token;
        };

        $html = (string) preg_replace_callback('/<!--[\s\S]*?-->/', $keep, $html);
        $html = (string) preg_replace_callback('/<(script|style|iframe|video|audio|figure|table|pre|code|form|svg|object|noscript|h1|h2|button|select|textarea)\b[\s\S]*?<\/\1\s*>/i', $keep, $html);
        $html = (string) preg_replace_callback('/<(img|embed|source|input|hr|picture)\b[^>]*>/i', $keep, $html);
        $html = (string) preg_replace_callback('/\[\/?[A-Za-z][\w-]*(?:\s[^\]]*)?\]/u', $keep, $html);

        $a = 0;
        $html = (string) preg_replace_callback('/<a\b[^>]*>/i', function (array $m) use (&$map, &$a) {
            $token = '{{A_'.(++$a).'}}';
            $map[$token] = $m[0];

            return $token;
        }, $html);

        return [$html, $map];
    }

    /** نشانه‌ها به متن اصلی برمی‌گردند (چند دور، چون یک بلوک ممکن است نشانه‌ی دیگری را در خود داشته باشد). */
    public static function restore(string $html, array $map): string
    {
        for ($i = 0; $i < 5 && str_contains($html, '{{'); $i++) {
            $next = strtr($html, $map);

            if ($next === $html) {
                break;
            }
            $html = $next;
        }

        return $html;
    }

    /** متن ساده‌ی یک بخش نشانه‌گذاری‌شده (برای برنامه‌ریزی و سنجش طول). */
    public static function text(string $masked): string
    {
        $text = (string) preg_replace('/\{\{(?:KEEP|A)_\d+\}\}/', ' ', $masked);
        $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }

    /**
     * ایرادهای خروجی AI نسبت به ورودی نشانه‌گذاری‌شده؛ آرایه‌ی خالی یعنی خروجی امن است.
     *
     * @return array<int, string>
     */
    public static function problems(string $maskedInput, string $output): array
    {
        $problems = [];

        // تصویر، جدول، شورت‌کد و... : همه، هر کدام یک بار، به همان ترتیب
        if (self::tokens($maskedInput, 'KEEP') !== self::tokens($output, 'KEEP')) {
            $problems[] = 'protected_blocks_changed';
        }

        // لینک‌ها: همه باقی بمانند (ترتیبشان می‌تواند با جمله‌بندی تازه عوض شود)
        $inLinks = self::tokens($maskedInput, 'A');
        $outLinks = self::tokens($output, 'A');
        sort($inLinks);
        sort($outLinks);
        if ($inLinks !== $outLinks || substr_count(strtolower($output), '</a>') !== substr_count(strtolower($maskedInput), '</a>')) {
            $problems[] = 'links_changed';
        }

        return [...$problems, ...self::unsafe($output)];
    }

    /**
     * تگ یا ویژگی خطرناک و تگ متنیِ جفت‌نشده در HTML تازه‌ای که AI نوشته.
     *
     * @return array<int, string>
     */
    public static function unsafe(string $html): array
    {
        $problems = [];

        if (preg_match('/<\s*('.self::FORBIDDEN_TAGS.')\b/i', $html)) {
            $problems[] = 'forbidden_tag';
        }

        if (preg_match('/\son[a-z]+\s*=|javascript\s*:|\sstyle\s*=/i', $html)) {
            $problems[] = 'forbidden_attribute';
        }

        foreach (self::BALANCED_TAGS as $tag) {
            if (preg_match_all('/<'.$tag.'(?:\s[^>]*)?>/i', $html) !== preg_match_all('/<\/'.$tag.'\s*>/i', $html)) {
                $problems[] = "unbalanced_{$tag}";
            }
        }

        return $problems;
    }

    /** تگ‌های متنی که استایل/کلاس خود مقاله (justify، فونت، کلاس گوتنبرگ) روی آن‌ها نشسته است. */
    protected const STYLED_TAGS = ['p', 'h3', 'h4', 'ul', 'ol', 'li', 'blockquote'];

    /**
     * متن تازه‌ی AI بی‌ویژگی می‌شود (span باز می‌شود، attributeهای تگ‌های متنی حذف)؛ استایل فقط از خود مقاله
     * با inheritStyles برمی‌گردد، نه از AI.
     */
    public static function bare(string $html): string
    {
        $html = (string) preg_replace('/<\/?span\b[^>]*>/i', '', $html);

        return (string) preg_replace('/<(p|h2|h3|h4|ul|ol|li|blockquote|strong|em|b|i)\s[^>]*>/i', '<$1>', $html);
    }

    /**
     * رایج‌ترین attributeهای هر تگ متنی در HTML اصلی (کلید فقط برای تگی که در متن هست؛ '' یعنی بی‌استایل)،
     * و span استایل‌داری که بیشتر پاراگراف‌ها با آن شروع می‌شوند (متن کپی‌شده از ورد).
     *
     * @return array<string, string>
     */
    public static function styles(string $html): array
    {
        $styles = [];

        foreach (self::STYLED_TAGS as $tag) {
            if (preg_match_all('/<'.$tag.'(\s[^>]*)?>/i', $html, $m)) {
                $styles[$tag] = self::dominant($m[1]);
            }
        }

        if (isset($styles['p'])) {
            $paragraphs = preg_match_all('/<p(?:\s[^>]*)?>/i', $html);
            $spans = preg_match_all('/<p(?:\s[^>]*)?>\s*<span(\s[^>]*)>/i', $html, $s);
            $styles['span'] = $spans * 2 >= $paragraphs ? self::dominant($s[1]) : '';
        }

        return $styles;
    }

    /** تگ‌های بی‌ویژگیِ متن تازه همان استایل مقاله را می‌گیرند تا با بقیه‌ی پست یکدست باشد. */
    public static function inheritStyles(string $html, array $styles): string
    {
        foreach (self::STYLED_TAGS as $tag) {
            if (($styles[$tag] ?? '') !== '') {
                $html = (string) preg_replace_callback('/<'.$tag.'>/i', fn () => '<'.$tag.' '.$styles[$tag].'>', $html);
            }
        }

        if (($styles['span'] ?? '') !== '') {
            $html = (string) preg_replace_callback('/(<p\b[^>]*>)(.*?)(<\/p>)/is', fn ($m) => $m[1].'<span '.$styles['span'].'>'.$m[2].'</span>'.$m[3], $html);
        }

        return $html;
    }

    /** @param  array<int, string>  $attrs */
    protected static function dominant(array $attrs): string
    {
        $counts = array_count_values(array_map(fn ($a) => trim((string) $a), $attrs));
        arsort($counts);
        $top = (string) array_key_first($counts);

        // id تکراری یا رویداد/اسکریپت هیچ‌وقت کپی نمی‌شود
        return preg_match('/\son[a-z]+\s*=|javascript\s*:|\sid\s*=/i', ' '.$top) ? '' : $top;
    }

    /** @return array<int, string> */
    protected static function tokens(string $html, string $kind): array
    {
        preg_match_all('/\{\{'.$kind.'_\d+\}\}/', $html, $m);

        return $m[0];
    }

    protected static function sectionType(int $id, string $heading): string
    {
        if ($id === 0 && $heading === '') {
            return 'introduction';
        }

        if (preg_match('/سوال|سؤال|پرسش|FAQ/iu', $heading)) {
            return 'faq';
        }

        if (preg_match('/جمع[\s‌]?بندی|نتیجه[\s‌]?گیری|سخن پایانی|کلام آخر/u', $heading)) {
            return 'conclusion';
        }

        return 'section';
    }
}
