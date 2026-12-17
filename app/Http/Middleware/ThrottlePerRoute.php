<?php

namespace App\Http\Middleware;

use Illuminate\Routing\Middleware\ThrottleRequests;

/**
 * مثل throttle لاراول، با این تفاوت که سهمیه‌ی هر مسیر و هر سایت جداست.
 *
 * کلید پیش‌فرض لاراول فقط شناسه‌ی کاربر است، پس همه‌ی مسیرهای throttle یک سهمیه‌ی
 * مشترک داشتند: چند بار «رفع ایراد» یا اسکن روی یک سایت، شمارنده‌ای را پر می‌کرد که
 * مسیر اسکن (۶ بار در ۶۰ دقیقه) می‌خواند و بقیه‌ی سایت‌ها هم تا ۴۵ دقیقه بسته می‌شدند.
 */
class ThrottlePerRoute extends ThrottleRequests
{
    protected function resolveRequestSignature($request)
    {
        $route = $request->route();

        if (! $route) {
            return parent::resolveRequestSignature($request);
        }

        $key = implode('|', [
            $request->method(),
            // الگوی مسیر است، نه آدرس واقعی: پارامترها در آن {site} می‌مانند
            $route->uri(),
            (string) $route->originalParameter('site'),
            $request->user()?->getAuthIdentifier() ?? $route->getDomain().'|'.$request->ip(),
        ]);

        // formatIdentifier در لاراول private است؛ همان کار را می‌کند
        return static::$shouldHashKeys ? sha1($key) : $key;
    }
}
