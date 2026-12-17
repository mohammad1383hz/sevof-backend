<?php

namespace Tests\Unit;

use App\Models\SiteConnection;
use App\Services\Wp\ArticlePublishService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** هاستی که PUT را پیش از وردپرس با 405 رد می‌کند (imenalfa.com): همان درخواست با POST + override می‌رود. */
class WpMethodOverrideTest extends TestCase
{
    public function test_put_blocked_by_host_is_resent_as_post_override(): void
    {
        Http::fake(fn (Request $r) => $r->method() === 'PUT'
            ? Http::response('<html>405 Not Allowed</html>', 405, ['Content-Type' => 'text/html'])
            : Http::response(['updated_fields' => ['tags']], 200));

        $connection = (new SiteConnection)->forceFill([
            'status' => SiteConnection::STATUS_CONNECTED,
            'wp_url' => 'https://shop.test',
            'uses_relay' => false,
            'api_key' => 'k', 'client_id' => 'c', 'client_secret' => 's',
        ]);

        config(['wordpress_agent.outbound_ip' => '203.0.113.7']);
        $result = app(ArticlePublishService::class)->signedRequest($connection, 'PUT', '/index.php?rest_route=/sevof-connector/v1/products/5', ['tags' => ['a']], 'sevof-connector/v1/products/5');

        $this->assertTrue($result['ok']);
        Http::assertSent(fn (Request $r) => $r->method() === 'POST' && $r->header('X-HTTP-Method-Override') === ['PUT']);
    }

    /** چالش ضدربات هاست (samgoldgallery.com) POST را هم با 405 HTML رد می‌کند: پیام باید راه whitelist را بگوید. */
    public function test_405_html_on_both_methods_explains_host_firewall(): void
    {
        Http::fake(fn () => Http::response('<html>405 Not Allowed nginx</html>', 405, ['Content-Type' => 'text/html']));

        $connection = (new SiteConnection)->forceFill([
            'status' => SiteConnection::STATUS_CONNECTED,
            'wp_url' => 'https://shop.test',
            'uses_relay' => false,
            'api_key' => 'k', 'client_id' => 'c', 'client_secret' => 's',
        ]);

        config(['wordpress_agent.outbound_ip' => '203.0.113.7']);
        $result = app(ArticlePublishService::class)->signedRequest($connection, 'PUT', '/index.php?rest_route=/sevof-connector/v1/products/5', ['tags' => ['a']], 'sevof-connector/v1/products/5');

        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('203.0.113.7', $result['message']);
    }
}
