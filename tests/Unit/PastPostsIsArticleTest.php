<?php

namespace Tests\Unit;

use App\Services\Wp\PastPostsService;
use PHPUnit\Framework\TestCase;

class PastPostsIsArticleTest extends TestCase
{
    public function test_theme_parts_without_own_page_are_skipped(): void
    {
        $this->assertTrue(PastPostsService::isArticle(['post_type' => 'post', 'link' => 'https://a.ir/?p=12']));
        $this->assertTrue(PastPostsService::isArticle(['link' => 'https://a.ir/x/']));
        $this->assertTrue(PastPostsService::isArticle(['post_type' => 'news', 'link' => 'https://a.ir/news/x/']));
        $this->assertFalse(PastPostsService::isArticle(['post_type' => 'megamenu', 'link' => 'https://a.ir/megamenu/x/']));
        $this->assertFalse(PastPostsService::isArticle(['post_type' => 'xyz', 'link' => 'https://a.ir/?xyz=tahrir']));
        $this->assertFalse(PastPostsService::isArticle(['post_type' => 'xyz', 'link' => 'https://a.ir/']));
    }
}
