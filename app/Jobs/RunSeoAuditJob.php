<?php

namespace App\Jobs;

use App\Models\SeoAudit;
use App\Services\SeoAudit\SeoAuditService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;

/** یک قدم از اسکن «سئو دکتر»؛ اگر کار مانده، Job بعدی را خودش در صف می‌گذارد. */
class RunSeoAuditJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    // هر قدم بعد از ۱۵۰ ثانیه کار را به Job بعدی می‌سپارد
    public int $timeout = 380;

    public function __construct(public int $auditId)
    {
        $this->onConnection('redis-background')->onQueue('interactive'); // worker جدای کاربران؛ پشت کارهای زمان‌بندی‌شده نمی‌ماند
    }

    public function middleware(): array
    {
        return [(new WithoutOverlapping('seo-audit-'.$this->auditId))->expireAfter($this->timeout + 30)->dontRelease()];
    }

    public function handle(SeoAuditService $audits): void
    {
        $audit = SeoAudit::find($this->auditId);

        // با تأخیر: اگر Job بعدی پیش از آزاد شدن قفل همین Job برداشته شود، WithoutOverlapping آن را دور می‌ریزد و اسکن گیر می‌کند
        if ($audit && $audits->step($audit)) {
            self::dispatch($this->auditId)->delay(now()->addSeconds(5));
        }
    }

    public function failed(?\Throwable $exception): void
    {
        SeoAudit::whereKey($this->auditId)->whereIn('status', SeoAudit::RUNNING)->update([
            'status' => SeoAudit::STATUS_FAILED,
            'error' => 'The scan did not finish: '.mb_substr((string) $exception?->getMessage(), 0, 500),
            'finished_at' => now(),
        ]);
    }
}
