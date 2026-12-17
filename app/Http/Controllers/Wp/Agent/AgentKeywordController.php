<?php

namespace App\Http\Controllers\Wp\Agent;

use App\Http\Controllers\Controller;
use App\Models\Site;
use App\Models\SiteConnection;
use App\Services\Wp\ManualKeywordService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** کلمات کلیدی دستیِ صاحب سایت، از افزونه‌ی وردپرس (امضای HMAC در میدل‌ور agent.signature). */
class AgentKeywordController extends Controller
{
    public function __construct(private readonly ManualKeywordService $keywords) {}

    public function index(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->keywords->list($this->site($request))]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'keywords' => 'required|array|min:1|max:50',
            'keywords.*' => 'nullable|string|max:500',
            'entity_name' => 'nullable|string|max:255',
            'entity_scope' => 'nullable|in:primary,core',
        ], [
            'keywords.required' => 'حداقل یک کلمه‌ی کلیدی وارد کنید.',
            'keywords.max' => 'در هر بار حداکثر ۵۰ کلمه‌ی کلیدی می‌توانید اضافه کنید.',
        ]);

        $site = $this->site($request);
        $stats = $this->keywords->add($site, $validated['keywords'], $validated['entity_name'] ?? null, $validated['entity_scope'] ?? null);

        return response()->json([
            'message' => "{$stats['added']} کلمه‌ی کلیدی اضافه شد."
                .($stats['duplicates'] ? " {$stats['duplicates']} مورد تکراری بود." : '')
                .($stats['invalid'] ? " {$stats['invalid']} مورد خالی یا بلندتر از ".ManualKeywordService::MAX_LENGTH.' کاراکتر بود.' : ''),
            'data' => $stats,
        ], $stats['added'] > 0 ? 201 : 200);
    }

    public function destroy(Request $request, int $keyword): JsonResponse
    {
        if (! $this->keywords->delete($this->site($request), $keyword)) {
            return response()->json(['message' => 'این کلمه‌ی کلیدی پیدا نشد.'], 404);
        }

        return response()->json(['message' => 'کلمه‌ی کلیدی حذف شد.']);
    }

    protected function site(Request $request): Site
    {
        /** @var SiteConnection $connection */
        $connection = $request->attributes->get('site_connection');

        return $connection->site;
    }
}
