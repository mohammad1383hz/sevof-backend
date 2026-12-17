<?php

namespace App\Console\Commands;

use App\Models\Site;
use App\Models\WordpressArticle;
use App\Services\AI\PastArticleRefreshService;
use App\Services\Wp\PastPostsService;
use App\Support\ContentAudit;
use Illuminate\Console\Command;
use Throwable;

/**
 * «آپدیت مقاله‌های گذشته» برای یک سایت، بدون صف: خواندن پست‌ها از وردپرس، بررسی سئو،
 * و (اختیاری) شروع آپدیت پست‌هایی که نیاز دارند. خطای واقعی همین‌جا چاپ می‌شود.
 */
class SyncPastArticlesCommand extends Command
{
    protected $signature = 'past-articles:sync
                            {site : شناسه، توکن یا دامنه‌ی سایت (مثلاً appliancerepair2.com)}
                            {--no-audit : بررسی سئوی متن پست‌ها انجام نشود}
                            {--refresh=0 : آپدیت این تعداد از پست‌های «نیاز به آپدیت» شروع شود (کریدیت کاربر مصرف می‌شود؛ تا کاربر تأیید نکند روی سایت چیزی عوض نمی‌شود)}';

    protected $description = 'خواندن مقاله‌های گذشته‌ی یک سایت وردپرسی، بررسی سئو و شروع آپدیت آن‌ها';

    public function handle(PastPostsService $posts, PastArticleRefreshService $refreshes): int
    {
        $site = $this->findSite((string) $this->argument('site'));

        if (! $site) {
            return self::FAILURE;
        }

        $this->info("سایت #{$site->id} {$site->domain} (کاربر {$site->user_id})");

        try {
            $connection = $posts->resetSync($site);
        } catch (Throwable $e) {
            $this->error($e->getMessage().' (site_connections: status='.($site->connection?->status ?? 'ندارد').', wp_url='.($site->connection?->wp_url ?? '-').')');

            return self::FAILURE;
        }

        $this->line('Connection: '.($connection->wp_url ?? $connection->shop_domain ?? '?').' | plugin '.($connection->plugin_version ?? '-'));

        try {
            $page = 1;
            while (($page = $posts->syncBatch($site, $page)) !== null) {
                $this->line('… '.$connection->fresh()->past_posts_fetched.' پست خوانده شد');
            }
        } catch (Throwable $e) {
            $this->error('خواندن پست‌ها ناموفق: '.$e->getMessage());

            return self::FAILURE;
        }

        $connection->refresh();
        $this->info("خواندن تمام شد: {$connection->past_posts_fetched} از {$connection->past_posts_total} پست.");

        if (! $this->option('no-audit')) {
            // AuditPastPostsJob هم در صف گذاشته شده؛ پست‌هایی که اینجا بررسی شوند را دوباره نمی‌خواند
            while ($posts->auditBatch($site)) {
                $this->line('… بررسی سئو ادامه دارد');
            }
            $this->info('بررسی سئو تمام شد.');
        }

        $all = WordpressArticle::where('site_id', $site->id)->where('managed', false)->get();
        // shortcut: فقط بررسی سئو؛ «فرصت در گوگل» (سرچ کنسول) را صفحه‌ی سایت حساب می‌کند
        $needs = $all->filter(fn (WordpressArticle $p) => $p->editable
            && ContentAudit::needsUpdate(ContentAudit::issues(is_array($p->audit) ? $p->audit : null, (string) $p->title, $p->modified_at ?? $p->published_at)));

        $this->table(['همه', 'قابل ویرایش', 'نیاز به آپدیت'], [[$all->count(), $all->where('editable', true)->count(), $needs->count()]]);

        $limit = max(0, (int) $this->option('refresh'));
        $started = 0;

        foreach ($needs->take($limit) as $post) {
            try {
                $refreshes->startForPost($post);
                $started++;
                $this->line("✓ آپدیت شروع شد: {$post->title}");
            } catch (Throwable $e) {
                $this->warn("✗ {$post->title}: {$e->getMessage()}");
            }
        }

        if ($limit > 0) {
            $this->info("{$started} آپدیت در صف رفت؛ بعد از آماده شدن، کاربر در صفحه‌ی «آپدیت مقاله‌های گذشته» پیش‌نمایش و تأیید می‌کند.");
        }

        return self::SUCCESS;
    }

    protected function findSite(string $key): ?Site
    {
        $key = trim($key);

        if (ctype_digit($key)) {
            $site = Site::find((int) $key);
        } else {
            $domain = preg_replace('#^(https?://)?(www\.)?#i', '', rtrim(strtolower($key), '/'));
            $matches = Site::where('token', $key)->orWhere('domain', $domain)->orWhere('domain', 'www.'.$domain)->get();

            if ($matches->count() > 1) {
                $this->error('چند سایت با این دامنه هست؛ با شناسه اجرا کنید:');
                $this->table(['id', 'user_id', 'domain', 'created_at'], $matches->map(fn ($s) => [$s->id, $s->user_id, $s->domain, $s->created_at])->all());

                return null;
            }

            $site = $matches->first();
        }

        if (! $site) {
            $this->error('سایتی با این شناسه/دامنه پیدا نشد.');
        }

        return $site;
    }
}
