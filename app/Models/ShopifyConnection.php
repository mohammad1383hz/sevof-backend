<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ShopifyConnection extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['access_token', 'refresh_token'];

    protected function casts(): array
    {
        return [
            'access_token' => 'encrypted',
            'past_posts_synced_at' => 'datetime',
            'past_posts_sync_started_at' => 'datetime',
            'refresh_token' => 'encrypted',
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

    /** The usable connection of a store (the latest one if several Sevof sites were connected to it). */
    public static function currentForShop(string $shop): ?self
    {
        return static::where('shop_domain', $shop)
            ->latest('id')
            ->get()
            ->first(fn (self $connection) => $connection->isConnected() && $connection->site);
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
