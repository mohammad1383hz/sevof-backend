<?php

namespace App\Services\Taxonomy;

use App\Models\User;
use App\Services\AI\Concerns\UsesGapgptApiKey;
use App\Services\Products\PageProduct\ProductContentSanitizer;
use App\Services\TokenUsageService;
use App\Support\ContentLanguage;
use App\Support\PersianWritingSkill;
use Illuminate\Support\Str;

/**
 * نوشتن متن سئوی صفحه‌ی دسته‌بندی / برند با یک فراخوانی AI + کنترل کیفیت با کد.
 *
 * ورودی: اطلاعات خود ترم (نام، والد، زیردسته‌ها، نمونه محصولات، متن فعلی، سئوی فعلی)
 * و کوئری‌های سرچ کنسولِ انتخاب‌شده‌ی همان صفحه.
 * خروجی: intro (بالای صفحه)، description (متن کامل زیر محصولات)، faq، seo_title، meta_description، focus_keyword.
 */
class CategorySeoContentGenerator
{
    use UsesGapgptApiKey;

    private const SYSTEM = <<<'TXT'
تو سئوکار و نویسنده‌ی صفحه‌های دسته‌بندی فروشگاه اینترنتی هستی. فقط یک JSON معتبر برگردان.

این متن برای «صفحه‌ی دسته‌بندی/برند» نوشته می‌شود، نه برای یک محصول و نه مقاله‌ی وبلاگی:
- کاربر این صفحه در حال انتخاب و خرید است؛ متن باید به انتخاب کمک کند: انواع و تفاوت‌ها، معیارهای انتخاب، محدوده‌ی قیمت (فقط اگر در ورودی آمده)، نکات خرید و نگهداری.
- داستان‌سرایی، تاریخچه‌ی بی‌فایده و تعریف‌های کلی («بهترین کیفیت»، «متنوع‌ترین») ننویس.
- عدد، مشخصه‌ی فنی، قیمت، گارانتی و اصالت را از خودت نساز. فقط چیزی بنویس که از ورودی معلوم است یا از درستی‌اش مطمئنی. اگر مطمئن نیستی، آن را ننویس و در needs_seller_input بیاور.

قوانین فیلدها:
- intro: یک یا دو جمله (حداکثر ۳۵۰ کاراکتر) که بالای صفحه و بالای محصولات نمایش داده می‌شود: دقیقاً بگوید کاربر در این صفحه چه چیزی پیدا می‌کند. کلمه‌ی کلیدی اصلی به‌صورت طبیعی در همین جمله‌ی اول بیاید.
- description: متن کامل سئو که پایین صفحه (زیر فهرست محصولات) نمایش داده می‌شود. دست‌کم ۴۰۰ کلمه، با HTML ساده (p, h2, h3, ul, ol, li, strong) و چند بخش با h2/h3 — مثلاً انواع و دسته‌های این محصول، معیارهای انتخاب، راهنمای خرید، نکات نگهداری یا پرکاربردترین مدل‌ها. تیتر h1 ننویس (عنوان صفحه خودش h1 دارد).
- اگر child_terms داده شده، نام دقیق چند تا از مهم‌ترین زیردسته‌ها/برندها را عیناً داخل پاراگراف‌های description بیاور (در تیتر نه). سیستم خودش آن نام‌ها را به صفحه‌شان لینک می‌کند؛ خودت تگ a یا لینک ننویس.
- اگر products داده شده، می‌توانی نام دقیق چند محصول شاخص را هم در متن بیاوری (همان قاعده‌ی لینک: فقط نام، بدون تگ a). نام محصولی که در ورودی نیست را نساز.
- faq: ۳ تا ۵ پرسش و پاسخ که خریدارِ همین دسته واقعاً می‌پرسد (تفاوت انواع، چطور انتخاب کنم، چه چیزی مناسب چه کاربردی است). پاسخ ۲ تا ۴ جمله، متن ساده بدون HTML، مخصوص همین دسته. درباره‌ی قیمت دقیق، موجودی، تخفیف، ارسال و گارانتی سوال نساز.
- seo_title: حداکثر ۶۰ کاراکتر، با کلمه‌ی کلیدی اصلی در ابتدا. اگر کوئری‌های سرچ کنسول داده شده، از عبارت واقعی کاربر استفاده کن (مثلاً «خرید» یا «قیمت» اگر در کوئری‌ها هست). نام فروشگاه را خودت اضافه نکن.
- meta_description: حداکثر ۱۵۵ کاراکتر، یک جمله‌ی دعوت‌کننده با کلمه‌ی کلیدی و یک مزیت واقعی (تنوع، قیمت، مشاوره) — چیزی که از ورودی معلوم است.
- focus_keyword: عبارت ۲ تا ۴ کلمه‌ای که کاربر برای رسیدن به همین صفحه جست‌وجو می‌کند. اگر search_queries داده شده، پرنمایش‌ترین کوئریِ مرتبط را مبنا بگیر، نه حدس خودت.

قوانین سرچ کنسول:
- search_queries جست‌وجوهای واقعی‌ای است که گوگل همین صفحه را برایشان نشان داده (impressions = تعداد نمایش، position = میانگین رتبه).
- هر کوئریِ داده‌شده باید در متن پوشش داده شود: عبارت یا شکل طبیعی آن در intro، تیترها یا پاراگراف‌های description بیاید. کوئری‌های مهم‌تر (نمایش بیشتر، رتبه‌ی بدتر از ۵) را در تیتر یا پاراگراف اول پوشش بده.
- کوئری‌ها را پشت سر هم و به‌صورت لیست یا کلیدواژه‌ی چپانده‌شده نیاور؛ داخل جمله‌ی روان بیاید.
- کوئری‌ای که ربطی به این دسته ندارد را نادیده بگیر و در ignored_queries بنویس.

ساختار خروجی (فقط کلیدهای خواسته‌شده در fields_to_fill):
{
  "intro": "...",
  "description": "<h2>...</h2><p>...</p>",
  "faq": [{"question": "...", "answer": "..."}],
  "seo_title": "...",
  "meta_description": "...",
  "focus_keyword": "...",
  "ignored_queries": ["..."],
  "needs_seller_input": ["..."]
}
TXT;

    public function __construct(protected TokenUsageService $usage) {}

    /**
     * @param  array<string, mixed>  $snapshot
     * @param  list<string>  $fields
     * @return array<string, mixed>
     */
    public function generate(array $snapshot, array $fields, User $user, string $language = ContentLanguage::DEFAULT): array
    {
        $filled = static fn ($v) => $v !== [] && $v !== null && $v !== '';

        $input = array_filter([
            'term' => array_filter([
                'name' => $snapshot['name'] ?? null,
                'type' => $snapshot['label'] ?? null,
                'parent' => $snapshot['parent'] ?? null,
                'items_count' => $snapshot['items_count'] ?? null,
            ], $filled),
            'child_terms' => array_map(fn ($c) => $c['name'], array_slice($snapshot['children'] ?? [], 0, 25)),
            'products' => array_map(
                fn ($p) => array_filter(['name' => $p['name'], 'price' => $p['price'] ?? null], $filled),
                array_slice($snapshot['products'] ?? [], 0, 20),
            ),
            'current' => array_filter([
                'description' => Str::limit(ProductContentSanitizer::plainLine((string) ($snapshot['description'] ?? '')), 2000, ''),
                'seo_title' => $snapshot['meta_title'] ?? null,
                'meta_description' => $snapshot['meta_description'] ?? null,
                'focus_keyword' => $snapshot['focus_keyword'] ?? null,
            ], $filled),
            'search_queries' => array_slice($snapshot['queries'] ?? [], 0, 25),
            'site' => array_filter(['name' => $snapshot['site_name'] ?? null], $filled),
            'seller_instructions' => $snapshot['custom_prompt'] ?? null,
            'fields_to_fill' => $fields,
        ], $filled);

        $model = (string) config('category_seo.ai.model');

        $response = $this->callGapgptChat([
            'model' => $model,
            'max_tokens' => (int) config('category_seo.ai.max_tokens', 5000),
            'response_format' => ['type' => 'json_object'],
            'messages' => [
                ['role' => 'system', 'content' => ContentLanguage::isPersian($language)
                    ? self::SYSTEM."\n\n".PersianWritingSkill::compact()
                    : ContentLanguage::localize(self::SYSTEM, $language)],
                ['role' => 'user', 'content' => json_encode($input, JSON_UNESCAPED_UNICODE)],
            ],
        ], 150);

        if (! $response->successful()) {
            throw new \RuntimeException((string) ($response->json('error.message') ?? 'AI service error.'));
        }

        $this->usage->recordUsageFromResponse(
            $user,
            'category_seo_generate',
            (array) $response->json('usage'),
            $model,
            ['term_id' => $snapshot['id'] ?? null],
        );

        if ($response->json('choices.0.finish_reason') === 'length') {
            throw new \RuntimeException('The AI output was cut off (too long). Please try again.');
        }

        $raw = trim((string) preg_replace('/^```(?:json)?\s*|\s*```$/u', '', trim((string) $response->json('choices.0.message.content'))));
        $out = json_decode($raw, true);

        if (! is_array($out)) {
            throw new \RuntimeException('The AI output was not valid JSON.');
        }

        return $this->validate($out, $snapshot, $fields);
    }

    /**
     * کنترل کیفیت با کد: پاک‌سازی HTML، سقف طول، و لینک‌کردن نام زیردسته‌ها و محصولات
     * (AI خودش لینک نمی‌نویسد تا آدرس جعلی نسازد).
     *
     * @return array<string, mixed>
     */
    protected function validate(array $out, array $snapshot, array $fields): array
    {
        $result = [];

        if (in_array('intro', $fields, true)) {
            $intro = ProductContentSanitizer::plainLine((string) ($out['intro'] ?? ''));

            if ($intro === '') {
                throw new \RuntimeException('The model output is incomplete: intro');
            }

            $result['intro'] = ProductContentSanitizer::limitAtWord($intro, (int) config('category_seo.limits.intro', 350));
        }

        if (in_array('description', $fields, true)) {
            $html = ProductContentSanitizer::html((string) ($out['description'] ?? ''));

            if (ProductContentSanitizer::plainLine($html) === '') {
                throw new \RuntimeException('The model output is incomplete: description');
            }

            // h1 احتمالی مدل به h2 تبدیل می‌شود (عنوان صفحه خودش h1 است)
            $html = (string) preg_replace('#</?h1\b[^>]*>#i', '', $html);

            $result['description'] = $this->withInternalLinks($html, $snapshot);
        }

        if (in_array('faq', $fields, true)) {
            $faq = ProductContentSanitizer::faq((array) ($out['faq'] ?? []), (int) config('category_seo.limits.faq_max', 5));

            if ($faq !== []) {
                $result['faq'] = $faq;
            }
        }

        foreach (['seo_title' => 60, 'meta_description' => 155] as $field => $default) {
            if (! in_array($field, $fields, true)) {
                continue;
            }

            $value = ProductContentSanitizer::limitAtWord(
                ProductContentSanitizer::plainLine((string) ($out[$field] ?? '')),
                (int) config('category_seo.limits.'.$field, $default),
            );

            if ($value === '') {
                throw new \RuntimeException('The model output is incomplete: '.$field);
            }

            $result[$field] = $value;
        }

        if (in_array('focus_keyword', $fields, true)) {
            $keyword = ProductContentSanitizer::plainLine(str_replace('#', '', (string) ($out['focus_keyword'] ?? '')));
            $words = preg_split('/\s+/u', $keyword, -1, PREG_SPLIT_NO_EMPTY) ?: [];

            if ($words === []) {
                throw new \RuntimeException('The model output is incomplete: focus_keyword');
            }

            $result['focus_keyword'] = implode(' ', array_slice($words, 0, 6));
        }

        $result['ignored_queries'] = array_values(array_filter(array_map(
            fn ($q) => ProductContentSanitizer::plainLine((string) $q),
            array_slice((array) ($out['ignored_queries'] ?? []), 0, 25),
        )));

        $result['needs_seller_input'] = array_values(array_filter(array_map(
            fn ($q) => ProductContentSanitizer::plainLine((string) $q),
            array_slice((array) ($out['needs_seller_input'] ?? []), 0, 10),
        )));

        // کوئری‌هایی که در متن تولیدشده اصلاً نیامده‌اند، برای نمایش به کاربر (نه خطا)
        $result['uncovered_queries'] = $this->uncoveredQueries($result, $snapshot);

        return $result;
    }

    /**
     * نام زیردسته‌ها و محصولات را در متن به صفحه‌ی خودشان لینک می‌کند؛ فقط نام‌هایی که مدل
     * واقعاً در متن آورده (جمله‌ی اضافه ساخته نمی‌شود) و هر آدرس حداکثر یک‌بار.
     */
    protected function withInternalLinks(string $html, array $snapshot): string
    {
        $links = array_merge(
            array_slice($snapshot['children'] ?? [], 0, 12),
            array_slice($snapshot['products'] ?? [], 0, 8),
        );

        $max = (int) config('category_seo.limits.internal_links', 8);
        $added = 0;

        foreach ($links as $link) {
            $name = trim((string) ($link['name'] ?? ''));
            $url = (string) ($link['url'] ?? '');

            if ($added >= $max || $name === '' || mb_strlen($name) < 3 || $url === '' || mb_stripos($html, $name) === false) {
                continue;
            }

            $before = $html;
            $html = ProductContentSanitizer::withCategoryLink($html, $name, $url);

            if ($html !== $before) {
                $added++;
            }
        }

        return $html;
    }

    /**
     * کوئری‌هایی که هیچ‌کدام از کلمه‌های مهمشان در متن نیست.
     *
     * @return list<string>
     */
    protected function uncoveredQueries(array $result, array $snapshot): array
    {
        $text = ProductContentSanitizer::plainLine(
            ($result['intro'] ?? '').' '.($result['description'] ?? '').' '.($result['seo_title'] ?? '')
            .' '.collect($result['faq'] ?? [])->map(fn ($f) => $f['question'].' '.$f['answer'])->implode(' ')
        );
        $text = ProductContentSanitizer::latinDigits(mb_strtolower($text));
        $out = [];

        foreach (array_slice($snapshot['queries'] ?? [], 0, 25) as $row) {
            $query = trim((string) ($row['query'] ?? ''));

            if ($query === '') {
                continue;
            }

            $words = array_filter(
                preg_split('/\s+/u', ProductContentSanitizer::latinDigits(mb_strtolower($query)), -1, PREG_SPLIT_NO_EMPTY) ?: [],
                fn ($w) => mb_strlen($w) >= 3,
            );

            // پوشش‌داده‌شده = دست‌کم نصف کلمه‌های معنادار کوئری در متن آمده باشد
            $hits = count(array_filter($words, fn ($w) => str_contains($text, $w)));

            if ($words !== [] && $hits * 2 < count($words)) {
                $out[] = $query;
            }
        }

        return $out;
    }
}
