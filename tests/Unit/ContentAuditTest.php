<?php

namespace Tests\Unit;

use App\Support\ContentAudit;
use App\Support\RefreshBlocks;
use App\Support\RefreshLinks;
use Carbon\Carbon;
use Tests\TestCase;

/** بررسی سئوی مقاله بدون AI: لینک داخلی، سال‌های قدیمی، تازگی؛ و لینک‌های تازه‌ی به‌روزرسانی. */
class ContentAuditTest extends TestCase
{
    public function test_internal_links_are_counted_once_and_files_or_other_sites_are_not(): void
    {
        $html = '<p><a href="https://www.shop.ir/a">الف</a> <a href="/b#x">ب</a> <a href="https://shop.ir/a">تکرار</a>'
            .' <a href="https://other.ir/c">بیرونی</a> <a href="https://shop.ir/wp-content/uploads/x.jpg">عکس</a> <a href="#top">بالا</a></p>';

        $links = ContentAudit::links($html, RefreshBlocks::HTML, 'shop.ir');

        $this->assertSame(['https://www.shop.ir/a', '/b'], $links['internal']);
        $this->assertSame(1, $links['external']);

        $md = ContentAudit::links('[الف](https://shop.ir/a) و [ب](https://other.ir/b)', RefreshBlocks::MARKDOWN, 'shop.ir');
        $this->assertSame(['https://shop.ir/a'], $md['internal']);
    }

    public function test_outdated_years_in_both_calendars_and_persian_digits(): void
    {
        $now = Carbon::parse('2026-11-02');

        $this->assertSame([2024, 1403], ContentAudit::outdatedYears('بهترین گوشی‌های ۱۴۰۳ و سال 2024، تا ۱۴۰۵ و 2026، کد 13450', $now));
        $this->assertSame(1405, ContentAudit::today($now)['jalali_year']);

        // سال میلادی عنوان با سال میلادی جاری مقایسه می‌شود، نه شمسی
        $gregorian = ContentAudit::issues(null, 'Price of a built-in flash tank 2024', null, $now);
        $this->assertSame('outdated_year_title', $gregorian[0]['code']);
        $this->assertStringContainsString('۲۰۲۶', $gregorian[0]['detail']);
    }

    public function test_issues_drive_needs_update(): void
    {
        $now = Carbon::parse('2026-11-02');
        $audit = ['words' => 1600, 'internal_links' => 0, 'headings' => 4, 'outdated_years' => [1402]];

        $issues = ContentAudit::issues($audit, 'راهنمای خرید لپ‌تاپ ۱۴۰۲', $now->copy()->subMonths(20), $now);
        $codes = array_column($issues, 'code');

        $this->assertSame(['outdated_year_title', 'no_internal_links', 'stale'], $codes);
        $this->assertTrue(ContentAudit::needsUpdate($issues));

        // متن خوب و تازه: ایرادی نیست
        $good = ContentAudit::issues(['words' => 1200, 'internal_links' => 4, 'headings' => 5, 'outdated_years' => []], 'راهنمای خرید لپ‌تاپ', $now->copy()->subMonth(), $now);
        $this->assertSame([], $good);
        $this->assertFalse(ContentAudit::needsUpdate($good));

        // یک ایراد متوسط به‌تنهایی «آپدیت لازم» نیست
        $weak = ContentAudit::issues(['words' => 1600, 'internal_links' => 2, 'headings' => 5, 'outdated_years' => []], 'راهنما', null, $now);
        $this->assertSame(['weak_internal_links'], array_column($weak, 'code'));
        $this->assertFalse(ContentAudit::needsUpdate($weak));
    }

    public function test_faq_and_lists_are_detected_and_missing_faq_is_an_issue(): void
    {
        $plain = ContentAudit::audit('<p>'.str_repeat('متن ', 600).'</p><h2>کاربردها</h2><p>متن</p>', RefreshBlocks::HTML, 'shop.ir');
        $this->assertFalse($plain['has_faq']);
        $this->assertSame(0, $plain['lists']);
        $this->assertContains('no_faq', array_column(ContentAudit::issues($plain, 'راهنما', null), 'code'));

        $faq = ContentAudit::audit('<h2 id="faq">سوالات متداول</h2><ul><li>الف</li></ul>', RefreshBlocks::HTML, 'shop.ir');
        $this->assertTrue($faq['has_faq']);
        $this->assertSame(1, $faq['lists']);
        $this->assertTrue(ContentAudit::audit('<!-- wp:rank-math/faq-block -->', RefreshBlocks::HTML, null)['has_faq']);
        $this->assertTrue(ContentAudit::audit("## پرسش‌های متداول\n- یک", RefreshBlocks::MARKDOWN, null)['has_faq']);

        $long = ContentAudit::audit('<h1>عنوان دوم</h1><p>'.str_repeat('کلمه ', 130).'</p><p>کوتاه</p><img src="/a.jpg" alt=""><img src="/b.jpg" alt="ب"><img src="/c.jpg">', RefreshBlocks::HTML, null);
        $this->assertSame([1, 2, 1, false], [$long['h1'], $long['images_without_alt'], $long['long_paragraphs'], $long['has_conclusion']]);
        $this->assertSame(['h1_in_content', 'img_alt_missing'], array_values(array_intersect(array_column(ContentAudit::issues($long, 'راهنما', null), 'code'), ['h1_in_content', 'img_alt_missing'])));
        $this->assertTrue(ContentAudit::audit('<h2>جمع‌بندی</h2>', RefreshBlocks::HTML, null)['has_conclusion']);
        $this->assertStringContainsString('پاراگراف خیلی بلند', implode("\n", ContentAudit::refreshTasks($long, RefreshBlocks::HTML)));

        // بررسیِ قدیمی که کلید has_faq ندارد «نامعلوم» است، نه «ندارد»
        $this->assertNotContains('no_faq', array_column(ContentAudit::issues(['words' => 900, 'internal_links' => 3, 'headings' => 3], 'راهنما', null), 'code'));
        $this->assertSame([], ContentAudit::refreshTasks(['words' => 1500], RefreshBlocks::HTML));
    }

    public function test_faq_schema_is_read_from_sevof_markdown_sections(): void
    {
        $md = "## مقدمه\n\nمتن.\n\n## سوالات متداول\n\n### گلدان سرامیکی چقدر دوام دارد؟\n**اگر یخ نزند** سال‌ها سالم می‌ماند؛ [راهنمای نگهداری](https://shop.ir/care) را ببینید.\n\n## جمع‌بندی\n\n### این سؤال نیست\nمتن پایانی بلندتر از بیست حرف.";

        $schema = \App\Support\PostHtml::faqSchema(\App\Services\AI\ArticleRefreshService::markdownHeadingsToHtml($md));

        $this->assertSame(['گلدان سرامیکی چقدر دوام دارد؟'], array_column($schema['mainEntity'], 'name'));
        $this->assertSame('اگر یخ نزند سال‌ها سالم می‌ماند؛ راهنمای نگهداری را ببینید.', $schema['mainEntity'][0]['acceptedAnswer']['text']);
    }

    public function test_new_link_markers_are_validated_and_rendered(): void
    {
        $candidates = [1 => ['url' => 'https://shop.ir/soil', 'title' => 'خاک'], 2 => ['url' => 'https://shop.ir/pot', 'title' => 'گلدان']];
        $html = '<h3>[[L2|تیتر گلدان سرامیکی]]</h3><p>برای [[L1|انتخاب خاک مناسب]] و [[L1|دوباره خاک مناسب]] و [[L2|اینجا را ببینید]] و [[L9|صفحه‌ی ناشناخته]] و [[L2|گلدان سرامیکی بزرگ]].</p>';

        [$clean, $used] = RefreshLinks::sanitize($html, RefreshBlocks::HTML, $candidates, []);

        $this->assertSame([1, 2], $used);
        $this->assertSame([1 => 'انتخاب خاک مناسب', 2 => 'گلدان سرامیکی بزرگ'], RefreshLinks::markers($clean));
        $this->assertStringContainsString('<h3>تیتر گلدان سرامیکی</h3>', $clean);

        $rendered = RefreshLinks::render($clean, RefreshBlocks::HTML, $candidates);
        $this->assertStringContainsString('<a href="https://shop.ir/soil">انتخاب خاک مناسب</a>', $rendered);
        $this->assertStringNotContainsString('[[', $rendered);

        // صفحه‌ای که تغییر قبلی مصرف کرده دوباره لینک نمی‌شود
        [, $usedAgain] = RefreshLinks::sanitize('[[L1|انتخاب خاک مناسب]]', RefreshBlocks::MARKDOWN, $candidates, [1]);
        $this->assertSame([], $usedAgain);
        $this->assertSame('[خاک خوب گلدان](https://shop.ir/soil)', RefreshLinks::render('[[L1|خاک خوب گلدان]]', RefreshBlocks::MARKDOWN, $candidates));
    }
}
