<?php

namespace App\Services\Image;

use App\Models\AgentSetting;
use App\Models\Article;
use App\Models\SiteProduct;
use App\Support\PersianText;

/**
 * عکس واقعی محصولی از فروشگاه که مقاله درباره‌ی آن است، تا مدل تصویر شیشه و جعبه را مثل نسخه‌ی اصل بکشد
 * (نه یک طرح خیالی با اسم برند). فقط وقتی صاحب سایت روشنش کرده باشد.
 */
class ProductReferenceImages
{
    /** کلمه‌های عمومی که به‌تنهایی محصول را مشخص نمی‌کنند. */
    protected const GENERIC = ['ادکلن', 'عطر', 'ادو', 'تویلت', 'پرفیوم', 'پرفوم', 'اسپری', 'بادی', 'بدن', 'زنانه', 'مردانه', 'اسپرت',
        'قیمت', 'خرید', 'اصل', 'اورجینال', 'بررسی', 'نقد', 'مدل', 'مدلهای', 'حجم', 'میل', 'ml', 'چیست', 'راهنمای', 'بهترین',
        'انواع', 'کدام', 'برای', 'با', 'و', 'از', 'در', 'به', 'که', 'یا', 'های', 'ها', 'eau', 'de', 'parfum', 'toilette', 'edp', 'edt'];

    protected const MIN_SCORE = 2;

    /** @return string[] حداکثر یک آدرس عکس */
    public function forArticle(Article $article): array
    {
        if (! AgentSetting::where('site_id', $article->website_id)->value('image_product_reference')) {
            return [];
        }

        $words = $this->words((string) $article->title);

        // عنوانی با یک کلمه‌ی مشخص‌کننده (مثل «ادکلن فرناندو») همان یک کلمه کافی است
        $minScore = min(self::MIN_SCORE, count($words));

        if ($minScore === 0) {
            return [];
        }

        // shortcut: فقط محصولی که همه‌ی کلمه‌های مشخص‌کننده را دارد، با LIKE روی دو کلمه‌ی اول پیش‌فیلتر می‌شود
        $best = SiteProduct::where('site_id', $article->website_id)
            ->whereNotNull('images')
            ->where(fn ($q) => collect($words)->take(2)->each(fn ($w) => $q->where('name', 'like', '%'.$w.'%')))
            ->limit(200)
            ->get(['id', 'name', 'images'])
            ->map(fn (SiteProduct $p) => [$p, count(array_intersect($words, $this->words((string) $p->name)))])
            ->filter(fn ($x) => $x[1] >= $minScore && ! empty($x[0]->images[0]))
            // بیشترین هم‌پوشانی، و از بین برابرها اسم کوتاه‌تر (محصول اصلی برند، نه نسخه‌ی خاص)
            ->sortBy(fn ($x) => [-$x[1], mb_strlen($x[0]->name)])
            ->first();

        return $best ? [(string) $best[0]->images[0]] : [];
    }

    /** @return string[] */
    protected function words(string $text): array
    {
        $text = mb_strtolower(PersianText::normalize($text));
        $words = preg_split('/[^\p{L}\p{N}]+/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return array_values(array_unique(array_filter($words, fn ($w) => mb_strlen($w) > 1 && ! in_array($w, self::GENERIC, true) && ! is_numeric($w))));
    }
}
