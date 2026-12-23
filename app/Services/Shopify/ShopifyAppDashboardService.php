<?php

namespace App\Services\Shopify;

use App\Models\AgentSetting;
use App\Models\Article;
use App\Models\ProductArticle;
use App\Models\ShopifyConnection;
use App\Services\SubscriptionService;
use Illuminate\Support\Carbon;

/** Data for the page inside Shopify admin: credit, auto-publish and the latest articles. */
class ShopifyAppDashboardService
{
    private const ARTICLES_LIMIT = 20;

    public function __construct(private readonly SubscriptionService $subscriptions)
    {
    }

    public function overview(ShopifyConnection $connection): array
    {
        $site = $connection->site;
        $setting = AgentSetting::where('site_id', $site->id)->first();
        $autoPublish = $connection->autoPublishes();

        return [
            'connected' => true,
            'site' => $site->domain,
            'sevof_url' => rtrim((string) config('app.front_url'), '/').'/sites/'.$site->getRouteKey().'/dashboard',
            'connection_error' => $connection->last_error,
            'auto_publish' => $autoPublish,
            'autopilot' => [
                'enabled' => (bool) $setting?->agent_enabled,
                // Set to "publish" in Sevof while the switch here is off: autopilot articles still go live.
                'publishes_live' => $autoPublish || $setting?->default_publish_status === 'publish',
                // The same setting also puts automatic updates of older articles live without approval.
                'updates_articles' => (bool) $setting?->refresh_enabled,
            ],
            'credit' => $this->credit($connection),
            'articles' => $this->articles($site->id),
        ];
    }

    private function credit(ShopifyConnection $connection): array
    {
        $stats = $this->subscriptions->getUsageStats($connection->site->user);

        return [
            'active' => $stats['has_active_subscription'],
            'plan' => $stats['plan_name'],
            'remaining' => round((float) $stats['remaining_credit'], 1),
            'limit' => round((float) $stats['credit_limit'], 1),
            'ends_at' => $stats['ends_at'] ?? null,
        ];
    }

    /** Latest blog and product articles together, newest first. */
    private function articles(int $siteId): array
    {
        $columns = ['id', 'title', 'status', 'publish_status', 'wp_sync_status', 'publish_error',
            'shopify_article_id', 'shopify_url', 'published_at', 'created_at'];

        $articles = Article::where('website_id', $siteId)->latest()->limit(self::ARTICLES_LIMIT)
            ->get([...$columns, 'token'])->map(fn (Article $a) => $this->row($a, 'article', $a->token));

        $products = ProductArticle::where('site_id', $siteId)->latest()->limit(self::ARTICLES_LIMIT)
            ->get($columns)->map(fn (ProductArticle $a) => $this->row($a, 'product', (string) $a->id));

        return $articles->concat($products)
            ->sortByDesc('created_at')
            ->take(self::ARTICLES_LIMIT)
            ->values()
            ->all();
    }

    private function row(Article|ProductArticle $article, string $type, string $publicId): array
    {
        $state = self::state($article);

        return [
            'id' => $publicId,
            'type' => $type,
            'title' => $article->title ?: 'Untitled article',
            'state' => $state,
            'error' => $state === 'publish_failed' ? $article->publish_error : null,
            'can_publish' => in_array($state, ['ready', 'draft', 'publish_failed'], true),
            'url' => $state === 'published' ? $article->shopify_url : null,
            'created_at' => $article->created_at?->toIso8601String(),
            'published_at' => $state === 'published' && $article->published_at
                ? Carbon::parse($article->published_at)->toIso8601String()
                : null,
        ];
    }

    /** One merchant-facing state from the writing status and the publishing status. */
    public static function state(Article|ProductArticle $article): string
    {
        return match (true) {
            $article->status === 'failed' => 'failed',
            $article->status === 'paused_credit' => 'paused_credit',
            $article->status === 'pending' => 'queued',
            $article->status !== 'completed' => 'writing',
            $article->wp_sync_status === 'syncing' => 'publishing',
            $article->wp_sync_status === 'failed' => 'publish_failed',
            // publish_status alone may come from an earlier WordPress connection.
            ! $article->shopify_article_id => 'ready',
            $article->publish_status === 'published' => 'published',
            default => 'draft',
        };
    }
}
