<?php

use App\Http\Controllers\Wp\Agent\AgentArticleController;
use App\Http\Controllers\Wp\Agent\AgentAuthController;
use App\Http\Controllers\Wp\Agent\AgentDashboardController;
use App\Http\Controllers\Wp\Agent\AgentKeywordController;
use App\Http\Controllers\Wp\ArticlePublishController;
use App\Http\Controllers\Wp\ProductArticleWordPressController;
use App\Http\Controllers\Wp\WordPressConnectionController;
use App\Http\Controllers\Api\AgentSettingsController;
use App\Http\Controllers\Api\ArticleIdeaController;
use App\Http\Controllers\Api\PastArticlesController;
use App\Http\Controllers\Api\Product\PageProduct\PageProductSeoController;
use App\Http\Controllers\Api\SearchConsoleInsightsController;
use App\Http\Controllers\Api\SeoAuditController;
use App\Http\Controllers\Api\SiteManualKeywordController;
use App\Http\Controllers\Api\Taxonomy\CategorySeoController;
use App\Http\Controllers\Shopify\ShopifyAppController;
use App\Http\Controllers\Shopify\ShopifyConnectionController;
use App\Http\Middleware\VerifyShopifySessionToken;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| 1) روت‌های پنل (سمت کاربر لاگین‌شده — auth:sanctum)
|--------------------------------------------------------------------------
| این بلاک را داخل همان گروه auth:sanctum موجود در routes/api.php
| (کنار بقیه‌ی روت‌های sites/{site}/...) قرار بده.
*/

Route::middleware('auth:sanctum')->group(function () {
    Route::prefix('v1/sites/{site}/shopify')->group(function () {
        Route::get('/', [ShopifyConnectionController::class, 'show']);
        Route::post('/install', [ShopifyConnectionController::class, 'install'])->middleware('throttle:10,1');
        Route::post('/test', [ShopifyConnectionController::class, 'test']);
        Route::post('/disconnect', [ShopifyConnectionController::class, 'disconnect']);
    });
    Route::prefix('v1/sites/{site}/wordpress')->group(function () {
        Route::get('/', [WordPressConnectionController::class, 'show']);
        Route::post('/connect', [WordPressConnectionController::class, 'connect']);
        Route::post('/reconnect', [WordPressConnectionController::class, 'reconnect']);
        Route::post('/disconnect', [WordPressConnectionController::class, 'disconnect']);
        Route::post('/test', [WordPressConnectionController::class, 'test']);
    });


Route::prefix('v1/sites/{site}/product-articles/{article}/publish')->group(function () {
    Route::post('/', [ProductArticleWordPressController::class, 'syncToWordPress']);
    Route::delete('/', [ProductArticleWordPressController::class, 'destroyOnWordPress']);
    Route::post('/sync', [ProductArticleWordPressController::class, 'syncStatus']);
});
    Route::prefix('sites/{site}/articles/{article}/publish')->group(function () {
        Route::post('/', [ArticlePublishController::class, 'publish']);
        Route::put('/', [ArticlePublishController::class, 'update']);
        Route::delete('/', [ArticlePublishController::class, 'destroy']);
        Route::post('/sync', [ArticlePublishController::class, 'syncStatus']);
    });
});

/*
| Shopify OAuth + webhooks (browser redirects / Shopify servers; verified by HMAC, not Sanctum).
*/
Route::get('v1/shopify/callback', [ShopifyConnectionController::class, 'callback']);
Route::get('v1/shopify/entry', [ShopifyConnectionController::class, 'entry']);
Route::post('shopify/webhooks', [ShopifyConnectionController::class, 'webhook']);

// The page inside Shopify admin (App Bridge session token instead of Sanctum).
Route::prefix('v1/shopify/app')->middleware([VerifyShopifySessionToken::class, 'throttle:shopify-app'])->group(function () {
    Route::get('overview', [ShopifyAppController::class, 'overview']);
    Route::put('auto-publish', [ShopifyAppController::class, 'updateAutoPublish']);
    Route::post('articles/{type}/{id}/publish', [ShopifyAppController::class, 'publish'])->whereIn('type', ['article', 'product']);
});

// The panel's own features inside Shopify admin: same controllers, limited to the store's site (see the middleware).
Route::prefix('v1/shopify/app')->middleware([VerifyShopifySessionToken::class.':app', 'throttle:shopify-app'])->group(function () {
    Route::controller(SeoAuditController::class)->prefix('seo-audit')->group(function () {
        Route::get('/', 'show');
        Route::post('/', 'start')->middleware('throttle:6,60');
        Route::post('stop', 'stop');
        Route::get('issues', 'issues');
        Route::post('fix', 'fix')->middleware('throttle:30,1');
        Route::post('apply', 'apply')->middleware('throttle:30,1');
        Route::post('issues/{issue}/discard', 'discard')->whereNumber('issue');
        Route::post('issues/{issue}/revert', 'revert')->whereNumber('issue');
        Route::post('issues/{issue}/advice', 'advice')->whereNumber('issue')->middleware('throttle:30,1');
        Route::post('autofix', 'autofix')->middleware('throttle:6,1');
        Route::post('autofix/stop', 'autofixStop');
        Route::post('autofix/revert', 'autofixRevert')->middleware('throttle:6,1');
    });

    Route::controller(CategorySeoController::class)->prefix('collections')->group(function () {
        Route::get('/', 'index');
        Route::post('/', 'store');
        Route::get('catalog', 'terms');
        Route::post('catalog/sync', 'syncTerms');
        Route::get('{optimization}', 'show')->whereUlid('optimization');
        Route::patch('{optimization}', 'update')->whereUlid('optimization');
        Route::post('{optimization}/approve', 'approve')->whereUlid('optimization');
        Route::post('{optimization}/retry', 'retry')->whereUlid('optimization');
    });

    Route::controller(PageProductSeoController::class)->prefix('products')->group(function () {
        Route::get('/', 'index');
        Route::post('/', 'store');
        Route::get('catalog', 'products');
        Route::get('catalog/sync', 'syncProductsStatus');
        Route::post('catalog/sync', 'refreshProducts')->middleware('throttle:3,10');
        Route::post('catalog/import-collection', 'importCategory')->middleware('throttle:10,1');
        Route::get('{optimization}', 'show')->whereUlid('optimization');
        Route::patch('{optimization}', 'update')->whereUlid('optimization');
        Route::post('{optimization}/approve', 'approve')->whereUlid('optimization');
        Route::post('{optimization}/retry', 'retry')->whereUlid('optimization');
    });

    Route::controller(PastArticlesController::class)->prefix('past-articles')->group(function () {
        Route::get('/', 'index');
        Route::post('sync', 'sync');
        Route::get('{wordpressArticle}', 'show')->whereUlid('wordpressArticle');
        Route::post('{wordpressArticle}/refresh', 'refresh')->whereUlid('wordpressArticle');
    });

    Route::controller(SearchConsoleInsightsController::class)->prefix('article-updates/{articleRefresh}')->whereUlid('articleRefresh')->group(function () {
        Route::get('/', 'showRefresh');
        Route::post('apply', 'apply');
        Route::post('revert', 'revert');
        Route::post('discard', 'discard');
    });

    Route::get('automation', [AgentSettingsController::class, 'show']);
    Route::patch('automation', [AgentSettingsController::class, 'update']);
    Route::get('topics', [ArticleIdeaController::class, 'index']);
    Route::patch('topics/{idea}', [ArticleIdeaController::class, 'update'])->whereUlid('idea');
    Route::get('keywords', [SiteManualKeywordController::class, 'index']);
    Route::post('keywords', [SiteManualKeywordController::class, 'store']);
    Route::delete('keywords/{keyword}', [SiteManualKeywordController::class, 'destroy'])->whereNumber('keyword');
});

/*
|--------------------------------------------------------------------------
| 2) روت‌های پلاگین وردپرس (سمت پلاگین — بدون sanctum، با امضای HMAC)
|--------------------------------------------------------------------------
| این‌ها به‌صورت مستقل ثبت می‌شوند، نه داخل گروه auth:sanctum.
| میدل‌ورها: agent.signature (بررسی X-Agent-Key/X-Timestamp/X-Signature)
| و agent.throttle (Rate Limit جدا از throttle پیش‌فرض لاراول).
*/
Route::prefix('agent')->middleware(['agent.signature'])->group(function () {
    Route::post('connect/handshake', [AgentAuthController::class, 'handshake']);
    Route::post('health', [AgentAuthController::class, 'health']);

    Route::get('dashboard', [AgentDashboardController::class, 'index']);
    Route::get('keywords', [AgentDashboardController::class, 'keywords']);
    Route::get('manual-keywords', [AgentKeywordController::class, 'index']);
    Route::post('manual-keywords', [AgentKeywordController::class, 'store']);
    Route::delete('manual-keywords/{keyword}', [AgentKeywordController::class, 'destroy'])->whereNumber('keyword');
    Route::get('entities', [AgentDashboardController::class, 'entities']);
Route::get('subscription', [AgentDashboardController::class, 'subscription']);
    Route::get('product-articles', [AgentDashboardController::class, 'productArticles']);

    Route::get('articles', [AgentArticleController::class, 'index']);
    Route::get('articles/{article}', [AgentArticleController::class, 'show']);
});
