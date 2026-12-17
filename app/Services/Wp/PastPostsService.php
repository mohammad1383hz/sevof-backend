<?php

namespace App\Services\Wp;

use App\Exceptions\SiteUnreachableException;
use App\Exceptions\WordPressPluginOutdatedException;
use App\Jobs\AuditPastPostsJob;
use App\Jobs\SyncPastPostsJob;
use App\Models\Site;
use App\Models\Article;
use App\Models\ProductArticle;
use App\Models\SiteConnection;
use App\Models\ShopifyConnection;
use App\Services\Shopify\ShopifyApiException;
use App\Services\Shopify\ShopifyClient;
use App\Models\WordpressArticle;
use App\Support\ContentAudit;
use App\Support\RefreshBlocks;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * The site's own past posts (not written by Sevof): WordPress through the Sevof Connector plugin
 * (every request is signed), Shopify blog articles through the Admin API. List, read the full content and update.
 */
class PastPostsService
{
    public const MIN_PLUGIN_VERSION = '1.0.0';

    /** Site banner in past-post updates (the plugin swaps the banner marker for the banner itself). */
    public const BANNER_MIN_VERSION = '1.1.0';

    protected const PATH = '/index.php?rest_route=/sevof-connector/v1/existing-posts';

    protected const SIGNING_PATH = 'sevof-connector/v1/existing-posts';

    /** Smaller pages = lighter responses, less exposed to site timeouts. */
    protected const PER_PAGE = 25;

    /** حداکثر ۵۰۰۰ پست. */
    protected const MAX_PAGES = 200;

    /** هر Job حداکثر این‌قدر کار می‌کند و بقیه را به Job بعدی می‌سپارد (زیر سقف زمان صف). */
    protected const BATCH_SECONDS = 150;

    public function __construct(protected ArticlePublishService $publisher) {}

    /** The WordPress connection, else the Shopify store (blog articles are read and written through the Admin API). */
    public function connection(Site $site): SiteConnection|ShopifyConnection|null
    {
        $connection = $site->connection;

        if ($connection && $connection->isConnected() && $connection->wp_url) {
            return $connection;
        }

        $shopify = $site->shopifyConnection;

        return $shopify && $shopify->isConnected() ? $shopify : null;
    }

    /**
     * شروع خواندن همه‌ی پست‌های منتشرشده‌ی غیر یوتیکس. کار در چند Job پشت سر هم انجام می‌شود
     * (هر کدام چند صفحه)، تا سایت‌های بزرگ یا کند هم به سقف زمان صف نخورند و نیمه‌کاره نمانند.
     */
    public function startSync(Site $site): void
    {
        $this->resetSync($site);

        SyncPastPostsJob::dispatch($site->id, 1);
    }

    /**
     * عنوان همه‌ی پست‌های سایت باید همیشه در دسترس باشد تا ایده‌ی تکراری ساخته نشود؛ بعد از اتصال و هر شب.
     * فقط اگر افزونه این مسیر را دارد، در حال خواندن نیست و در این بازه خوانده نشده.
     */
    public function syncIfStale(Site $site, int $delaySeconds = 0, int $staleHours = 20): bool
    {
        $connection = $this->connection($site);

        if (! $connection
            || ($connection instanceof SiteConnection && version_compare((string) $connection->plugin_version, self::MIN_PLUGIN_VERSION, '<'))
            || (in_array($connection->past_posts_sync_status, ['queued', 'syncing'], true) && $connection->updated_at?->gt(now()->subHour()))
            || $connection->past_posts_synced_at?->gt(now()->subHours($staleHours))) {
            return false;
        }

        $this->resetSync($site);
        SyncPastPostsJob::dispatch($site->id, 1)->delay(now()->addSeconds($delaySeconds));

        return true;
    }

    /** وضعیت خواندن را از صفر می‌کند (برای Job یا دستور artisan که خودش syncBatch را صدا می‌زند). */
    public function resetSync(Site $site): SiteConnection|ShopifyConnection
    {
        $connection = $this->connection($site) ?? throw new RuntimeException('The site is not connected.');
        $connection->update([
            'past_posts_sync_status' => 'queued',
            'past_posts_sync_error' => null,
            'past_posts_sync_started_at' => now(),
            'past_posts_total' => null,
            'past_posts_fetched' => 0,
        ]);

        return $connection;
    }

    /**
     * یک دسته از صفحه‌ها را می‌خواند و ذخیره می‌کند.
     *
     * @return int|null صفحه‌ی بعدی برای Job بعد، یا null یعنی همه خوانده شد
     */
    public function syncBatch(Site $site, int $fromPage): ?int
    {
        $connection = $this->connection($site) ?? throw new RuntimeException('The site is not connected.');
        $connection->update(['past_posts_sync_status' => 'syncing']);
        $startedAt = microtime(true);
        $page = $fromPage;

        try {
            do {
                $body = $connection instanceof ShopifyConnection
                    ? $this->shopifyPage($site, $connection, $page)
                    : $this->requestWithRetry($connection, self::PATH.'&page='.$page.'&per_page='.self::PER_PAGE);
                $items = collect((array) ($body['items'] ?? []));
                $rows = $items
                    ->filter(fn ($item) => is_array($item) && ! empty($item['id']) && ! empty($item['link']) && self::isArticle($item))
                    ->map(fn (array $item) => $this->row($site, $item));

                Log::info('Past posts sync page', [
                    'site_id' => $site->id,
                    'page' => $page,
                    'received' => $items->count(),
                    'kept' => $rows->count(),
                    'skipped' => $items->reject(fn ($item) => is_array($item) && self::isArticle($item))
                        ->map(fn ($item) => ['type' => $item['post_type'] ?? null, 'link' => $item['link'] ?? null])->values()->take(20)->all(),
                    'total' => $body['total'] ?? null,
                    'pages' => $body['pages'] ?? null,
                    'diagnostics' => $body['diagnostics'] ?? 'plugin < 1.9.7',
                ]);

                if ($rows->isNotEmpty()) {
                    WordpressArticle::upsert(
                        $rows->values()->all(),
                        ['site_id', 'wp_post_id'],
                        ['title', 'url', 'published_at', 'modified_at', 'word_count', 'editable', 'not_editable_reason', 'managed', 'plugin_synced_at', 'updated_at'],
                    );
                }

                $pages = min((int) ($body['pages'] ?? 1), self::MAX_PAGES);
                $connection->update([
                    'past_posts_total' => min((int) ($body['total'] ?? 0), self::MAX_PAGES * self::PER_PAGE),
                    'past_posts_fetched' => (int) $connection->past_posts_fetched + $rows->count(),
                ]);
                $page++;
            } while ($page <= $pages && microtime(true) - $startedAt < self::BATCH_SECONDS);

            if ($page <= $pages) {
                return $page;
            }

            $this->finishSync($site, $connection);

            return null;
        } catch (Throwable $e) {
            $connection->update([
                'past_posts_sync_status' => $e instanceof WordPressPluginOutdatedException ? 'outdated' : 'failed',
                'past_posts_sync_error' => Str::limit($e->getMessage(), 1000),
            ]);

            throw $e;
        }
    }

    /** پستی که در این دور دیده نشد (حذف یا پیش‌نویس شده) از فهرست کنار می‌رود ولی پاک نمی‌شود. */
    protected function finishSync(Site $site, SiteConnection|ShopifyConnection $connection): void
    {
        $startedAt = $connection->past_posts_sync_started_at ?? now()->subDay();

        WordpressArticle::where('site_id', $site->id)
            ->where('managed', false)
            ->where(fn ($q) => $q->whereNull('plugin_synced_at')->orWhere('plugin_synced_at', '<', $startedAt))
            ->update(['managed' => null]);

        $connection->update(['past_posts_sync_status' => 'done', 'past_posts_synced_at' => now(), 'past_posts_sync_error' => null]);

        // متن پست‌ها در فهرست نیست؛ بررسی لینک داخلی و تاریخ‌ها در پس‌زمینه یکی‌یکی انجام می‌شود
        AuditPastPostsJob::dispatch($site->id);
    }

    /** بررسی سئوی متن پست (لینک داخلی، سال‌های قدیمی، طول) روی همان ردیف ذخیره می‌شود. */
    public function storeAudit(WordpressArticle $post, array $remote, ?string $siteDomain): array
    {
        $audit = ContentAudit::audit((string) ($remote['content'] ?? ''), RefreshBlocks::HTML, $siteDomain);
        $post->update(['audit' => $audit, 'audited_at' => now()]);

        return $audit;
    }

    /**
     * یک دسته از پست‌هایی که هنوز بررسی نشده‌اند یا بعد از بررسی در وردپرس ویرایش شده‌اند.
     *
     * @return bool پست دیگری برای بررسی مانده است
     */
    public function auditBatch(Site $site, int $limit = 20): bool
    {
        $connection = $this->connection($site);

        if (! $connection) {
            return false;
        }

        $posts = WordpressArticle::where('site_id', $site->id)
            ->where('managed', false)
            ->where('editable', true)
            ->where(fn ($q) => $q->whereNull('audited_at')->orWhereColumn('audited_at', '<', 'modified_at'))
            ->orderBy('id')
            ->limit($limit)
            ->get();
        $startedAt = microtime(true);

        foreach ($posts as $post) {
            try {
                $this->storeAudit($post, $this->fetch($connection, (int) $post->wp_post_id), $site->domain);
            } catch (WordPressPluginOutdatedException) {
                return false;
            } catch (Throwable) {
                // تا ویرایش بعدی پست دوباره امتحان نمی‌شود؛ نتیجه «نامعلوم» می‌ماند
                $post->update(['audited_at' => now()]);
            }

            if (microtime(true) - $startedAt > self::BATCH_SECONDS) {
                return true;
            }
        }

        return $posts->count() === $limit;
    }

    /** A transient network error is retried once; an outdated plugin is reported right away. */
    protected function requestWithRetry(SiteConnection $connection, string $path): array
    {
        try {
            return $this->request($connection, 'GET', $path, self::SIGNING_PATH);
        } catch (WordPressPluginOutdatedException $e) {
            throw $e;
        } catch (Throwable) {
            sleep(3);

            return $this->request($connection, 'GET', $path, self::SIGNING_PATH);
        }
    }

    /** متن خام و عنوان/توضیح گوگل فعلی یک پست. */
    public function fetch(SiteConnection|ShopifyConnection $connection, int $wpPostId): array
    {
        if ($connection instanceof ShopifyConnection) {
            try {
                return $this->shopifyPost($connection, $this->shopifyArticle(new ShopifyClient($connection), $wpPostId));
            } catch (ShopifyApiException $e) {
                throw new RuntimeException($e->isNotFound() ? 'This article is no longer in the Shopify store.' : 'Could not reach Shopify: '.Str::limit($e->getMessage(), 300));
            }
        }

        return $this->request($connection, 'GET', self::PATH.'/'.$wpPostId, self::SIGNING_PATH.'/'.$wpPostId);
    }

    /**
     * @param  array{content:string, expected_modified:string, meta_title?:string, meta_description?:string}  $payload
     * @return array{ok:bool, status_code?:int, body?:array|null, message?:string} خروجی خام، تا 409 (تغییر هم‌زمان) جدا دیده شود
     */
    public function update(SiteConnection|ShopifyConnection $connection, int $wpPostId, array $payload): array
    {
        if ($connection instanceof ShopifyConnection) {
            return $this->updateShopify($connection, $wpPostId, $payload);
        }

        return $this->publisher->signedRequest($connection, 'PUT', self::PATH.'/'.$wpPostId, $payload, self::SIGNING_PATH.'/'.$wpPostId);
    }

    protected function request(SiteConnection $connection, string $method, string $path, string $signingPath, array $payload = []): array
    {
        $result = $this->publisher->signedRequest($connection, $method, $path, $payload, $signingPath);

        if ($result['ok'] ?? false) {
            // کش یا فایروال گاهی به‌جای پاسخ افزونه صفحه‌ی HTML سایت را با کد 200 برمی‌گرداند
            if (! is_array($result['body'] ?? null)) {
                Log::warning('Past posts: non-JSON 200 response', ['url' => $connection->wp_url.$path, 'status' => $result['status_code'] ?? null]);

                throw new RuntimeException('The site returned an HTML page instead of the plugin response; a cache or firewall plugin is probably caching or blocking the rest_route path.');
            }

            return $result['body'];
        }

        // افزونه‌ی قدیمی این مسیر را نمی‌شناسد
        if (($result['status_code'] ?? 0) === 404 && ($result['body']['code'] ?? '') === 'rest_no_route') {
            throw new WordPressPluginOutdatedException(self::MIN_PLUGIN_VERSION);
        }

        if (($result['status_code'] ?? 0) === 404) {
            throw new RuntimeException('This post is no longer published on the site.');
        }

        throw new (SiteUnreachableException::matches($result) ? SiteUnreachableException::class : RuntimeException::class)('Could not reach the site: '.Str::limit((string) ($result['message'] ?? 'Unknown error'), 300));
    }

    // ---------- Shopify ----------

    protected const SHOPIFY_ARTICLE = 'id handle title body updatedAt publishedAt isPublished blog { handle }
        titleTag: metafield(namespace: "global", key: "title_tag") { value }
        descriptionTag: metafield(namespace: "global", key: "description_tag") { value }';

    /**
     * One page of the store's published blog articles, in the plugin's response shape.
     * Shopify pages by cursor: the cursor of the next page is kept for the next batch/job.
     */
    protected function shopifyPage(Site $site, ShopifyConnection $connection, int $page): array
    {
        $cursorKey = fn (int $p) => "shopify-past-posts:{$connection->id}:{$p}";
        $after = $page > 1 ? Cache::get($cursorKey($page)) : null;

        if ($page > 1 && ! $after) {
            return ['total' => (int) $connection->past_posts_fetched, 'pages' => $page - 1, 'items' => []];
        }

        $json = (array) (new ShopifyClient($connection))->query('query($first: Int!, $after: String) {
            articles(first: $first, after: $after, sortKey: PUBLISHED_AT, reverse: true) {
                nodes { '.self::SHOPIFY_ARTICLE.' }
                pageInfo { hasNextPage endCursor }
            }
        }', ['first' => self::PER_PAGE, 'after' => $after])['articles'] ?? [];

        $hasNext = (bool) data_get($json, 'pageInfo.hasNextPage');

        if ($hasNext) {
            Cache::put($cursorKey($page + 1), data_get($json, 'pageInfo.endCursor'), now()->addHours(6));
        }

        $ours = $this->sevofShopifyIds($site);
        $nodes = collect((array) ($json['nodes'] ?? []));

        return [
            'total' => ($page - 1) * self::PER_PAGE + $nodes->count() + ($hasNext ? self::PER_PAGE : 0),
            'pages' => $hasNext ? $page + 1 : $page,
            'items' => $nodes
                ->filter(fn ($a) => is_array($a) && ($a['isPublished'] ?? false))
                // articles Sevof wrote itself are listed under "Articles", not here
                ->reject(fn (array $a) => in_array((string) ($a['id'] ?? ''), $ours, true))
                ->map(function (array $a) use ($connection) {
                    $words = (int) preg_match_all('/\p{L}[\p{L}\p{M}\'’-]*/u', strip_tags((string) ($a['body'] ?? '')));

                    return [
                        'id' => self::shopifyNumericId((string) ($a['id'] ?? '')),
                        'title' => $a['title'] ?? '',
                        'link' => $this->shopifyLink($connection, $a),
                        'date' => $a['publishedAt'] ?? null,
                        'modified' => $a['updatedAt'] ?? null,
                        'word_count' => $words,
                        'editable' => $words > 0,
                        'not_editable_reason' => $words > 0 ? null : 'empty',
                    ];
                })->values()->all(),
        ];
    }

    /** @return string[] Shopify article GIDs of articles and product articles Sevof published */
    protected function sevofShopifyIds(Site $site): array
    {
        return once(fn () => Article::where('website_id', $site->id)->whereNotNull('shopify_article_id')->pluck('shopify_article_id')
            ->merge(ProductArticle::where('site_id', $site->id)->whereNotNull('shopify_article_id')->pluck('shopify_article_id'))
            ->map(fn ($id) => (string) $id)->all());
    }

    protected static function shopifyNumericId(string $gid): ?int
    {
        return preg_match('#/(\d+)$#', $gid, $m) ? (int) $m[1] : null;
    }

    protected static function shopifyGid(int $id): string
    {
        return 'gid://shopify/Article/'.$id;
    }

    protected function shopifyLink(ShopifyConnection $connection, array $article): ?string
    {
        $blog = data_get($article, 'blog.handle');
        $handle = $article['handle'] ?? null;

        return $blog && $handle ? $connection->storefrontUrl()."/blogs/{$blog}/{$handle}" : null;
    }

    protected function shopifyArticle(ShopifyClient $client, int $id): array
    {
        $article = $client->query('query($id: ID!) { article(id: $id) { '.self::SHOPIFY_ARTICLE.' } }', ['id' => self::shopifyGid($id)])['article'] ?? null;

        if (! $article) {
            throw new ShopifyApiException('Article not found in Shopify.', 404);
        }

        return (array) $article;
    }

    /** The article in the plugin's "existing post" shape; updatedAt detects concurrent edits. */
    protected function shopifyPost(ShopifyConnection $connection, array $article): array
    {
        $body = (string) ($article['body'] ?? '');
        $hasText = trim(strip_tags($body)) !== '';

        return [
            'title' => (string) ($article['title'] ?? ''),
            'link' => $this->shopifyLink($connection, $article),
            'content' => $body,
            'modified' => (string) ($article['updatedAt'] ?? ''),
            'editable' => $hasText,
            'not_editable_reason' => $hasText ? null : 'empty',
            'seo' => [
                'plugin' => 'shopify',
                'meta_title' => data_get($article, 'titleTag.value'),
                'meta_description' => data_get($article, 'descriptionTag.value'),
            ],
            // Shopify themes print their own Article schema; there is no place for a separate FAQ schema
            'faq_schema' => null,
        ];
    }

    protected function updateShopify(ShopifyConnection $connection, int $id, array $payload): array
    {
        $client = new ShopifyClient($connection);

        try {
            if ($this->shopifyPost($connection, $this->shopifyArticle($client, $id))['modified'] !== ($payload['expected_modified'] ?? null)) {
                return ['ok' => false, 'status_code' => 409, 'message' => 'conflict'];
            }

            $metafields = [];

            foreach (['meta_title' => 'title_tag', 'meta_description' => 'description_tag'] as $field => $key) {
                if (isset($payload[$field]) && trim((string) $payload[$field]) !== '') {
                    $metafields[] = ['namespace' => 'global', 'key' => $key, 'type' => 'single_line_text_field', 'value' => (string) $payload[$field]];
                }
            }

            $input = array_filter([
                'body' => $payload['content'] ?? null,
                'title' => $payload['title'] ?? null,
                'metafields' => $metafields ?: null,
            ], fn ($v) => $v !== null);

            try {
                $client->updateArticle(self::shopifyGid($id), $input);
            } catch (ShopifyApiException $e) {
                // a global SEO metafield of another type on the store must not block the content update
                if (! isset($input['metafields']) || ! str_contains(mb_strtolower($e->getMessage()), 'metafield')) {
                    throw $e;
                }

                unset($input['metafields']);
                $client->updateArticle(self::shopifyGid($id), $input);
            }

            return ['ok' => true, 'body' => ['modified' => $this->shopifyPost($connection, $this->shopifyArticle($client, $id))['modified']]];
        } catch (ShopifyApiException $e) {
            return ['ok' => false, 'status_code' => $e->statusCode ?: 502, 'message' => $e->getMessage()];
        }
    }

    /**
     * افزونه‌ی قبل از 1.9.7 مگامنو و بلوک‌های قالب را هم می‌فرستاد؛ این‌ها صفحه‌ی خودشان را ندارند
     * (لینکشان ?megamenu=x یا صفحه‌ی اصلی است) و داده‌ی گوگلِ صفحه‌ی اصلی به اشتباه به آن‌ها می‌چسبید.
     */
    public static function isArticle(array $item): bool
    {
        $type = (string) ($item['post_type'] ?? 'post');

        if ($type === 'post') {
            return true;
        }

        $parts = parse_url((string) ($item['link'] ?? ''));

        return is_array($parts) && empty($parts['query']) && trim((string) ($parts['path'] ?? ''), '/') !== ''
            && ! preg_match('/menu|template|block/i', $type);
    }

    protected function row(Site $site, array $item): array
    {
        $now = now();

        return [
            // upsert رویداد creating ندارد؛ برای ردیف موجود token در لیست update نیست و عوض نمی‌شود
            'token' => WordpressArticle::newPublicToken(),
            'site_id' => $site->id,
            'wp_post_id' => (int) $item['id'],
            'title' => Str::limit(trim((string) ($item['title'] ?? '')) ?: '(untitled)', 250, ''),
            'url' => (string) $item['link'],
            'published_at' => self::gmt($item['date'] ?? null),
            'modified_at' => self::gmt($item['modified'] ?? null),
            'word_count' => max(0, (int) ($item['word_count'] ?? 0)),
            'editable' => (bool) ($item['editable'] ?? false),
            'not_editable_reason' => isset($item['not_editable_reason']) ? Str::limit((string) $item['not_editable_reason'], 30, '') : null,
            'managed' => false,
            'plugin_synced_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ];
    }

    /** زمان GMT وردپرس («0000-00-00 00:00:00» یعنی نامعلوم). */
    protected static function gmt(?string $value): ?Carbon
    {
        if (! $value || str_starts_with($value, '0000')) {
            return null;
        }

        try {
            return Carbon::parse($value, 'UTC')->setTimezone(config('app.timezone'));
        } catch (Throwable) {
            return null;
        }
    }
}
