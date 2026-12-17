<?php

namespace App\Support;

/**
 * عوض کردن فقط عدد سالِ قدیمی در عنوان مقاله و تیترها (مثل «... 1404» ← «... 1405»).
 * AI متن تازه را پیشنهاد می‌دهد، ولی چیزی که منتشر می‌شود همان متن اصلی است که فقط سال‌هایش عوض شده،
 * پس هیچ کلمه‌ی دیگری از تیتر تغییر نمی‌کند.
 */
final class StaleYears
{
    private const YEAR = '/(?<![0-9۰-۹٠-٩])(?:1[34][0-9]{2}|20[0-9]{2}|۱[۳۴][۰-۹]{2}|۲۰[۰-۹]{2}|١[٣٤][٠-٩]{2}|٢٠[٠-٩]{2})(?![0-9۰-۹٠-٩])/u';

    private const PERSIAN = ['۰', '۱', '۲', '۳', '۴', '۵', '۶', '۷', '۸', '۹'];

    private const ARABIC = ['٠', '١', '٢', '٣', '٤', '٥', '٦', '٧', '٨', '٩'];

    /**
     * سال قدیمی => سال جاری (با همان نوع رقم متن اصلی)، فقط وقتی $to همان $from است که تنها سال‌هایش
     * به سال جاری همان تقویم رسیده؛ وگرنه null.
     *
     * @return array<string, string>|null
     */
    public static function pairs(string $from, string $to, ?array $today = null): ?array
    {
        $today ??= ContentAudit::today();
        preg_match_all(self::YEAR, $from, $old);
        preg_match_all(self::YEAR, $to, $new);

        if ($old[0] === [] || count($old[0]) !== count($new[0])
            || self::key((string) preg_replace(self::YEAR, '#', $from)) !== self::key((string) preg_replace(self::YEAR, '#', $to))) {
            return null;
        }

        $pairs = [];
        foreach ($old[0] as $i => $token) {
            $before = (int) self::latin($token);
            $after = (int) self::latin($new[0][$i]);

            if ($before === $after) {
                continue;
            }

            $current = $before < 1900 ? (int) $today['jalali_year'] : (int) $today['gregorian_year'];

            if ($after !== $current || $before > $after || ($before < 1900) !== ($after < 1900)) {
                return null;
            }

            $pairs[$token] = self::digitsLike($token, $after);
        }

        return $pairs ?: null;
    }

    /** @param  array<string, string>  $pairs */
    public static function apply(string $text, array $pairs): string
    {
        return (string) preg_replace_callback(self::YEAR, fn (array $m) => $pairs[$m[0]] ?? $m[0], $text);
    }

    /** برای پیدا کردن تیتری که AI گفته: بدون «(section)» آخر خط، فاصله‌ی مجازی و فاصله‌ی اضافه، با رقم لاتین. */
    public static function key(string $text): string
    {
        $text = (string) preg_replace('/\s*\((?:introduction|section|faq|conclusion)\)\s*$/i', '', $text);
        $text = (string) preg_replace('/[\s\x{200C}]+/u', ' ', $text);

        return self::latin(trim($text));
    }

    private static function latin(string $text): string
    {
        return strtr($text, array_flip(self::PERSIAN) + array_flip(self::ARABIC));
    }

    private static function digitsLike(string $token, int $year): string
    {
        $digits = (string) $year;

        if (preg_match('/[۰-۹]/u', $token)) {
            return strtr($digits, self::PERSIAN);
        }

        return preg_match('/[٠-٩]/u', $token) ? strtr($digits, self::ARABIC) : $digits;
    }
}
