<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Wp\Agent\AgentKeywordController;
use App\Models\Site;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** همان کلمات کلیدی دلخواه افزونه، از پنل یوتیکس (بخش اتوماسیون). */
class SiteManualKeywordController extends AgentKeywordController
{
    // پارامترهای مسیر به ترتیب می‌آیند؛ اینجا اولی {site} است، بعد {keyword}
    public function destroy(Request $request, mixed $site = null, int $keyword = 0): JsonResponse
    {
        return parent::destroy($request, $keyword);
    }

    protected function site(Request $request): Site
    {
        $site = $request->route('site');
        $site = $site instanceof Site ? $site : (new Site)->resolveRouteBinding($site);

        abort_if(! $site || $site->user_id !== $request->user()->id, 403, 'دسترسی مجاز نیست.');

        return $site;
    }
}
