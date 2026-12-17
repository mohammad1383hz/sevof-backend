<?php

namespace App\Models\Taxonomy;

use App\Models\Concerns\HasPublicToken;
use App\Models\Site;
use App\Models\SiteTaxonomyTerm;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * نتیجه‌ی نوشتن متن سئوی یک دسته‌بندی/برند: از صف تا انتشار روی سایت.
 * عمداً هم‌شکل PageProductSeoOptimization است تا فلو (تولید → پیش‌نمایش → تأیید → انتشار) یکی باشد.
 */
class TaxonomySeoOptimization extends Model
{
    use HasPublicToken;

    public const STATUS_PENDING = 'pending';
    public const STATUS_ANALYZING = 'analyzing';
    public const STATUS_READY = 'ready';
    public const STATUS_APPROVED = 'approved';
    public const STATUS_PUBLISHED = 'published';
    public const STATUS_FAILED = 'failed';

    /** فیلدهای قابل تولید/تأیید (ترتیب = ترتیب نمایش در فرانت). */
    public const FIELDS = [
        'intro',
        'description',
        'faq',
        'seo_title',
        'meta_description',
        'focus_keyword',
    ];

    protected $guarded = [];

    protected $casts = [
        'missing_fields' => 'array',
        'queries' => 'array',
        'result' => 'array',
        'approved_fields' => 'array',
        'published_at' => 'datetime',
        'last_synced_at' => 'datetime',
    ];

    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    public function term(): BelongsTo
    {
        return $this->belongsTo(SiteTaxonomyTerm::class, 'site_taxonomy_term_id');
    }
}
