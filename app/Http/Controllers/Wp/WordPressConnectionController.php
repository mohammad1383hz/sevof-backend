<?php

namespace App\Http\Controllers\Wp;

use App\Http\Controllers\Controller;
use App\Models\Site;
use App\Models\SiteConnection;
use App\Services\Wp\WordPressConnectionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class WordPressConnectionController extends Controller
{
    public function __construct(
        private readonly WordPressConnectionService $connectionService,
    ) {
    }

  public function show(Request $request, Site $site): JsonResponse
{
    $this->authorizeSiteAccess($request, $site);

    $connection = $site->connection;
    $provider = $site->shopifyConnection ? 'shopify' : 'wordpress';

    Log::info('wp_panel.show', [
        'provider' => $provider,
        'connection_id' => $connection?->id,
        'status' => $connection?->status,
        'wp_url' => $connection?->wp_url,
        'connected_at' => $connection?->connected_at,
        'last_error' => $connection?->last_error,
        'all_connections_for_site' => \App\Models\SiteConnection::where('site_id', $site->id)->pluck('status', 'id'),
    ]);

    return response()->json([
        // همان شرطِ ArticlePublisherResolver
        'provider' => $provider,
        'data'     => $connection,
    ]);
}

    /**
     * ایجاد اتصال جدید — client_secret فقط همین یک‌بار در پاسخ برگردانده می‌شود
     * تا کاربر آن را در پلاگین وردپرس وارد کند.
     */
    public function connect(Request $request, Site $site): JsonResponse
    {
        $this->authorizeSiteAccess($request, $site);

        $result = $this->connectionService->connect($site);

        Log::info('wp_panel.connect', [
            'connection_id' => $result['connection']->id,
            'status' => $result['connection']->status,
            'new_client_id' => $result['connection']->client_id,
            'new_api_key' => $result['connection']->api_key,
        ]);

        return response()->json([
            'message' => 'Connection details created. Enter them in the WordPress plugin settings.',
            'data' => [
                'client_id' => $result['connection']->client_id,
                'client_secret' => $result['client_secret'],
                'api_key' => $result['connection']->api_key,
            ],
        ], 201);
    }

    public function reconnect(Request $request, Site $site): JsonResponse
    {
        $this->authorizeSiteAccess($request, $site);

        $connection = $this->findConnectionOrFail($site);
        Log::info('wp_panel.reconnect.before', [
            'connection_id' => $connection->id,
            'status' => $connection->status,
            'old_api_key' => $connection->api_key,
        ]);

        $result = $this->connectionService->reconnect($connection);

        Log::info('wp_panel.reconnect.after', [
            'status' => $result['connection']->status,
            'new_client_id' => $result['connection']->client_id,
            'new_api_key' => $result['connection']->api_key,
            'note' => 'plugin must now be given these new keys AND send a handshake, else status stays pending',
        ]);

        return response()->json([
            'message' => 'Connection details regenerated. Reconfigure the WordPress plugin with the new details.',
            'data' => [
                'client_id' => $result['connection']->client_id,
                'client_secret' => $result['client_secret'],
                'api_key' => $result['connection']->api_key,
            ],
        ]);
    }

    public function disconnect(Request $request, Site $site): JsonResponse
    {
        $this->authorizeSiteAccess($request, $site);

        $connection = $this->findConnectionOrFail($site);
        $connection = $this->connectionService->disconnect($connection);

        Log::info('wp_panel.disconnect', ['connection_id' => $connection->id, 'status' => $connection->status]);

        return response()->json(['message' => 'Disconnected.', 'data' => $connection]);
    }

    public function test(Request $request, Site $site): JsonResponse
    {
        $this->authorizeSiteAccess($request, $site);

        $connection = $this->findConnectionOrFail($site);
        $result = $this->connectionService->testConnection($connection);

        Log::info('wp_panel.test', [
            'connection_id' => $connection->id,
            'status_in_db' => $connection->fresh()?->status,
            'ok' => $result['ok'],
            'status_code' => $result['status_code'] ?? null,
            'message' => $result['message'] ?? null,
            'note' => 'test only checks panel->WP; status becomes connected only after plugin handshake',
        ]);

        return response()->json([
            'message' => $result['ok'] ? 'Connection is working.' : ($result['message'] ?? 'Connection failed.'),
            'data' => $result,
        ], $result['ok'] ? 200 : 422);
    }

    private function findConnectionOrFail(Site $site): SiteConnection
    {
        $connection = $site->connection;

        abort_if(! $connection, 404, 'No connection is set up for this site.');

        return $connection;
    }

    protected function authorizeSiteAccess(Request $request, Site $site): void
    {
        // every later log line in this request carries the site, so `grep <domain>` shows the whole flow
        Log::withContext([
            'wp_debug' => 'panel',
            'site_id' => $site->id,
            'site_domain' => $site->domain,
            'user_id' => $request->user()?->id,
        ]);

        if ($site->user_id !== $request->user()->id) {
            Log::warning('wp_panel.forbidden', ['site_owner_id' => $site->user_id]);
        }

        abort_if($site->user_id !== $request->user()->id, 403, 'Forbidden.');
    }
}
