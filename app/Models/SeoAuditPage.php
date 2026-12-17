<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SeoAuditPage extends Model
{
    protected $guarded = [];

    protected $casts = [
        'in_sitemap' => 'boolean',
        'redirects' => 'array',
        'data' => 'array',
        'fetched_at' => 'datetime',
    ];

    public function audit(): BelongsTo
    {
        return $this->belongsTo(SeoAudit::class, 'seo_audit_id');
    }

    public function issues(): HasMany
    {
        return $this->hasMany(SeoAuditIssue::class);
    }

    /** صفحه‌ی HTML سالم (۲۰۰) که بررسی محتوایی روی آن معنی دارد. */
    public function isHtmlOk(): bool
    {
        return $this->status_code === 200 && is_array($this->data) && isset($this->data['title_tags']);
    }
}
