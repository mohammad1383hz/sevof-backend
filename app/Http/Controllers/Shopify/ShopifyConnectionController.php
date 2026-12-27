<?php

namespace App\Http\Controllers\Shopify;

use App\Http\Controllers\Controller;
use App\Jobs\Products\SyncSiteProductsJob;
use App\Models\AgentSetting;
use App\Models\ShopifyConnection;
use App\Models\Site;
use App\Services\Shopify\ShopifyApiException;
use App\Services\Shopify\ShopifyClient;
use App\Services\Shopify\ShopifyConnectException;
use App\Services\Shopify\ShopifyOAuthService;
use App\Services\Shopify\ShopifyPublishService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

class ShopifyConnectionController extends Controller
{
    public function __construct(private readonly ShopifyOAuthService $oauth)
    {
    }

    public function show(Request $request, Site $site): JsonResponse
    {
        $this->authorizeSiteAccess($request, $site);

        $connection = $site->shopifyConnection;

        return response()->json([
            // What the merchant copies into their own app on dev.shopify.com.
            'own_app' => [
                'app_url' => config('shopify.app_url'),
                'redirect_url' => config('shopify.redirect_uri'),
                'scopes' => ['full' => config('shopify.scopes'), 'blog' => config('shopify.blog_scopes')],
            ],
            'data' => $connection ? $this->payload($connection) : null,
        ]);
    }

    /**
     * Step 1, with the merchant's own Dev Dashboard app: returns the Shopify consent URL; the front redirects the
     * browser there. Nothing is stored until Shopify confirms the approval.
     */
    public function install(Request $request, Site $site): JsonResponse
    {
        $this->authorizeSiteAccess($request, $site);

        $shop = $this->shopInput($request);
        $data = $request->validate([
            'client_id' => ['required', 'string', 'regex:/^[A-Za-z0-9_-]{16,100}$/D'],
            'client_secret' => ['required', 'string', 'regex:/^shpss_[A-Za-z0-9]{16,200}$/D'],
            'access' => ['sometimes', 'in:full,blog'],
        ], [
            'client_id.*' => 'Copy the Client ID from your app\'s Settings tab.',
            'client_secret.*' => 'The Secret starts with shpss_. Copy it from your app\'s Settings tab.',
        ]);

        return response()->json(['authorize_url' => $this->oauth->authorizationUrl(
            $site,
            $shop,
            ['client_id' => $data['client_id'], 'client_secret' => $data['client_secret']],
            config(($data['access'] ?? 'full') === 'blog' ? 'shopify.blog_scopes' : 'shopify.scopes'),
        )]);
    }

    /**
     * Approve the same app again without typing the credentials: access expired, or (access=full) the merchant
     * added product and file permissions to a blog-only app.
     */
    public function reconnect(Request $request, Site $site): JsonResponse
    {
        $this->authorizeSiteAccess($request, $site);

        $connection = $this->findConnectionOrFail($site);
        $access = $request->validate(['access' => ['sometimes', 'in:full,blog']])['access']
            ?? ($connection->can('write_products') ? 'full' : 'blog');

        abort_if(! $connection->usesOwnApp(), 422, ShopifyConnection::OWN_APP_NEEDED_MESSAGE);

        return response()->json(['authorize_url' => $this->oauth->authorizationUrl(
            $site,
            $connection->shop_domain,
            $connection->appCredentials(),
            config($access === 'blog' ? 'shopify.blog_scopes' : 'shopify.scopes'),
        )]);
    }

    /** Blogs of the store, for choosing where articles go. */
    public function blogs(Request $request, Site $site): JsonResponse
    {
        $this->authorizeSiteAccess($request, $site);

        try {
            return response()->json(['data' => (new ShopifyClient($this->findConnectionOrFail($site)))->blogs()]);
        } catch (ShopifyApiException $e) {
            return response()->json(['message' => ShopifyPublishService::friendlyError($e)], 422);
        }
    }

    /** Finish setup: which blog articles go to and whose name they carry. */
    public function updateSettings(Request $request, Site $site): JsonResponse
    {
        $this->authorizeSiteAccess($request, $site);

        $connection = $this->findConnectionOrFail($site);
        $data = $request->validate([
            'blog_id' => ['sometimes', 'required', 'string', 'max:100'],
            'author_name' => ['sometimes', 'nullable', 'string', 'max:100'],
            'auto_publish' => ['sometimes', 'boolean'],
        ]);

        if (isset($data['blog_id']) && $data['blog_id'] !== $connection->blog_id) {
            try {
                $ids = array_column((new ShopifyClient($connection))->blogs(), 'id');
            } catch (ShopifyApiException $e) {
                return response()->json(['message' => ShopifyPublishService::friendlyError($e)], 422);
            }

            if (! in_array($data['blog_id'], $ids, true)) {
                return response()->json([
                    'message' => 'This blog no longer exists in your store. Choose another one.',
                    'errors' => ['blog_id' => ['This blog no longer exists in your store. Choose another one.']],
                ], 422);
            }
        }

        if (array_key_exists('author_name', $data)) {
            // Shown as plain text on the storefront.
            $data['author_name'] = trim(strip_tags((string) $data['author_name'])) ?: null;
        }

        DB::transaction(function () use ($connection, $data) {
            $connection->update($data);

            // Autopilot has its own draft/publish setting; keep both in step so the switch means what it says.
            if (isset($data['auto_publish'])) {
                AgentSetting::updateOrCreate(
                    ['site_id' => $connection->site_id],
                    ['default_publish_status' => $data['auto_publish'] ? 'publish' : 'draft'],
                );
            }
        });

        return response()->json(['message' => 'Shopify settings saved.', 'data' => $this->payload($connection)]);
    }

    /** Step 2: Shopify redirects the browser here after the merchant approves. */
    public function callback(Request $request): RedirectResponse
    {
        try {
            $connection = $this->oauth->complete($request->query());
            $site = $connection->site;

            // Pull the catalog right away so product SEO works without waiting for the nightly sync.
            // force: an earlier crawl-based sync must not make the new Shopify catalog wait a day.
            // Blog-only apps can't read products, so there is nothing to pull.
            if ($connection->can('read_products')) {
                SyncSiteProductsJob::dispatch($site->id, force: true);
            }

            return redirect()->away($this->dashboardUrl($site).'?shopify=connected');
        } catch (Throwable $e) {
            report($e);

            // Back to the form of that site; without a readable state we only know the panel. Only a code goes in the URL.
            $failure = $e instanceof ShopifyConnectException ? $e : null;

            return redirect()->away($this->dashboardUrl($failure?->site).'?'.http_build_query([
                'shopify' => 'error', 'reason' => $failure->reason ?? ShopifyConnectException::FAILED,
            ]));
        }
    }

    /**
     * App URL of the merchants' own apps: where "Open app" in Shopify admin leads. Continues to the site's dashboard,
     * through a small page with a link when the merchant left "Embed app in Shopify admin" on (embedded=1).
     */
    public function entry(Request $request): RedirectResponse|Response
    {
        $shop = $this->shopFrom($request->query('shop'));
        $embedded = $request->query('embedded') === '1';
        $clientId = $shop ? $this->oauth->signingApp($shop, fn (string $secret) => $this->oauth->verifyQueryHmac($request->query(), $secret)) : null;

        // Opened before its keys were entered in Sevof: we can't verify it, so nothing is passed on.
        abort_if(! $clientId && (! $shop || $embedded), 400, 'Invalid Shopify request.');

        $url = $this->dashboardUrl($clientId
            ? ShopifyConnection::where('shop_domain', $shop)->where('client_id', $clientId)->latest('id')->first()?->site
            : null);

        return $embedded
            ? response()
                ->view('shopify.own-app', ['url' => $url])
                ->header('Content-Security-Policy', "frame-ancestors https://{$shop} https://admin.shopify.com;")
                ->header('Cache-Control', 'no-store')
            : redirect()->away($url);
    }

    public function test(Request $request, Site $site): JsonResponse
    {
        $this->authorizeSiteAccess($request, $site);

        $connection = $this->findConnectionOrFail($site);
        $result = $this->oauth->test($connection);

        // A good answer also clears an old error, otherwise it comes back on the next page load.
        $connection->update(['last_error' => $result['ok'] ? null : $result['message']]);

        return response()->json([
            'message' => $result['ok'] ? 'Connected to Shopify.' : $result['message'],
            'data' => $result,
        ], $result['ok'] ? 200 : 422);
    }

    public function disconnect(Request $request, Site $site): JsonResponse
    {
        $this->authorizeSiteAccess($request, $site);

        $this->oauth->disconnect($this->findConnectionOrFail($site));

        return response()->json(['message' => 'Shopify store disconnected.', 'data' => null]);
    }

    /**
     * app/uninstalled + mandatory GDPR compliance webhooks.
     * We store no customer data, so customer requests need no action.
     */
    public function webhook(Request $request): JsonResponse
    {
        $body = $request->getContent();
        $hmac = $request->header('X-Shopify-Hmac-Sha256');
        $shop = $this->oauth->normalizeShop($request->header('X-Shopify-Shop-Domain'));
        $clientId = $this->oauth->signingApp((string) $shop, fn (string $secret) => $this->oauth->verifyWebhookHmac($body, $hmac, $secret));

        if (! $clientId) {
            return response()->json(['message' => 'Invalid signature.'], 401);
        }

        $topic = (string) $request->header('X-Shopify-Topic');

        if (in_array($topic, ['app/uninstalled', 'shop/redact'], true)) {
            // Only connections of the app that was removed, and only ones approved before it was: webhooks can arrive
            // late, after the merchant has already connected again. shop/redact is sent 48 hours after the uninstall.
            $removedAt = $this->triggeredAt($request)->subHours($topic === 'shop/redact' ? 47 : 0);

            ShopifyConnection::where('shop_domain', $shop)
                ->where('client_id', $clientId)
                ->where(fn ($q) => $q->whereNull('installed_at')->orWhere('installed_at', '<=', $removedAt))
                ->delete();
        }

        return response()->json(['ok' => true]);
    }

    private function payload(ShopifyConnection $connection): array
    {
        return [
            'id' => $connection->id,
            'shop_domain' => $connection->shop_domain,
            'shop_name' => $connection->shop_name,
            'shop_url' => $connection->storefrontUrl(),
            'status' => $connection->status,
            'last_error' => $connection->last_error ?: ($connection->usesOwnApp() ? null : ShopifyConnection::OWN_APP_NEEDED_MESSAGE),
            'connected_at' => $connection->created_at,
            'own_app' => $connection->usesOwnApp(),
            'blog_id' => $connection->blog_id,
            'author_name' => $connection->author_name,
            'auto_publish' => $connection->autoPublishes(),
            'default_author' => $connection->defaultAuthor(),
            // false = the app was given blog access only
            'products_access' => $connection->can('write_products'),
        ];
    }

    private function triggeredAt(Request $request): Carbon
    {
        try {
            $header = (string) $request->header('X-Shopify-Triggered-At');

            return $header !== '' ? Carbon::parse($header)->setTimezone((string) config('app.timezone')) : now();
        } catch (Throwable) {
            return now();
        }
    }

    /** ?shop[]=x arrives as an array */
    private function shopFrom(mixed $value): ?string
    {
        return $this->oauth->normalizeShop(is_string($value) ? $value : null);
    }

    private function shopInput(Request $request): string
    {
        $data = $request->validate(['shop' => ['required', 'string', 'max:255']]);

        return $this->oauth->normalizeShop($data['shop']) ?? throw ValidationException::withMessages([
            'shop' => 'Enter your store address, e.g. your-store.myshopify.com.',
        ]);
    }

    private function findConnectionOrFail(Site $site): ShopifyConnection
    {
        $connection = $site->shopifyConnection;

        abort_if(! $connection, 404, 'This site is not connected to Shopify.');

        return $connection;
    }

    private function authorizeSiteAccess(Request $request, Site $site): void
    {
        abort_if($site->user_id !== $request->user()->id, 403, 'Forbidden.');
    }

    /** The site's dashboard in the panel, or the panel's start page when the site is unknown. */
    private function dashboardUrl(?Site $site): string
    {
        return rtrim((string) config('app.front_url'), '/').($site ? '/sites/'.$site->getRouteKey() : '').'/dashboard';
    }
}
