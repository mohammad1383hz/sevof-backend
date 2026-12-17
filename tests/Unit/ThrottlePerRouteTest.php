<?php

namespace Tests\Unit;

use App\Http\Middleware\ThrottlePerRoute;
use Illuminate\Cache\RateLimiter;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use ReflectionMethod;
use Tests\TestCase;

/** سهمیه‌ی throttle باید برای هر مسیر و هر سایت جدا باشد، نه یکی برای کل حساب. */
class ThrottlePerRouteTest extends TestCase
{
    private function signature(string $method, string $uri, string $siteId): string
    {
        $route = (new Route([$method], $uri, []))->bind(Request::create('/'.str_replace('{site}', $siteId, $uri), $method));
        $request = Request::create('/'.str_replace('{site}', $siteId, $uri), $method);
        $request->setRouteResolver(fn () => $route);

        $middleware = new ThrottlePerRoute(app(RateLimiter::class));
        $resolve = new ReflectionMethod($middleware, 'resolveRequestSignature');
        $resolve->setAccessible(true);

        return $resolve->invoke($middleware, $request);
    }

    public function test_each_site_and_each_route_has_its_own_bucket(): void
    {
        $scanA = $this->signature('POST', 'api/v1/sites/{site}/seo-audit', '11');
        $scanB = $this->signature('POST', 'api/v1/sites/{site}/seo-audit', '22');
        $fixA = $this->signature('POST', 'api/v1/sites/{site}/seo-audit/fix', '11');

        $this->assertNotSame($scanA, $scanB, 'سهمیه‌ی دو سایت نباید یکی باشد');
        $this->assertNotSame($scanA, $fixA, 'سهمیه‌ی دو مسیر نباید یکی باشد');
        $this->assertSame($scanA, $this->signature('POST', 'api/v1/sites/{site}/seo-audit', '11'));
    }
}
