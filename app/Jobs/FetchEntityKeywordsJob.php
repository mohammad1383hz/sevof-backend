<?php

namespace App\Jobs;

use App\Models\EntityKeyword;
use App\Models\Site;
use App\Services\Research\EntityKeywordSuggestionService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class FetchEntityKeywordsJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;
    public int $timeout = 150;

    public function __construct(
        public Site $site,
        public int $batch,
        public string $mode = 'trend_opportunities',
        public string $prompt = '',
        public ?string $entityName = null,
        public ?string $entityScope = null,
    ) {}

    public function handle(EntityKeywordSuggestionService $service): void
    {
        try {
            $this->site->update([
                'idea_generation_status' => 'connecting_sources',
                'idea_generation_error'  => null,
            ]);

            // فقط Entityهایی که هنوز کلمه‌ی کلیدی ندارند؛ اگر همه دارند، هیچ هزینه‌ای (JustSerp/AI) نمی‌شود.
            app()->bind('current_ai_user', fn () => $this->site->user);
            $service->fillMissing($this->site, $this->entityName, $this->entityScope);

            $this->site->update(['idea_generation_status' => 'analyzing_keywords']);

            GenerateArticleIdeasJob::dispatch(
                $this->site,
                $this->batch,
                $this->mode,
                $this->prompt,
                $this->entityName,
                $this->entityScope,
            );
        } catch (Throwable $exception) {
            report($exception);
            $this->site->update(['idea_generation_error' => $exception->getMessage()]);
        }
    }
}
