<?php

namespace App\Http\Middleware;

use App\Models\Admin;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AdminWebAuth
{
    /**
     * $area: admin = پنل مدیریت /admin، support = پنل پشتیبان /ticket (فقط تیکت‌ها)
     */
    public function handle(Request $request, Closure $next, string $area = 'admin'): Response
    {
        $adminId = $request->session()->get('admin_id');
        $admin = $adminId ? Admin::find($adminId) : null;

        if (!$admin || !$admin->is_active) {
            $request->session()->forget(['admin_id', 'admin_auth', 'admin']);
            return redirect()->route($area === 'support' ? 'support.login' : 'admin.login');
        }

        // کارشناس پشتیبانی هیچ دسترسی‌ای به پنل مدیریت ندارد
        if ($area === 'admin' && $admin->isSupport()) {
            return redirect()->route('support.tickets.index');
        }

        view()->share('currentAdmin', $admin);
        view()->share('panelArea', $area);

        return $next($request);
    }
}
