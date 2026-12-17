<?php

namespace App\Models;

use App\Support\PageUrl;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use App\Models\Taxonomy\TaxonomySeoOptimization;

/**
 * یک دسته‌بندی / برند / برچسب سایت، همگام‌شده از افزونه‌ی یوتیکس.
 */
class SiteTaxonomyTerm extends Model
{
    /** taxonomyهایی که پشتیبانی می‌شوند؛ کلید = نام taxonomy در وردپرس. */
    public const LABELS = [
        'product_cat' => 'دسته‌بندی محصولات',
        'product_brand' => 'برند',
        'pwb-brand' => 'برند',
        'yith_product_brand' => 'برند',
        'product_tag' => 'برچسب محصول',
        'category' => 'دسته‌بندی مطالب',
        'post_tag' => 'برچسب مطالب',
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
