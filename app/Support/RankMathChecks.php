<?php

namespace App\Support;

use App\Services\SearchConsoleInsightsService;

/**
 * اصلاح فنی کوچکی که Rank Math/Yoast می‌خواهند: کلمه‌ی کلیدی در alt تصویر.
 * (نمره‌ی سئوی مقاله حذف شد: عددی بود که هوش مصنوعی به نوشته‌ی خودش می‌داد و با نتیجه‌ی واقعی گوگل ربطی نداشت.)
 */
final class RankMathChecks
{
    /** Rank Math کلمه کلیدی را در alt تصویر می‌خواهد؛ alt بدون آن، با کلمه کلیدی شروع می‌شود. */
    public static function altWithKeyword(?string $alt, ?string $keyword): ?string
    {
        $alt = trim((string) $alt);
        $keyword = trim((string) $keyword);

        if ($keyword === '' || str_contains(self::norm($alt), self::norm($keyword))) {
            return $alt === '' ? null : $alt;
        }

        return $alt === '' ? $keyword : mb_substr($keyword.' - '.$alt, 0, 250);
    }

    private static function norm(string $text): string
    {
        return SearchConsoleInsightsService::normalizeText(html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }
}
