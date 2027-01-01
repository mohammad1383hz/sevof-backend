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

    /** What Shopify itself shows for dev stores (seen January 2027): no form_type field. */
    private const DEV_STORE_PASSWORD_PAGE = '<html><head><title>test-store</title></head><body>'
        .'<form action="/password" accept-charset="UTF-8" data-remote="true" method="post"><input type="hidden" name="authenticity_token" value="tok456" />'
        .'<input type="password" id="password" name="password"></form></body></html>';

    private const STORE_PAGE = '<html><head><title>Sevof Test Store</title></head><body><nav><a href="/collections/all">Shop</a></nav>'
        .'<h1>Handmade lamps</h1><p>Warm light for every room.</p></body></html>';

    private function fakeStore(string $password, string $passwordPage = self::PASSWORD_PAGE): void
    {
        $unlocked = false;

        Http::fake(function (Request $request) use (&$unlocked, $password, $passwordPage) {
            if ($request->method() === 'POST') {
                $unlocked = ($request['password'] ?? null) === $password;

                return Http::response('', 200);
            }

            return Http::response($unlocked ? self::STORE_PAGE : $passwordPage, 200, ['Content-Type' => 'text/html', 'powered-by' => 'Shopify']);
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

    public function test_crawler_unlocks_a_dev_store_with_shopifys_plain_password_page(): void
    {
        config(['seobot.crawler.shopify_storefront_password' => '11', 'seobot.crawler.max_pages' => 1]);
        $this->fakeStore('11', self::DEV_STORE_PASSWORD_PAGE);

        $result = app(SiteCrawlerService::class)->crawl('https://sevof-test.myshopify.com');

        $this->assertSame('Sevof Test Store', $result['pages'][0]['title']);
        Http::assertSent(fn (Request $r) => $r->method() === 'POST' && $r['password'] === '11' && $r['authenticity_token'] === 'tok456');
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
