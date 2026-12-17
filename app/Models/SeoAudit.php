<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** یک اسکن کامل سئوی سایت («سئو دکتر»). پیدا کردن ایرادها رایگان است؛ فقط رفعشان کریدیت می‌خواهد. */
class SeoAudit extends Model
{
    public const STATUS_QUEUED = 'queued';

    public const STATUS_CRAWLING = 'crawling';

    public const STATUS_ANALYZING = 'analyzing';

    public const STATUS_DONE = 'done';

    public const STATUS_FAILED = 'failed';

    public const RUNNING = [self::STATUS_QUEUED, self::STATUS_CRAWLING, self::STATUS_ANALYZING];

    protected $guarded = [];

    protected $casts = [
        'site_checks' => 'array',
        'summary' => 'array',
        'autofix' => 'array',
        'started_at' => 'datetime',
        'finished_at' => 'datetime',
    ];

    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    public function pages(): HasMany
    {
        return $this->hasMany(SeoAuditPage::class);
    }

    public function issues(): HasMany
    {
        return $this->hasMany(SeoAuditIssue::class);
    }

    public function isRunning(): bool
    {
        return in_array($this->status, self::RUNNING, true);
    }
}
