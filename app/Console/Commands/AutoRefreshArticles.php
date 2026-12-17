<?php

namespace App\Console\Commands;

use App\Http\Controllers\Api\PastArticlesController;
use App\Models\AgentSetting;
use App\Models\Article;
use App\Models\ArticleRefresh;
use App\Models\Site;
use App\Models\WordpressArticle;
use App\Services\AI\ArticleRefreshService;
use App\Services\AI\PastArticleRefreshService;
use App\Services\SearchConsoleInsightsService;
use App\Services\SubscriptionService;
use App\Services\Wp\PastPostsService;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * اتوماسیون «ویرایش مقالات»: روزی حداکثر یک مقاله در هر سایت؛ از مقاله‌های یوتیکس (با داده‌ی سرچ کنسول)
 * و پست‌های قدیمی خود سایت («نیاز به آپدیت»)، هر کدام کلیک بیشتری برمی‌گرداند.
 * مستقل از «تولید مقالات» روشن می‌شود. با «انتشار مستقیم» خودش منتشر می‌شود، وگرنه برای تأیید کاربر می‌ماند.
 */
class AutoRefreshArticles extends Command
{
    protected $signature = 'articles:auto-refresh {--dry-run : فقط نشان بده چه مقاله‌ای انتخاب می‌شود}';

    protected $description = 'به‌روزرسانی خودکار مقاله‌ها با داده‌ی سرچ کنسول برای سایت‌هایی که این گزینه را روشن کرده‌اند';

    /** پستی که در این چند روز آپدیت شده (یا آپدیتش ناموفق یا کنار گذاشته شده) دوباره خودکار انتخاب نمی‌شود. */
    protected const PAST_POST_COOLDOWN_DAYS = 90;

    public function handle(SearchConsoleInsightsService $insights, ArticleRefreshService $refreshes, PastArticleRefreshService $pastRefreshes, SubscriptionService $subscriptions): int
    {
        $settings = AgentSetting::query()
            ->where('refresh_enabled', true)
            ->where(fn ($q) => $q->whereNull('last_refresh_run_at')->orWhere('last_refresh_run_at', '<', now()->subHours(20)))
            ->with('site.user')
            ->get();

        foreach ($settings as $setting) {
            $site = $setting->site;
            $user = $site?->user;

            if (! $user || ! $subscriptions->hasActivePaidPlan($user) || ! $subscriptions->hasAvailableCredit($user)) {
                continue;
            }

            if (ArticleRefresh::where('site_id', $site->id)->whereIn('status', ArticleRefresh::OPEN_STATUSES)->exists()) {
                continue;
            }

            $candidate = $insights->refreshCandidates($site, limit: 1)->first();
            $post = $this->pastPostCandidate($site, $insights);
            $usePost = $post && (! $candidate || ($post['potential_clicks'] ?? 0) >= ($candidate['potential_clicks'] ?? 0));

            if (! $candidate && ! $post) {
                continue;
            }

            $this->line($usePost
                ? "site #{$site->id}: past post {$post['id']} (".($post['reason'] ?? 'seo issues').')'
                : "site #{$site->id}: article #{$candidate['id']} ({$candidate['reason']}, ~{$candidate['potential_clicks']} clicks)");

            if ($this->option('dry-run')) {
                continue;
            }

            try {
                $usePost
                    ? $pastRefreshes->startForPost(WordpressArticle::where('site_id', $site->id)->where('token', $post['id'])->firstOrFail(), ArticleRefresh::TRIGGER_AGENT)
                    : $refreshes->start(Article::findOrFail($candidate['id']), ArticleRefresh::TRIGGER_AGENT, $candidate);
            } catch (Throwable $e) {
                $this->warn("site #{$site->id}: {$e->getMessage()}");
            }

            $setting->update(['last_refresh_run_at' => now()]);
        }

        return self::SUCCESS;
    }

    /** اولین پست قدیمیِ قابل ویرایش و «نیاز به آپدیت»، به همان ترتیب صفحه‌ی «آپدیت مقاله‌های گذشته». */
    protected function pastPostCandidate(Site $site, SearchConsoleInsightsService $insights): ?array
    {
        if (! app(PastPostsService::class)->connection($site)) {
            return null;
        }

        return app(PastArticlesController::class)->rows($site, $insights)->first(fn (array $r) => $r['editable'] && $r['needs_update']
            && ! (($r['refresh']['created_at'] ?? null) && Carbon::parse($r['refresh']['created_at'])->gt(now()->subDays(self::PAST_POST_COOLDOWN_DAYS))));
    }
}
