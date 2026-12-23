<?php

namespace App\Http\Controllers\Shopify;

use App\Http\Controllers\Controller;
use App\Jobs\PublishToShopifyJob;
use App\Models\AgentSetting;
use App\Models\Article;
use App\Models\ProductArticle;
use App\Models\ShopifyConnection;
use App\Services\Shopify\ShopifyAppDashboardService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** API of the page inside Shopify admin. The store comes from the verified session token, never from input. */
class ShopifyAppController extends Controller
{
    /** A publish that has been "syncing" longer than the job timeout is dead and may be started again. */
    private const STALE_SYNC_MINUTES = 15;

    public function __construct(private readonly ShopifyAppDashboardService $dashboard)
    {
    }

    public function overview(Request $request): JsonResponse
    {
        $shop = (string) $request->attributes->get('shopify_shop');
        $connection = ShopifyConnection::currentForShop($shop);

        if (! $connection) {
            return response()->json(['data' => [
                'connected' => false,
                'connect_url' => rtrim((string) config('app.front_url'), '/').'/shopify/connect?shop='.rawurlencode($shop),
            ]]);
        }

        return response()->json(['data' => $this->dashboard->overview($connection)]);
    }

    public function updateAutoPublish(Request $request): JsonResponse
    {
        $enabled = (bool) $request->validate(['enabled' => ['required', 'boolean']])['enabled'];
        $connection = $this->connection($request);

        // Autopilot has its own draft/publish setting; keep both in step so the switch means what it says.
        DB::transaction(function () use ($connection, $enabled) {
            $connection->update(['auto_publish' => $enabled]);
            AgentSetting::updateOrCreate(
                ['site_id' => $connection->site_id],
                ['default_publish_status' => $enabled ? 'publish' : 'draft'],
            );
        });

        return response()->json(['data' => $this->dashboard->overview($connection)]);
    }

    public function publish(Request $request, string $type, string $id): JsonResponse
    {
        $connection = $this->connection($request);

        $article = $type === 'product'
            ? ProductArticle::where('site_id', $connection->site_id)->whereKey($id)->firstOrFail()
            : Article::where('website_id', $connection->site_id)->where('token', $id)->firstOrFail();

        if ($article->status !== 'completed') {
            return response()->json(['message' => 'This article is not finished yet.'], 422);
        }

        // Atomic claim: a double click must not create the article twice in the store.
        $claimed = $article->newQuery()->whereKey($article->getKey())
            ->where(fn ($q) => $q->whereNull('wp_sync_status')
                ->orWhere('wp_sync_status', '!=', 'syncing')
                ->orWhere('updated_at', '<', now()->subMinutes(self::STALE_SYNC_MINUTES)))
            ->update(['wp_sync_status' => 'syncing', 'publish_error' => null]);

        if (! $claimed) {
            return response()->json(['message' => 'This article is already being published.'], 409);
        }

        PublishToShopifyJob::dispatch($article);

        return response()->json(['message' => 'Publishing started.'], 202);
    }

    private function connection(Request $request): ShopifyConnection
    {
        $connection = ShopifyConnection::currentForShop((string) $request->attributes->get('shopify_shop'));

        abort_if(! $connection, 409, 'This store is not connected to Sevof.');

        return $connection;
    }
}
