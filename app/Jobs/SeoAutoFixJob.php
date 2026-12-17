<?php

namespace App\Jobs;

use App\Models\SeoAudit;
use App\Services\SeoAudit\SeoAutoFixService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;

/** ایجنت «رفع همه با یک کلیک» (یا «برگرداندن همه»)؛ اگر کار مانده، Job بعدی را خودش در صف می‌گذارد. */
class SeoAutoFixJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 380;

    public function __construct(public int $auditId, public string $action = 'run')
    {
        $this->onConnection('redis-background')->onQueue('interactive'); // worker جدای کاربران؛ پشت کارهای زمان‌بندی‌شده نمی‌ماند
    }

    public function middleware(): array
    {
        return [(new WithoutOverlapping('seo-autofix-'.$this->auditId))->expireAfter($this->timeout + 30)->dontRelease()];
    }

    public function handle(SeoAutoFixService $agent): void
    {
        $audit = SeoAudit::find($this->auditId);

        if (! $audit) {
            return;
        }

        if ($this->action === 'revert') {
            $agent->revertAll($audit);

            return;
        }

        // با تأخیر، تا قفل همین Job اول آزاد شود (وگرنه Job بعدی دور ریخته می‌شود و ایجنت گیر می‌کند)
        if (($wait = $agent->runBatch($audit)) !== null) {
            self::dispatch($this->auditId)->delay(now()->addSeconds($wait));
        }
    }

    public function failed(?\Throwable $exception): void
    {
        $audit = SeoAudit::find($this->auditId);

        if ($audit && in_array($audit->autofix['status'] ?? null, ['running', 'reverting'], true)) {
            $state = (array) $audit->autofix;
            $state['status'] = 'failed';
            $state['error'] = mb_substr((string) $exception?->getMessage(), 0, 500);
            $audit->update(['autofix' => $state]);
        }
    }
}
