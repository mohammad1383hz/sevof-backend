<?php

namespace App\Support;

/**
 * ویرایش «پاراگرافی» مقاله برای به‌روزرسانی: متن هر بخش (بعد از قفل شدن لینک‌ها و بلوک‌های حساس)
 * به پاراگراف‌های شماره‌دار شکسته می‌شود و AI فقط پاراگراف‌هایی را که باید عوض یا اضافه شوند
 * برمی‌گرداند. پس هزینه‌ی خروجی فقط به اندازه‌ی تغییرات است و بقیه‌ی متن بایت‌به‌بایت همان می‌ماند.
 *
 * دو قالب: markdown (مقاله‌ی یوتیکس، لینک‌ها با LINK_n) و html (پست قدیمی وردپرس، نشانه‌های {{KEEP_n}}/{{A_n}}).
 */
final class RefreshBlocks
{
    public const MARKDOWN = 'markdown';

    public const HTML = 'html';

    public const REPLACE = 'replace';

    public const INSERT_AFTER = 'insert_after';

    /** متن تازه‌ی یک پاراگراف یا بخش کوچک تازه (مثل پرسش‌های متداول) بیشتر از این، یعنی AI به‌جای ویرایش، مقاله‌ی تازه نوشته. */
    public const MAX_NEW_TEXT = 4000;

    /**
     * بخش‌بندی بی‌کم‌وکاست روی خط خالی: اندیس زوج = متن، اندیس فرد = فاصله‌ی بین پاراگراف‌ها.
     *
     * @return array<int, string>
     */
    public static function split(string $masked, string $format = self::MARKDOWN): array
    {
        $parts = preg_split('/(\n[ \t]*\n\s*)/', $masked, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$masked];

        if ($format !== self::HTML) {
            return $parts;
        }

        // HTML بدون خط خالی (کپی از ورد، ویرایشگر کلاسیک): وگرنه کل بخش یک «پاراگراف» غول‌پیکر می‌شود که نه جا می‌شود نه ویرایش
        $out = [];
        foreach ($parts as $i => $part) {
            array_push($out, ...($i % 2 === 1 ? [$part] : self::splitHtml($part)));
        }

        return $out;
    }

    /**
     * شکستن بین تگ‌های بلوکی سطح اول (p، ul، h3 و...)، با همان قرارداد split (زوج = متن، فرد = فاصله).
     * فقط جایی بریده می‌شود که بلافاصله تگ تازه‌ای شروع شود؛ نه قبل از نشانه‌ی قفل‌شده (مثل پایان بلوک گوتنبرگ)
     * تا پاراگراف تازه هیچ‌وقت داخل بلوک گوتنبرگ نیفتد. یک div دورتادور کل متن هم باز می‌شود.
     *
     * @return array<int, string>
     */
    protected static function splitHtml(string $html): array
    {
        preg_match_all('/<(\/?)(p|div|section|article|ul|ol|dl|blockquote|h[1-6])\b[^>]*>/i', $html, $tags, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        $ends = [];
        $depth = 0;

        foreach ($tags as $tag) {
            $depth += $tag[1][0] === '/' ? -1 : 1;

            if ($depth < 0) {
                return [$html]; // HTML ناجور: دست نمی‌زنیم
            }

            if ($depth === 0) {
                $ends[] = $tag[0][1] + strlen($tag[0][0]);
            }
        }

        if (count($ends) === 1 && $ends[0] === strlen(rtrim($html))
            && preg_match('/^\s*<(div|section|article)\b[^>]*>/i', $html, $open)
            && preg_match('/<\/(?:div|section|article)\s*>\s*$/i', $html, $close)) {
            $inner = substr($html, strlen($open[0]), strlen($html) - strlen($open[0]) - strlen($close[0]));

            return ['', $open[0], ...self::splitHtml($inner), $close[0], ''];
        }

        $parts = [];
        $start = 0;

        foreach ($ends as $end) {
            if (! preg_match('/\G\s*(?=<[a-z])/i', $html, $gap, 0, $end)) {
                continue;
            }

            $parts[] = substr($html, $start, $end - $start);
            $parts[] = $gap[0];
            $start = $end + strlen($gap[0]);
        }

        $parts[] = substr($html, $start);

        return $parts;
    }

    /**
     * @param  array<int, string>  $parts  خروجی split
     * @param  array<int, string>  $replace  اندیس قسمت => متن تازه
     * @param  array<int, array<int, string>>  $insertAfter  اندیس قسمت => پاراگراف‌های تازه بعد از آن
     */
    public static function rebuild(array $parts, array $replace, array $insertAfter): string
    {
        $out = '';

        foreach ($parts as $i => $part) {
            // فاصله‌ی قبل و بعد پاراگراف اصلی (مثلاً خط آخر بخش) همان می‌ماند
            preg_match('/^(\s*)(.*?)(\s*)$/su', $part, $m);
            $body = isset($replace[$i]) ? trim($replace[$i]) : $m[2];

            if (! empty($insertAfter[$i])) {
                $body .= "\n\n".implode("\n\n", array_map('trim', $insertAfter[$i]));
            }

            $out .= $m[1].$body.$m[3];
        }

        return $out;
    }

    /** @return array<int, string> نشانه‌های قفل‌شده به همان ترتیبی که در متن آمده‌اند */
    public static function tokens(string $text, string $format): array
    {
        preg_match_all($format === self::HTML ? '/\{\{(?:KEEP|A)_\d+\}\}/' : '/\bLINK_\d+\b/', $text, $m);

        return $m[0];
    }

    /**
     * نشانه‌های قفل‌شده‌ی دور یک پاراگراف HTML (مثل <!-- wp:paragraph --> گوتنبرگ) از متنش جدا می‌شوند تا AI
     * فقط متن را ببیند و کد دوباره دورش بگذارد؛ AI اغلب این‌ها را جا می‌انداخت و کل تغییر (با لینک‌هایش) رد می‌شد.
     *
     * @return array{0: string, 1: string, 2: string} [نشانه‌های قبل، متن، نشانه‌های بعد]
     */
    public static function wrapper(string $block, string $format): array
    {
        if ($format === self::HTML
            && preg_match('/^(\s*(?:\{\{KEEP_\d+\}\}\s*)*)(.*?)((?:\s*\{\{KEEP_\d+\}\})*\s*)$/s', $block, $m)
            && self::text($m[2], $format) !== '') {
            return [$m[1], $m[2], $m[3]];
        }

        return ['', $block, ''];
    }

    /** متن ساده (بدون نشانه و تگ) برای سنجش طول و نمایش. */
    public static function text(string $block, string $format): string
    {
        return $format === self::HTML
            ? PostHtml::text($block)
            : trim((string) preg_replace('/\s+/u', ' ', (string) preg_replace('/\]\(LINK_\d+\)/', ']', $block)));
    }

    /** پاراگرافی که متن دارد (نه فقط تصویر/تیتر قفل‌شده) قابل جایگزینی است. */
    public static function isEditable(string $block, string $format): bool
    {
        return self::text($block, $format) !== '';
    }

    /**
     * ایرادهای متن تازه‌ی یک پاراگراف؛ آرایه‌ی خالی یعنی امن است.
     *
     * @param  string|null  $original  برای replace متن قبلی پاراگراف، برای insert_after null
     * @return array<int, string>
     */
    public static function problems(?string $original, string $new, string $format): array
    {
        $problems = [];
        $newText = self::text($new, $format);

        if ($newText === '') {
            return ['empty'];
        }

        if (mb_strlen($newText) > self::MAX_NEW_TEXT) {
            $problems[] = 'too_long';
        }

        $newTokens = self::tokens($new, $format);

        if ($original === null) {
            // پاراگراف تازه نباید لینک، تصویر یا بلوک قفل‌شده‌ای را جابه‌جا یا تکرار کند
            if ($newTokens !== [] || ($format === self::HTML && stripos($new, '</a>') !== false)) {
                $problems[] = 'tokens_in_new_block';
            }
        } else {
            $oldTokens = self::tokens($original, $format);
            [$oldKeep, $newKeep] = [self::keepTokens($oldTokens), self::keepTokens($newTokens)];
            $oldLinks = array_values(array_diff($oldTokens, $oldKeep));
            $newLinks = array_values(array_diff($newTokens, $newKeep));
            sort($oldLinks);
            sort($newLinks);

            if ($oldKeep !== $newKeep || $oldLinks !== $newLinks) {
                $problems[] = 'tokens_changed';
            }

            if ($format === self::HTML && substr_count(strtolower($new), '</a>') !== substr_count(strtolower($original), '</a>')) {
                $problems[] = 'links_changed';
            }

            // ویرایش یعنی کامل‌تر کردن، نه حذف بخش بزرگی از متن قبلی
            if (mb_strlen($newText) < mb_strlen(self::text($original, $format)) * 0.6) {
                $problems[] = 'too_short';
            }
        }

        if ($format === self::HTML) {
            $problems = [...$problems, ...PostHtml::unsafe($new)];
        } elseif (preg_match('/^\s{0,3}#{1,2}\s/m', $new) || preg_match('/<\s*(script|style|iframe|object|embed|form)\b/i', $new)) {
            $problems[] = 'forbidden_markup';
        }

        return $problems;
    }

    /** @param  array<int, string>  $tokens */
    protected static function keepTokens(array $tokens): array
    {
        return array_values(array_filter($tokens, fn ($t) => str_starts_with($t, '{{KEEP_')));
    }
}
