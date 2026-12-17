<?php

namespace Tests\Unit;

use App\Services\Wp\Concerns\SwitchesWpRoute;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class WpRouteRedirectTest extends TestCase
{
    private function client(): object
    {
        return new class
        {
            use SwitchesWpRoute;

            public function send(string $url): array
            {
                return $this->sendOverRoute($url, 'POST', ['X-Sevof-Signature' => 'sig'], '{"a":1}');
            }

            protected function sendDirect(string $url, string $method, array $headers, string $body): array
            {
                return $this->directRequest($url, $method, $headers, $body, 5);
            }
        };
    }

    public function test_cdn_cookie_challenge_is_passed_and_bom_removed(): void
    {
        $url = 'https://karenprint.com/index.php?rest_route=/sevof-connector/v1/health';
        $sent = [];
        Http::fake(function (Request $request) use ($url, &$sent) {
            $sent[] = [$request->method(), $request->header('Cookie')[0] ?? '', $request->header('X-Sevof-Signature')[0] ?? '', $request->body()];

            return count($sent) === 1
                ? Http::response('', 307, ['Location' => $url, 'Set-Cookie' => '__arcsco=abc; Path=/; Domain=karenprint.com'])
                : Http::response("\xEF\xBB\xBF{\"ok\":true}", 200);
        });

        [$status, $body] = $this->client()->send($url);

        $this->assertSame(200, $status);
        $this->assertSame(['ok' => true], json_decode($body, true));
        $this->assertSame(['POST', '__arcsco=abc', 'sig', '{"a":1}'], $sent[1]);
    }

    public function test_redirect_to_another_site_is_never_followed(): void
    {
        Http::fake(['*' => Http::response('', 301, ['Location' => 'https://evil.example/collect'])]);

        [$status] = $this->client()->send('https://shop.ir/index.php?rest_route=/x');

        $this->assertSame(301, $status);
        Http::assertSentCount(1);
    }

    public function test_same_site_redirect_rules(): void
    {
        $redirect = fn (int $code, string $location) => new \Illuminate\Http\Client\Response(new \GuzzleHttp\Psr7\Response($code, ['Location' => $location]));

        $this->assertSame('https://www.shop.ir/a', SwitchesWpRouteProbe::next('http://shop.ir/a', $redirect(301, 'https://www.shop.ir/a')));
        $this->assertSame('https://shop.ir/b', SwitchesWpRouteProbe::next('https://shop.ir/a', $redirect(302, '/b')));
        $this->assertNull(SwitchesWpRouteProbe::next('https://shop.ir/a', $redirect(303, '/b')), '303 turns POST into GET');
        $this->assertNull(SwitchesWpRouteProbe::next('https://shop.ir/a', $redirect(307, 'https://shop.ir/a')), 'loop without cookie');
    }
}

final class SwitchesWpRouteProbe
{
    use SwitchesWpRoute;

    public static function next(string $url, \Illuminate\Http\Client\Response $response): ?string
    {
        return self::sameSiteRedirect($url, $response, false);
    }
}
