<?php

namespace Tests\Unit;

use App\Services\AI\PastArticleRefreshService;
use PHPUnit\Framework\TestCase;

/** khorshidsan.com: پاراگراف‌های تازه‌ی به‌روزرسانی باید مثل بقیه‌ی پست راست‌چین باشند. */
class RefreshMatchTagAttributesTest extends TestCase
{
    public function test_new_bare_paragraphs_get_the_posts_common_attribute(): void
    {
        $before = [['id' => 1, 'content' => '<p style="direction: rtl;">الف</p><p style="direction: rtl;">ب</p><p style="direction: rtl;">پ</p><h2>تیتر</h2>']];
        $changed = [
            ['id' => 1, 'content' => '<p style="direction: rtl;">الف</p><p>تازه</p><h2>تیتر تازه</h2>'],
            ['id' => 2, 'edits' => []],
        ];

        $out = PastArticleRefreshService::matchTagAttributes($changed, $before);

        $this->assertSame('<p style="direction: rtl;">الف</p><p style="direction: rtl;">تازه</p><h2>تیتر تازه</h2>', $out[0]['content']);
        $this->assertArrayNotHasKey('content', $out[1]);
    }

    public function test_posts_without_a_common_attribute_are_left_alone(): void
    {
        $before = [['id' => 1, 'content' => '<p>a</p><p class="x">b</p><p>c</p>']];
        $changed = [['id' => 1, 'content' => '<p>new</p>']];

        $this->assertSame('<p>new</p>', PastArticleRefreshService::matchTagAttributes($changed, $before)[0]['content']);
    }
}
