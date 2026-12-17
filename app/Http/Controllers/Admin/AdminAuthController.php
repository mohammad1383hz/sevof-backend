<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Admin;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

class AdminAuthController extends Controller
{
    public function showLogin()
    {
        $admin = session('admin_id') ? Admin::find(session('admin_id')) : null;

        if ($admin?->is_active) {
            return redirect($this->homeFor($admin));
        }

        return view('admin.auth.login', ['support' => request()->routeIs('support.*')]);
    }

    public function login(Request $request)
    {
        $credentials = $request->validate([
            'username' => ['required', 'string', 'max:255'],
            'password' => ['required', 'string'],
        ]);

        $admin = Admin::where('username', $credentials['username'])->first();

        if (!$admin || !$admin->is_active || !Hash::check($credentials['password'], $admin->password)) {
            return back()->withErrors(['username' => 'Incorrect username or password.'])->withInput($request->only('username'));
        }

        $request->session()->regenerate();
        $request->session()->put('admin_id', $admin->id);
        $request->session()->put('admin_auth', true);
        $admin->forceFill(['last_login_at' => now()])->save();

        // کارشناس پشتیبانی همیشه به پنل تیکت می‌رود، نه به آدرس ادمینی که قبلاً خواسته بوده
        return $admin->isSupport()
            ? redirect($this->homeFor($admin))
            : redirect()->intended($this->homeFor($admin));
    }

    public function logout(Request $request)
    {
        $support = $request->routeIs('support.*');

        $request->session()->forget(['admin_id', 'admin_auth', 'admin']);
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route($support ? 'support.login' : 'admin.login');
    }

    private function homeFor(Admin $admin): string
    {
        return $admin->isSupport() ? route('support.tickets.index') : route('admin.dashboard');
    }
}
