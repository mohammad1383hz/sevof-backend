<?php

namespace Tests\Unit;

use App\Services\Taxonomy\CategorySeoContentGenerator;
use ReflectionMethod;
use Tests\TestCase;

/**
 * کنترل کیفیتِ خروجی AI برای متن دسته‌بندی: پاک‌سازی HTML، سقف طول،
 * لینک‌شدن زیردسته و محصول، و تشخیص کوئری پوشش‌داده‌نشده. بدون دیتابیس و بدون فراخوانی AI.
 */
class CategorySeoContentTest extends TestCase
{
    private function validate(array $out, array $snapshot, array $fields): array
    {
        $generator = app(CategorySeoContentGenerator::class);
        $method = new ReflectionMethod($generator, 'validate');

        return $method->invoke($generator, $out, $snapshot, $fields);
    }

    public function test_it_cleans_html_limits_length_and_links_internal_pages(): void
    {
        $snapshot = [
            'name' => 'مایکروویو',
            'children' => [['name' => 'مایکروویو توکار', 'url' => 'https://x.ir/cat/tookar/']],
            'products' => [['name' => 'مایکروویو سامسونگ MG23', 'url' => 'https://x.ir/p/mg23/']],
            'queries' => [
                ['query' => 'قیمت مایکروویو', 'impressions' => 500],
                ['query' => 'خرید یخچال ساید', 'impressions' => 40],
            ],
        ];

        $result = $this->validate([
            'intro' => '  انواع <b>مایکروویو</b>   با قیمت روز.  ',
            'description' => '<h1>مایکروویو</h1><p onclick="x()">قیمت مایکروویو و انواع آن. مایکروویو توکار مناسب آشپزخانه است.</p>'
                .'<script>bad()</script><p>مایکروویو سامسونگ MG23 یکی از پرفروش‌هاست.</p>',
            'faq' => [['question' => 'تفاوت توکار و رومیزی؟', 'answer' => 'توکار داخل کابینت نصب می‌شود و رومیزی روی میز قرار می‌گیرد.']],
            'seo_title' => 'قیمت مایکروویو و خرید انواع مایکروویو توکار و رومیزی با گارانتی اصلی از فروشگاه',
            'meta_description' => 'خرید مایکروویو با قیمت روز',
            'focus_keyword' => '#قیمت مایکروویو',
            'ignored_queries' => ['خرید یخچال ساید'],
        ], $snapshot, ['intro', 'description', 'faq', 'seo_title', 'meta_description', 'focus_keyword']);

        $this->assertStringNotContainsString('<script', $result['description']);
        $this->assertStringNotContainsString('onclick', $result['description']);
        $this->assertStringNotContainsString('<h1', $result['description']);
        $this->assertStringContainsString('href="https://x.ir/cat/tookar/"', $result['description']);
        $this->assertStringContainsString('href="https://x.ir/p/mg23/"', $result['description']);
        $this->assertSame('انواع مایکروویو با قیمت روز.', $result['intro']);
        $this->assertSame('قیمت مایکروویو', $result['focus_keyword']);
        $this->assertLessThanOrEqual(60, mb_strlen($result['seo_title']));
        $this->assertCount(1, $result['faq']);

        // کوئری بی‌ربط در متن پوشش داده نشده و باید به کاربر گزارش شود
        $this->assertSame(['خرید یخچال ساید'], $result['uncovered_queries']);
    }

    public function test_it_rejects_an_empty_description(): void
    {
        $this->expectExceptionMessage('The model output is incomplete: description');

        $this->validate(['description' => '<p>  </p>'], ['name' => 'تست'], ['description']);
    }
}
