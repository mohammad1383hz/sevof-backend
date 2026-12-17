<?php

namespace App\Jobs;

use App\Models\Article;
use App\Services\Wp\InboundLinkService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;

/** چند دقیقه بعد از انتشار مقاله: لینک از پست‌های قدیمی و مرتبط سایت به آن (InboundLinkService). */
class AddInboundLinksJob implements ShouldQueue
{
    use Queueable;

    // هر لینک روی سایت نوشته می‌شود؛ تکرار خودکار ممکن است دوباره بنویسد
    public int $tries = 1;

    public int $timeout = 300;

    public function __construct(public int $articleId, public bool $allowAi = true) {}

    public function handle(InboundLinkService $links): void
    {
        $article = Article::with(['site.user', 'idea.relatedLinks'])->find($this->articleId);

        // یک بار برای هر مقاله؛ انتشار دوباره (به‌روزرسانی) لینک تازه نمی‌سازد
        if (! $article || ! Cache::add('inbound-links:article:'.$article->id, true, now()->addDays(60))) {
            return;
        }

        $links->run($article, $this->allowAi);
    }
}
