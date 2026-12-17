<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SeoAuditIssue extends Model
{
    public const FIX_GENERATING = 'generating';

    public const FIX_READY = 'ready';

    public const FIX_APPLYING = 'applying';

    public const FIX_APPLIED = 'applied';

    public const FIX_FAILED = 'failed';

    public const FIX_REVERTED = 'reverted';

    public const FIX_BUSY = [self::FIX_GENERATING, self::FIX_APPLYING];

    protected $guarded = [];

    protected $casts = [
        'details' => 'array',
        'fix' => 'array',
        'advice' => 'array',
        'fixed_at' => 'datetime',
    ];

    public function audit(): BelongsTo
    {
        return $this->belongsTo(SeoAudit::class, 'seo_audit_id');
    }

    public function page(): BelongsTo
    {
        return $this->belongsTo(SeoAuditPage::class, 'seo_audit_page_id');
    }
}
