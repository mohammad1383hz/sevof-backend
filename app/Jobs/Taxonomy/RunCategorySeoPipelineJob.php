<?php

namespace App\Jobs\Taxonomy;

use App\Models\Taxonomy\TaxonomySeoOptimization;
use App\Services\Taxonomy\CategorySeoPipelineService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class RunCategorySeoPipelineJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /** هر دسته یک فراخوانی AI طولانی است؛ تکه‌های کوچک از timeout صف جلو می‌زنند. */
    public const CHUNK = 3;

    // مثل RunPageProductSeoPipelineJob: timeout باید زیر retry_after اتصال redis-background (۹۶۰) بماند،
    // وگرنه job هم‌زمان دوباره اجرا می‌شد و failed() موارد در حال پردازش را «ناموفق» علامت می‌زد.
    public int $timeout = 900;
    public int $tries = 1;
    public bool $failOnTimeout = true;

    /**
     * @param  list<int>  $optimizationIds
     */
    public function __construct(public array $optimizationIds)
    {
        $this->onConnection('redis-background');
        $this->onQueue('products');
    }

    public function handle(CategorySeoPipelineService $pipeline): void
    {
        $pipeline->run($this->optimizationIds);
    }

    public function failed(\Throwable $e): void
    {
        TaxonomySeoOptimization::whereIn('id', $this->optimizationIds)
            ->whereIn('status', [TaxonomySeoOptimization::STATUS_PENDING, TaxonomySeoOptimization::STATUS_ANALYZING])
            ->update([
                'status' => TaxonomySeoOptimization::STATUS_FAILED,
                'error' => mb_substr($e->getMessage(), 0, 500),
            ]);
    }
}
