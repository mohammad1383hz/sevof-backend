<?php

namespace App\Services\Shopify;

use App\Models\ShopifyConnection;
use App\Models\Site;
use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use SensitiveParameter;
use Throwable;

/**
 * Shopify OAuth (authorization code grant) for the app the merchant created in Shopify's Dev Dashboard
 * (Client ID + Secret entered in Sevof).
 * Docs: https://shopify.dev/docs/apps/build/authentication-authorization/access-tokens/authorization-code-grant
 */
class ShopifyOAuthService
{
    private const STATE_TTL_MINUTES = 15;

    /**
     * "my-store", "my-store.myshopify.com", a store URL or an admin URL (admin.shopify.com/store/my-store)
     * → "my-store.myshopify.com"; null if invalid.
     */
    public function normalizeShop(?string $shop): ?string
    {
        $shop = mb_strtolower(trim((string) $shop));
        $shop = preg_replace('#^https?://#', '', $shop) ?? '';
        $shop = preg_replace('#^admin\.shopify\.com/store/#', '', $shop) ?? '';
        $shop = preg_split('#[/?\#]#', $shop)[0];

        if ($shop !== '' && ! str_contains($shop, '.')) {
            $shop .= '.myshopify.com';
        }

        return preg_match('/^[a-z0-9][a-z0-9\-]*\.myshopify\.com$/D', $shop) ? $shop : null;
    }

    /**
     * Shopify's consent URL.
     *
     * @param  array{client_id: string, client_secret: string}  $app  the merchant's own app. Kept encrypted in the cache until the
     *                                                                merchant approves, so an abandoned attempt never touches a
     *                                                                working connection.
     */
    public function authorizationUrl(Site $site, string $shop, #[SensitiveParameter] array $app, ?string $scopes = null): string
    {
        $nonce = Str::random(40);
        Cache::put(
            "shopify:oauth:{$nonce}",
            Crypt::encryptString(json_encode($app)),
            now()->addMinutes(self::STATE_TTL_MINUTES),
        );

        $state = Crypt::encryptString(json_encode([
            'site' => $site->id,
            'user' => $site->user_id,
            'shop' => $shop,
            'nonce' => $nonce,
        ]));

        return "https://{$shop}/admin/oauth/authorize?".http_build_query([
            'client_id' => $app['client_id'],
            'scope' => $scopes ?: config('shopify.scopes'),
            'redirect_uri' => config('shopify.redirect_uri'),
            'state' => $state,
        ]);
    }

    /**
     * Validates the callback (HMAC, shop, one-time state), exchanges the code and stores the connection.
     *
     * @throws ShopifyConnectException
     */
    public function complete(array $query): ShopifyConnection
    {
        $state = $this->readState($query['state'] ?? null);
        // The state is encrypted by us, so its site can be trusted even when the rest of the callback is not.
        $site = $state ? Site::whereKey($state['site'] ?? 0)->where('user_id', $state['user'] ?? 0)->first() : null;
        $fail = fn (string $reason, string $message, ?Throwable $e = null) => new ShopifyConnectException($reason, $message, $site, $e);

        $cacheKey = 'shopify:oauth:'.($state['nonce'] ?? '');
        $app = $state ? $this->pendingApp($cacheKey) : null;

        if (! $app) {
            throw $fail(ShopifyConnectException::EXPIRED, 'The Shopify authorization expired. Please try again.');
        }

        if (! $this->verifyQueryHmac($query, $app['client_secret'])) {
            throw $fail(ShopifyConnectException::SIGNATURE, 'The Client Secret does not belong to this app. Copy it again from the app\'s Settings tab.');
        }

        $shop = $this->normalizeShop(is_string($query['shop'] ?? null) ? $query['shop'] : null);

        if (! $shop || $shop !== ($state['shop'] ?? null) || ! $site || ! Cache::pull($cacheKey)) {
            throw $fail(ShopifyConnectException::EXPIRED, 'The Shopify authorization expired or does not match. Please try again.');
        }

        try {
            return $this->exchange($site, $shop, $app, (string) ($query['code'] ?? ''), $fail);
        } catch (ShopifyConnectException $e) {
            throw $e;
        } catch (Throwable $e) {
            throw $fail(ShopifyConnectException::FAILED, 'Could not connect the Shopify store. Please try again.', $e);
        }
    }

    private function exchange(Site $site, string $shop, #[SensitiveParameter] array $app, string $code, Closure $fail): ShopifyConnection
    {
        $response = Http::asJson()->acceptJson()->timeout(20)->post("https://{$shop}/admin/oauth/access_token", $app + [
            'code' => $code,
            'expiring' => 1, // Shopify no longer accepts permanent tokens for new apps
        ]);

        if (! $response->successful() || (string) $response->json('access_token') === '') {
            throw $fail(ShopifyConnectException::TOKEN, 'Shopify did not return an access token.');
        }

        $current = ShopifyConnection::where('site_id', $site->id)->first();
        $connection = ($current ?? new ShopifyConnection(['site_id' => $site->id]))->fill([
            'shop_domain' => $shop,
            ...ShopifyTokenService::attributes((array) $response->json()),
            'client_id' => $app['client_id'],
            'client_secret' => $app['client_secret'],
            'scopes' => (string) $response->json('scope'),
            'status' => 'connected',
            'last_error' => null,
            'installed_at' => now(),
        ]);

        // Merchants can change the scopes; without this one no article could ever be published.
        if (! $connection->can('write_content')) {
            throw $fail(ShopifyConnectException::SCOPE, 'The app is missing the write_content scope. Add it to the app, release a new version and connect again.');
        }

        // The blog and the past articles belong to the store that was connected before.
        if ($current && $current->getOriginal('shop_domain') !== $shop) {
            $connection->fill([
                'blog_id' => null, 'shop_name' => null, 'shop_url' => null,
                'past_posts_sync_status' => null, 'past_posts_synced_at' => null, 'past_posts_sync_error' => null,
                'past_posts_sync_started_at' => null, 'past_posts_total' => null, 'past_posts_fetched' => null,
            ]);
        }

        $connection->save();
        $this->finishSetup($connection);

        return $connection;
    }

    private function readState(mixed $state): ?array
    {
        try {
            $state = json_decode(Crypt::decryptString(is_string($state) ? $state : ''), true, flags: JSON_THROW_ON_ERROR);

            return is_array($state) ? $state : null;
        } catch (Throwable) {
            return null;
        }
    }

    /** @return array{client_id: string, client_secret: string}|null */
    private function pendingApp(string $cacheKey): ?array
    {
        try {
            $app = json_decode(Crypt::decryptString((string) Cache::get($cacheKey)), true);

            return is_array($app) && ! empty($app['client_id']) && ! empty($app['client_secret']) ? $app : null;
        } catch (Throwable) {
            return null;
        }
    }

    /** Stores the storefront domain + default blog and subscribes to app/uninstalled. Best effort. */
    public function finishSetup(ShopifyConnection $connection): void
    {
        $client = new ShopifyClient($connection);

        try {
            $shop = $client->shop();
            $connection->update([
                'shop_name' => $shop['name'] ?? null,
                'shop_url' => data_get($shop, 'primaryDomain.url') ?: 'https://'.$connection->shop_domain,
                'blog_id' => $connection->blog_id ?: $client->defaultBlogId(),
            ]);
        } catch (Throwable $e) {
            Log::warning('shopify.setup_failed', ['connection_id' => $connection->id, 'error' => $e->getMessage()]);
        }

        try {
            $client->mutate('webhookSubscriptionCreate', 'mutation($topic: WebhookSubscriptionTopic!, $sub: WebhookSubscriptionInput!) {
                webhookSubscriptionCreate(topic: $topic, webhookSubscription: $sub) { webhookSubscription { id } userErrors { field message } }
            }', ['topic' => 'APP_UNINSTALLED', 'sub' => ['callbackUrl' => config('shopify.webhook_uri'), 'format' => 'JSON']]);
        } catch (Throwable $e) {
            // Already subscribed ("address for this topic has already been taken") is fine.
            Log::info('shopify.webhook_subscribe', ['connection_id' => $connection->id, 'error' => $e->getMessage()]);
        }
    }

    /** Checks a live call with the stored token. */
    public function test(ShopifyConnection $connection): array
    {
        try {
            $shop = (new ShopifyClient($connection))->shop();

            return ['ok' => true, 'message' => null, 'shop_name' => $shop['name'] ?? null];
        } catch (ShopifyApiException $e) {
            return [
                'ok' => false,
                'message' => $e->isUnauthorized()
                    ? 'Shopify revoked access for this store. Please reconnect.'
                    : $e->getMessage(),
            ];
        }
    }

    /** Uninstalls our app from the store (revokes the token) and forgets the connection. */
    public function disconnect(ShopifyConnection $connection): void
    {
        // Uninstalling revokes the app for the whole store, so keep it while another Sevof site publishes through it.
        $shared = ShopifyConnection::where('shop_domain', $connection->shop_domain)
            ->where('client_id', $connection->client_id)
            ->whereKeyNot($connection->id)
            ->exists();

        if (! $shared) {
            try {
                (new ShopifyClient($connection))->query('mutation { appUninstall { userErrors { message } } }');
            } catch (Throwable) {
                // token may already be revoked; deleting the row is what matters
            }
        }

        $connection->delete();
    }

    /** HMAC of the OAuth/app-launch query string (hex, all params except hmac/signature, sorted). */
    public function verifyQueryHmac(array $query, #[SensitiveParameter] string $secret): bool
    {
        $hmac = is_string($query['hmac'] ?? null) ? $query['hmac'] : '';
        unset($query['hmac'], $query['signature']);
        ksort($query);

        $message = collect($query)
            ->map(fn ($value, $key) => $key.'='.(is_array($value) ? json_encode($value) : $value))
            ->implode('&');

        return $secret !== '' && $hmac !== '' && hash_equals(hash_hmac('sha256', $message, $secret), $hmac);
    }

    /**
     * The Client ID of the app that signed a request about this store; every app signs with its own secret.
     *
     * @param  Closure(string $secret): bool  $verify  checks the signature
     */
    public function signingApp(string $shop, Closure $verify): ?string
    {
        return ShopifyConnection::where('shop_domain', $shop)->whereNotNull('client_id')->get()
            ->first(fn (ShopifyConnection $connection) => $verify((string) $connection->client_secret))
            ?->client_id;
    }

    /** HMAC of a webhook body (base64). */
    public function verifyWebhookHmac(string $body, ?string $header, #[SensitiveParameter] string $secret): bool
    {
        return $secret !== '' && $header
            && hash_equals(base64_encode(hash_hmac('sha256', $body, $secret, true)), $header);
    }
}
