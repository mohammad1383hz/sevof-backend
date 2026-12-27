<?php

namespace App\Services\Shopify;

use App\Models\ShopifyConnection;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Keeps the expiring offline access token of a store fresh.
 * Docs: https://shopify.dev/docs/apps/build/authentication-authorization/access-tokens/offline-access-tokens
 */
class ShopifyTokenService
{
    /** Refresh a little early so a token never expires between the check and the request. */
    private const EARLY_MINUTES = 5;

    /** A token that is valid now. Refreshes it when needed; one refresh at a time per store. */
    public function accessToken(ShopifyConnection $connection): string
    {
        if (! $this->isExpiring($connection)) {
            return (string) $connection->access_token;
        }

        try {
            return Cache::lock("shopify:token:{$connection->id}", 40)->block(30, function () use ($connection) {
                // Another worker may have refreshed it while we waited.
                $connection->refresh();

                if ($this->isExpiring($connection)) {
                    $this->refresh($connection);
                }

                return (string) $connection->access_token;
            });
        } catch (LockTimeoutException) {
            throw new ShopifyApiException('Shopify access is being renewed. Please try again.', 503);
        }
    }

    /** Refresh tokens die after 90 days without use; renew the ones of quiet stores well before that. */
    public function refreshIdle(): void
    {
        ShopifyConnection::where('status', 'connected')
            ->whereNotNull('refresh_token')
            ->where('refresh_token_expires_at', '<', now()->addDays(30))
            ->each(function (ShopifyConnection $connection) {
                try {
                    $this->accessToken($connection);
                } catch (Throwable $e) {
                    Log::warning('shopify.token_refresh_failed', ['connection_id' => $connection->id, 'error' => $e->getMessage()]);
                }
            });
    }

    /** Columns to store from an access-token response (authorization code or refresh). */
    public static function attributes(array $response): array
    {
        $expiresIn = (int) ($response['expires_in'] ?? 0);
        $refreshExpiresIn = (int) ($response['refresh_token_expires_in'] ?? 0);

        return [
            'access_token' => (string) ($response['access_token'] ?? ''),
            'refresh_token' => $response['refresh_token'] ?? null,
            'token_expires_at' => $expiresIn > 0 ? now()->addSeconds($expiresIn) : null,
            'refresh_token_expires_at' => $refreshExpiresIn > 0 ? now()->addSeconds($refreshExpiresIn) : null,
        ];
    }

    private function isExpiring(ShopifyConnection $connection): bool
    {
        return $connection->token_expires_at !== null
            && $connection->token_expires_at->lte(now()->addMinutes(self::EARLY_MINUTES));
    }

    private function refresh(ShopifyConnection $connection): void
    {
        if (! $connection->usesOwnApp()) {
            $connection->update(['last_error' => ShopifyConnection::OWN_APP_NEEDED_MESSAGE]);

            throw new ShopifyApiException(ShopifyConnection::OWN_APP_NEEDED_MESSAGE, 401);
        }

        $approvedAt = $connection->installed_at;

        try {
            $response = Http::asJson()->acceptJson()->timeout(20)
                ->post("https://{$connection->shop_domain}/admin/oauth/access_token", $connection->appCredentials() + [
                    'grant_type' => 'refresh_token',
                    'refresh_token' => (string) $connection->refresh_token,
                ]);
        } catch (ConnectionException $e) {
            throw new ShopifyApiException('Could not reach Shopify: '.$e->getMessage());
        }

        // The merchant approved the app again meanwhile: this answer is about the old token, keep the new one.
        if (($latest = $connection->fresh()) && $latest->installed_at?->ne($approvedAt ?? now()->addYear())) {
            $connection->refresh();

            return;
        }

        if ($response->successful() && $response->json('access_token')) {
            // The scope list is included, so permissions the merchant added or removed since are noticed here.
            $connection->update(self::attributes((array) $response->json())
                + ['last_error' => null]
                + array_filter(['scopes' => (string) $response->json('scope')]));

            return;
        }

        // Only a rejected refresh token is final; 429 and 5xx are worth another try later.
        if (in_array($response->status(), [400, 401, 403], true)) {
            $connection->update(['last_error' => 'Shopify access expired. Please reconnect the store.']);

            throw new ShopifyApiException('Shopify access expired. Please reconnect the store.', 401);
        }

        throw new ShopifyApiException("Shopify could not renew access (HTTP {$response->status()}).", $response->status());
    }
}
