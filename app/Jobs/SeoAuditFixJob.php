<?php

namespace App\Jobs;

use App\Models\SeoAuditIssue;
use App\Services\SeoAudit\SeoAuditFixService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Str;
use Throwable;

/** ساخت پیشنهاد، اعمال روی سایت یا برگرداندن رفع یک ایراد «سئو دکتر». */
class SeoAuditFixJob implements ShouldQueue
{
    use Queueable;

    // هر بار انتظار برای قفل (releaseAfter) یک تلاش حساب می‌شود؛ با ۱ تلاش، Job دومی که روی همان صفحه
    // منتظر می‌ماند شکست می‌خورد. خود کار فقط یک بار اجرا می‌شود (maxExceptions / failOnTimeout).
    public int $tries = 40;

    public int $maxExceptions = 1;

    public bool $failOnTimeout = true;

    public int $timeout = 200;

    public function __construct(public int $issueId, public string $action = 'generate') {}

    public function middleware(): array
    {
        // دو تغییر هم‌زمان روی یک نوشته نباید هم را پاک کنند؛ صبر می‌کند و بعد اجرا می‌شود
        $fix = (array) SeoAuditIssue::find($this->issueId)?->fix;
        $lock = $fix['lock'] ?? (isset($fix['post_id']) ? 'post-'.$fix['post_id'] : 'issue-'.$this->issueId);

        return [(new WithoutOverlapping('seo-audit-fix-'.$lock))->releaseAfter(15)->expireAfter($this->timeout + 30)];
    }

    public function handle(SeoAuditFixService $fixes): void
    {
        $issue = SeoAuditIssue::find($this->issueId);

        if (! $issue) {
            return;
        }

        if ($this->action === 'advise') {
            try {
                $fixes->advise($issue);
            } catch (Throwable $e) {
                $this->markFailed($issue, $e->getMessage());
            }

            return;
        }

        try {
            $fixes->{match ($this->action) {
                'apply' => 'apply',
                'revert' => 'revert',
                default => 'generate',
            }}($issue);
        } catch (Throwable $e) {
            $this->markFailed($issue, $e->getMessage());
        }
    }

    /** Job از دست رفت (تمام شدن تلاش‌ها یا زمان): وضعیت ایراد نباید برای همیشه «در حال کار» بماند. */
    public function failed(?Throwable $exception): void
    {
        $issue = SeoAuditIssue::find($this->issueId);

        if ($issue) {
            $this->markFailed($issue, 'The job did not finish; please try again.');
        }
    }

    protected function markFailed(SeoAuditIssue $issue, string $message): void
    {
        if ($this->action === 'advise') {
            $issue->update(['advice' => ['status' => 'failed', 'error' => Str::limit($message, 600)]]);

            return;
        }

        $issue->update([
            'fix_status' => match ($this->action) {
                'apply' => SeoAuditIssue::FIX_READY,
                'revert' => SeoAuditIssue::FIX_APPLIED,
                default => SeoAuditIssue::FIX_FAILED,
            },
            'fix_error' => Str::limit($message, 600),
        ]);
    }
}
