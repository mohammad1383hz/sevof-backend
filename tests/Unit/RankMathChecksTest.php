<?php

namespace Tests\Unit;

use App\Models\Article;
use App\Models\Site;
use App\Support\RankMathChecks;
use Tests\TestCase;

class RankMathChecksTest extends TestCase
{
    private function article(array $attrs): Article
    {
        $article = new Article;
        $article->forceFill($attrs + [
            'title' => 'چسب سامان چیست',
            'focus_keyword' => 'چسب سامان',
            'image_status' => 'generated',
            'image_url' => 'https://x/1.webp',
            'image_count' => 3,
        ]);
        $article->setRelation('site', (new Site)->forceFill(['domain' => 'samanysho.ir']));

        return $article;
    }

    public function test_missing_keyword_alt_and_inline_images_lower_the_score(): void
    {
        $body = "# چسب سامان چیست\n\nچسب سامان برای فلز مناسب است. ".str_repeat('متن نمونه درباره چسب ', 60)
            ."\n\n## کاربرد چسب سامان\n\n[لینک](https://samanysho.ir/x) و [منبع](https://wiki.org/y)";

        $good = RankMathChecks::run($this->article([
            'content' => $body, 'meta_title' => 'چسب سامان: ۵ کاربرد', 'meta_description' => 'همه چیز درباره چسب سامان',
            'slug' => 'چسب-سامان', 'image_alt' => 'چسب سامان روی میز',
            'image_gallery' => [['url' => 'u1', 'status' => 'generated', 'alt' => 'a'], ['url' => 'u2', 'status' => 'generated', 'alt' => 'b']],
        ]));
        $bad = RankMathChecks::run($this->article([
            'content' => $body, 'meta_title' => 'چسب سامان: ۵ کاربرد', 'meta_description' => 'همه چیز درباره چسب سامان',
            'slug' => 'چسب-سامان', 'image_alt' => 'یک تصویر', 'image_gallery' => [],
        ]));

        $failed = fn ($r) => collect($r['checks'])->where('pass', false)->pluck('key')->all();

        $this->assertNotContains('keyword_in_image_alt', $failed($good));
        $this->assertContains('keyword_in_image_alt', $failed($bad));
        $this->assertContains('inline_images', $failed($bad));
        $this->assertNotContains('internal_link', $failed($good));
        $this->assertNotContains('external_link', $failed($good));
        $this->assertGreaterThan($bad['score'], $good['score']);
    }

    public function test_alt_gets_keyword_once(): void
    {
        $this->assertSame('چسب سامان - روی میز', RankMathChecks::altWithKeyword('روی میز', 'چسب سامان'));
        $this->assertSame('عکس چسب سامان', RankMathChecks::altWithKeyword('عکس چسب سامان', 'چسب سامان'));
        $this->assertSame('چسب سامان', RankMathChecks::altWithKeyword('', 'چسب سامان'));
    }
}
