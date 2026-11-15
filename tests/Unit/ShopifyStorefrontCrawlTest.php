<?php

namespace Tests\Unit;

use App\Services\Crawler\SiteCrawlerService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

class ShopifyStorefrontCrawlTest extends TestCase
{
    private const PASSWORD_PAGE = '<html><head><title>Opening soon</title></head><body>'
        .'<form method="post" action="/password"><input type="hidden" name="form_type" value="storefront_password">'
        .'<input type="hidden" name="authenticity_token" value="tok123"><input type="password" name="password"></form></body></html>';

    private const STORE_PAGE = '<html><head><title>Sevof Test Store</title></head><body><nav><a href="/collections/all">Shop</a></nav>'
        .'<h1>Handmade lamps</h1><p>Warm light for every room.</p></body></html>';

    private function fakeStore(string $password): void
    {
        $unlocked = false;

        Http::fake(function (Request $request) use (&$unlocked, $password) {
            if ($request->method() === 'POST') {
                $unlocked = ($request['password'] ?? null) === $password;

                return Http::response('', 200);
            }

            return Http::response($unlocked ? self::STORE_PAGE : self::PASSWORD_PAGE, 200, ['Content-Type' => 'text/html']);
        });
    }

    public function test_crawler_unlocks_a_password_protected_shopify_store(): void
    {
        config(['seobot.crawler.shopify_storefront_password' => '11', 'seobot.crawler.max_pages' => 1]);
        $this->fakeStore('11');

        $result = app(SiteCrawlerService::class)->crawl('https://sevof-test.myshopify.com');

        $this->assertSame('Sevof Test Store', $result['pages'][0]['title']);
        Http::assertSent(fn (Request $r) => $r->method() === 'POST'
            && $r->url() === 'https://sevof-test.myshopify.com/password'
            && $r['password'] === '11'
            && $r['form_type'] === 'storefront_password'
            && $r['authenticity_token'] === 'tok123');
    }

    public function test_password_page_is_never_analyzed_as_the_store(): void
    {
        config(['seobot.crawler.shopify_storefront_password' => null, 'seobot.crawler.max_pages' => 1]);
        $this->fakeStore('11');

        try {
            app(SiteCrawlerService::class)->crawl('https://sevof-test.myshopify.com');
            $this->fail('Expected the crawl to find no pages.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('couldn\'t fetch any pages', $e->getMessage());
        }

        Http::assertNotSent(fn (Request $r) => $r->method() === 'POST');
    }

    public function test_wrong_password_only_tries_once(): void
    {
        config(['seobot.crawler.shopify_storefront_password' => 'wrong', 'seobot.crawler.max_pages' => 4]);
        $this->fakeStore('11');

        $this->expectException(RuntimeException::class);

        try {
            app(SiteCrawlerService::class)->crawl('https://sevof-test.myshopify.com');
        } finally {
            $posts = collect(Http::recorded())->filter(fn ($pair) => $pair[0]->method() === 'POST');
            $this->assertCount(1, $posts);
        }
    }
}
