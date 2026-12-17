<?php

namespace Tests\Unit;

use App\Services\TopicHistory;
use Tests\TestCase;

/** مرحله‌ی بی‌هزینه‌ی تشخیص تکرار: فقط تکرار واضح (همان کلمات با ظاهر دیگر) بدون AI حذف می‌شود. */
class ArticleIdeaDuplicateTest extends TestCase
{
    private function similarity(string $a, string $b): float
    {
        return $this->app->make(TopicHistory::class)->similarity($a, $b);
    }

    public function test_reworded_same_topic_is_duplicate(): void
    {
        $this->assertGreaterThanOrEqual(TopicHistory::LEXICAL_DUPLICATE, $this->similarity('بهترین زمان کاشت گوجه فرنگی', 'زمان کاشت گوجه فرنگی: راهنمای کامل'));
        // ی/ک عربی و نیم‌فاصله نباید تکرار را پنهان کنند
        $this->assertGreaterThanOrEqual(TopicHistory::LEXICAL_DUPLICATE, $this->similarity('راهنمای خرید کفش‌ ورزشی', 'خرید كفش ورزشي'));
        // «ظرف‌شویی» / «ظرف شویی» / «ظرفشویی»، عدد فهرست و «علت/دلیل» موضوع را عوض نمی‌کنند
        $this->assertGreaterThanOrEqual(TopicHistory::LEXICAL_DUPLICATE, $this->similarity('علت تمیز نشدن ظروف ماشین ظرفشویی', '۷ دلیل تمیز نشدن ظروف در ماشین ظرف‌شویی'));
        $this->assertGreaterThanOrEqual(TopicHistory::LEXICAL_DUPLICATE, $this->similarity('علت تمیز نشدن ظروف ماشین ظرفشویی', 'علت تمیز نشدن ظروف ماشین ظرف شویی'));
        // ترتیب کلمه‌ها موضوع را عوض نمی‌کند (گزارش کاربر: هر دو مقاله نوشته شد)
        $this->assertGreaterThanOrEqual(TopicHistory::LEXICAL_DUPLICATE, $this->similarity('قیمت اتو موی لیز', 'اتو موی لیز قیمت و خرید'));
    }

    public function test_different_topic_on_same_entity_is_kept(): void
    {
        $this->assertLessThan(TopicHistory::LEXICAL_DUPLICATE, $this->similarity('هزینه کاشت گوجه', 'زمان کاشت گوجه'));
        $this->assertLessThan(TopicHistory::LEXICAL_DUPLICATE, $this->similarity('اشتباهات رایج در آبیاری گوجه', 'زمان کاشت گوجه فرنگی'));
        $this->assertLessThan(TopicHistory::LEXICAL_DUPLICATE, $this->similarity('علت روشن نشدن ماشین ظرفشویی', 'علت تمیز نشدن ظروف ماشین ظرفشویی'));
        $this->assertLessThan(TopicHistory::LEXICAL_DUPLICATE, $this->similarity('علت آب ندادن ماشین ظرفشویی', 'علت آب ندادن یخچال'));
        $this->assertLessThan(TopicHistory::LEXICAL_DUPLICATE, $this->similarity('قیمت اتو موی لیز', 'مزایای استفاده از دستگاه نانو استیم برای مو'));
        $this->assertLessThan(TopicHistory::LEXICAL_DUPLICATE, $this->similarity('آبرسان مو برای موهای خشک', 'ابزار آرایشگاهی برای رنگ مو'));
    }
}
