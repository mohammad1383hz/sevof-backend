<?php

namespace Tests\Unit;

use App\Services\Products\PageProduct\ProductContentSanitizer;
use PHPUnit\Framework\TestCase;

/** سرور بدون php-xml: ذخیره‌ی ویرایش نباید Server Error بدهد و خروجی باید همان whitelist را رعایت کند. */
class ProductContentSanitizerNoDomTest extends TestCase
{
    public function test_fallback_keeps_allowed_tags_and_strips_the_rest(): void
    {
        $in = '<p class="x" onclick="evil()">سلام <strong style="color:red">دنیا</strong></p>'
            .'<script>alert(1)</script><div>متن <a href="https://x.com">لینک</a></div>'
            .'<!-- c --><style>p{}</style><ul><li>یک</li><li></li></ul><iframe src="x">';

        $this->assertSame(
            '<p>سلام <strong>دنیا</strong></p>متن لینک<ul><li>یک</li></ul>',
            ProductContentSanitizer::htmlWithoutDom($in)
        );
    }

    public function test_fallback_matches_dom_version_for_normal_content(): void
    {
        if (! class_exists(\DOMDocument::class)) {
            $this->markTestSkipped('ext-dom not installed');
        }

        $in = '<h2>عنوان</h2><p>پاراگراف <em>مهم</em> و <b>پررنگ</b></p><ol><li>الف</li><li>ب</li></ol>';

        $this->assertSame(ProductContentSanitizer::html($in), ProductContentSanitizer::htmlWithoutDom($in));
    }
}
