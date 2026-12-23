<?php

namespace App\Http\Middleware;

use App\Services\Shopify\ShopifyOAuthService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Requests from our page inside Shopify admin: App Bridge sends a signed, one-minute token per request. */
class VerifyShopifySessionToken
{
    public function __construct(private readonly ShopifyOAuthService $oauth)
    {
    }

    public function handle(Request $request, Closure $next): Response
    {
        abort_unless($this->oauth->isConfigured(), 500, 'Shopify is not configured on the server yet.');

        $shop = $this->oauth->shopFromSessionToken($request->bearerToken());

        if (! $shop) {
            // The header makes App Bridge fetch a new token and retry once.
            return response()->json(['message' => 'Your Shopify session expired. Reload the page.'], 401)
                ->header('X-Shopify-Retry-Invalid-Session-Request', '1');
        }

        $request->attributes->set('shopify_shop', $shop);

        return $next($request);
    }
}
