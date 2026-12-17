<?php

namespace App\Console\Commands;

use App\Jobs\AgentWP\RunAgentArticleGenerationJob;
use App\Models\AgentSetting;
use App\Models\Article;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * دورِ اتوماسیونی که دیسپچ شد ولی به هر دلیلی (شکست تولید ایده، خطای صف، مقاله‌ی failed) مقاله‌ای نساخت،
 * بی‌صدا دوباره اجرا می‌شود تا کاربر تا دور بعد بی‌مقاله نماند.
 */
class CatchUpMissedAutopilotArticles extends Command
{
    protected $signature = 'autopilot:catch-up
                            {--site= : فقط همین سایت، فوری و بدون مهلت/سقف تلاش}
                            {--dry-run : فقط نشان بده}';

    protected $description = 'اجرای دوباره‌ی دورهای اتوماسیون که مقاله‌ای نساختند';

    /** مهلت تا اولین تلاش دوباره؛ ساخت یک مقاله حدود ۲۰ دقیقه طول می‌کشد */
    protected const GRACE_MINUTES = 90;

    protected const MAX_ATTEMPTS = 3;

    public function handle(): int
    {
        $siteId = $this->option('site');

        $settings = AgentSetting::query()
            ->where('agent_enabled', true)
            ->whereNotNull('last_articles_run_at')
            ->when($siteId, fn ($q) => $q->where('site_id', $siteId))
            ->when(! $siteId, fn ($q) => $q->where('last_articles_run_at', '<=', now()->subMinutes(self::GRACE_MINUTES)))
            ->with('site')
            ->get();

        foreach ($settings as $setting) {
            $site = $setting->site;
            if (! $site) {
                continue;
            }

            $wanted = max(1, $setting->daily_article_limit ?? 1);
            $made = Article::where('website_id', $site->id)
                ->where('source', Article::SOURCE_AGENT)
                ->where('created_at', '>=', $setting->last_articles_run_at)
                ->where('status', '!=', Article::STATUS_FAILED)
                ->count();
            $missing = $siteId ? $wanted : $wanted - $made;

            if ($missing <= 0) {
                continue;
            }

            $key = "autopilot-catchup:{$setting->id}:{$setting->last_articles_run_at->timestamp}";
            $attempts = (int) Cache::get($key, 0);

            if (! $siteId && ($attempts >= self::MAX_ATTEMPTS || Cache::has("autopilot:no-ideas:{$site->id}"))) {
                continue;
            }

            $this->info("site #{$site->id}: {$made}/{$wanted} made since {$setting->last_articles_run_at} → dispatching {$missing} (attempt ".($attempts + 1).')');

            if ($this->option('dry-run')) {
                continue;
            }

            Cache::put($key, $attempts + 1, now()->addDays(7));
            Log::warning('Autopilot: catch-up dispatch', [
                'site_id' => $site->id,
                'setting_id' => $setting->id,
                'made' => $made,
                'wanted' => $wanted,
                'attempt' => $attempts + 1,
            ]);

            for ($i = 0; $i < $missing; $i++) {
                RunAgentArticleGenerationJob::dispatch($site, $setting)->onConnection('redis-background');
            }
        }

        return self::SUCCESS;
    }
}
