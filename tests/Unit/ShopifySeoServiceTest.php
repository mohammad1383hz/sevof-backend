<?php

namespace Tests\Unit;

use App\Models\ShopifyConnection;
use App\Services\Shopify\ShopifySeoService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ShopifySeoServiceTest extends TestCase
{
    public function test_storefront_urls_map_to_api_resources(): void
    {
        $this->assertSame(['kind' => 'product', 'id' => 'blue-shirt'], ShopifySeoService::target('https://shop.test/products/blue-shirt?variant=1'));
        $this->assertSame(['kind' => 'product', 'id' => 'blue-shirt'], ShopifySeoService::target('https://shop.test/collections/summer/products/blue-shirt'));
        $this->assertSame(['kind' => 'collection', 'id' => 'summer'], ShopifySeoService::target('https://shop.test/fr/collections/summer'));
        $this->assertSame(['kind' => 'page', 'id' => 'about-us'], ShopifySeoService::target('https://shop.test/pages/about-us'));
        $this->assertSame(['kind' => 'article', 'id' => 'hello', 'blog' => 'news'], ShopifySeoService::target('https://shop.test/en-ca/blogs/news/hello'));

        $this->assertNull(ShopifySeoService::target('https://shop.test/'));
        $this->assertNull(ShopifySeoService::target('https://shop.test/collections/all'));
        $this->assertNull(ShopifySeoService::target('https://shop.test/blogs/news'));
        $this->assertNull(ShopifySeoService::target('https://shop.test/blogs/news/tagged/tips'));
        $this->assertNull(ShopifySeoService::target('https://shop.test/search?q=x'));
    }

    public function test_page_seo_is_written_to_metafields_and_an_empty_value_is_deleted(): void
    {
        $connection = (new ShopifyConnection)->forceFill(['id' => 1, 'status' => 'connected', 'shop_domain' => 'demo.myshopify.com', 'access_token' => 'tok']);
        $sent = [];

        Http::fake(function (Request $request) use (&$sent) {
            $query = (string) $request['query'];
            $sent[] = json_decode($request->body(), true);

            if (str_contains($query, 'pages(first: 1')) {
                return Http::response(['data' => ['pages' => ['nodes' => [[
                    'id' => 'gid://shopify/Page/7', 'handle' => 'about-us', 'title' => 'About', 'body' => '<p>Hi</p>',
                    'titleTag' => ['value' => 'Old title'], 'descriptionTag' => ['value' => 'Old description'],
                ]]]]]);
            }

            if (str_contains($query, 'pageUpdate')) {
                return Http::response(['data' => ['pageUpdate' => ['page' => ['id' => 'gid://shopify/Page/7'], 'userErrors' => []]]]);
            }

            return Http::response(['data' => ['metafieldsDelete' => ['deletedMetafields' => [], 'userErrors' => []]]]);
        });

        $service = new ShopifySeoService;
        $target = ShopifySeoService::target('https://shop.test/pages/about-us');

        $entity = $service->read($connection, $target);
        $this->assertSame('Old title', $entity['seo_title']);
        $this->assertSame(['body' => '<p>Hi</p>'], $entity['contents']);

        $service->update($connection, $target, ['seo_title' => 'New title', 'seo_description' => '']);

        $update = collect($sent)->first(fn ($d) => str_contains((string) $d['query'], 'pageUpdate'));
        $this->assertSame([['namespace' => 'global', 'key' => 'title_tag', 'type' => 'single_line_text_field', 'value' => 'New title']], $update['variables']['page']['metafields']);

        $delete = collect($sent)->first(fn ($d) => str_contains((string) $d['query'], 'metafieldsDelete'));
        $this->assertSame([['ownerId' => 'gid://shopify/Page/7', 'namespace' => 'global', 'key' => 'description_tag']], $delete['variables']['metafields']);
    }
}
