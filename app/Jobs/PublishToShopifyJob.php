<?php

namespace App\Jobs;

use App\Models\Article;
use App\Models\ProductArticle;
use App\Services\Shopify\ShopifyProductArticlePublishService;
use App\Services\Shopify\ShopifyPublishService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

/** Makes an article live on the store's blog, whatever the default publish status is. */
class PublishToShopifyJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    // Same as PublishArticleJob: a timed-out create may have reached Shopify, so never retry automatically.
    public int $tries = 1;

    public int $timeout = 600;

    public function __construct(public Article|ProductArticle $article)
    {
    }

    public function handle(): void
    {
        $this->article instanceof ProductArticle
            ? app(ShopifyProductArticlePublishService::class)->publishLive($this->article)
            : app(ShopifyPublishService::class)->publishLive($this->article);
    }

    public function failed(?Throwable $exception): void
    {
        $this->article->update([
            'wp_sync_status' => 'failed',
            'publish_error' => 'Publishing to Shopify did not finish. Please try again.',
        ]);
    }
}
