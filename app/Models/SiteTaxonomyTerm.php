<?php

namespace App\Models;

use App\Support\PageUrl;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use App\Models\Taxonomy\TaxonomySeoOptimization;

/**
 * A site category / brand / tag, synced from the Sevof Connector plugin.
 */
class SiteTaxonomyTerm extends Model
{
    /** Supported taxonomies; key = WordPress taxonomy name. */
    public const LABELS = [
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

    /** کلید یکسان با سرچ کنسول برای همین آدرس (برای آمار و کوئری‌های صفحه). */
    public function pageHash(): ?string
    {
        return PageUrl::hash($this->url);
    }
}
