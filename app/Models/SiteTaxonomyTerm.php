<?php

namespace App\Models;

use App\Support\PageUrl;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use App\Models\Taxonomy\TaxonomySeoOptimization;

/**
 * A site category / brand / tag, synced from the Sevof Connector plugin (WordPress)
 * or from the store's collections (Shopify, taxonomy "shopify_collection").
 */
class SiteTaxonomyTerm extends Model
{
    /** Supported taxonomies; key = WordPress taxonomy name (or shopify_collection). */
    public const LABELS = [
        'shopify_collection' => 'Collections',
        'product_cat' => 'Product categories',
        'product_brand' => 'Brand',
        'pwb-brand' => 'Brand',
        'yith_product_brand' => 'Brand',
        'product_tag' => 'Product tag',
        'category' => 'Post categories',
        'post_tag' => 'Post tag',
    ];

    protected $guarded = [];

    protected $casts = [
        'synced_at' => 'datetime',
        'items_count' => 'integer',
        'external_id' => 'integer',
        'parent_external_id' => 'integer',
    ];

    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    public function optimizations(): HasMany
    {
        return $this->hasMany(TaxonomySeoOptimization::class);
    }

    public function label(): string
    {
        return self::LABELS[$this->taxonomy] ?? $this->taxonomy;
    }

    /** Same key Search Console uses for this URL (for page stats and queries). */
    public function pageHash(): ?string
    {
        return PageUrl::hash($this->url);
    }
}
