<?php

namespace App\Http\Middleware;

use App\Models\ShopifyConnection;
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

    /**
     * @param  string|null  $mode  'app' = run the panel's own controllers for this store: its site becomes the {site}
     *                             parameter and the site owner the request user, like PublicApiConnection. Those
     *                             controllers check that every article/issue/suggestion belongs to that site.
     */
    public function handle(Request $request, Closure $next, ?string $mode = null): Response
    {
        abort_unless($this->oauth->isConfigured(), 500, 'Shopify is not configured on the server yet.');

        $shop = $this->oauth->shopFromSessionToken($request->bearerToken());

        if (! $shop) {
            // The header makes App Bridge fetch a new token and retry once.
            return response()->json(['message' => 'Your Shopify session expired. Reload the page.'], 401)
                ->header('X-Shopify-Retry-Invalid-Session-Request', '1');
        }

        $request->attributes->set('shopify_shop', $shop);

        if ($mode === 'app') {
            $site = ShopifyConnection::currentForShop($shop)?->site;
            $owner = $site?->user;

            if (! $owner) {
                return response()->json(['code' => 'not_connected', 'message' => 'This store is not connected to Sevof.'], 409);
            }

            $request->setUserResolver(fn () => $owner);
            // Site first: route parameters are passed to the controller methods in order.
            $request->route()->parameters = ['site' => $site] + $request->route()->parameters();
        }

        return $next($request);
    }
}
