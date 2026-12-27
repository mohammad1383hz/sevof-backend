<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ShopifyConnection extends Model
{
    /** Product and collection features on a store whose app has only read_content/write_content. */
    public const BLOG_ONLY_MESSAGE = 'Your Shopify app only has blog access. Add the product and file permissions to it in Shopify, release a new version and reconnect.';

    public const OWN_APP_NEEDED_MESSAGE = 'The Sevof one-click app is no longer available. Connect this store with your own Shopify app to keep publishing.';

    protected $guarded = ['id'];

    protected $hidden = ['access_token', 'refresh_token', 'client_secret'];

    protected function casts(): array
    {
        return [
            'access_token' => 'encrypted',
            'past_posts_synced_at' => 'datetime',
            'past_posts_sync_started_at' => 'datetime',
            'refresh_token' => 'encrypted',
            'client_secret' => 'encrypted',
            'installed_at' => 'datetime',
            'token_expires_at' => 'datetime',
            'refresh_token_expires_at' => 'datetime',
            'auto_publish' => 'boolean',
        ];
    }

    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    public function isConnected(): bool
    {
        return $this->status === 'connected' && $this->shop_domain && $this->access_token;
    }

    /** Byline of new articles when the merchant didn't choose one: the store's own name. */
    public function defaultAuthor(): string
    {
        return $this->shop_name ?: (string) config('app.name', 'Sevof');
    }

    /** False only for stores connected through the former one-click Sevof app: they have to enter their own app once. */
    public function usesOwnApp(): bool
    {
        return (string) $this->client_id !== '';
    }

    /** @return array{client_id: string, client_secret: string} the app this store's tokens belong to */
    public function appCredentials(): array
    {
        return ['client_id' => (string) $this->client_id, 'client_secret' => (string) $this->client_secret];
    }

    /** Whether the merchant granted a scope. write_x includes read_x; old rows without a stored list are trusted. */
    public function can(string $scope): bool
    {
        $granted = array_filter(array_map('trim', explode(',', (string) $this->scopes)));

        return $granted === []
            || in_array($scope, $granted, true)
            || in_array(preg_replace('/^read_/', 'write_', $scope), $granted, true);
    }

    /**
     * Every finished article goes live by itself. Choosing "draft" in the Sevof automation settings
     * turns this off too, so an explicit draft choice never ends up published.
     */
    public function autoPublishes(): bool
    {
        return $this->isConnected() && $this->auto_publish
            && AgentSetting::where('site_id', $this->site_id)->value('default_publish_status') === 'publish';
    }

    /** Public storefront origin (primary domain), e.g. https://shop.example.com */
    public function storefrontUrl(): string
    {
        return rtrim($this->shop_url ?: 'https://'.$this->shop_domain, '/');
    }
}
