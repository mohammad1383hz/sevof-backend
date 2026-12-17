@extends('layouts.admin')

@section('content')
@php $support = $support ?? false; @endphp
<div class="min-h-screen flex items-center justify-center bg-gradient-to-br from-slate-100 via-white to-brand-50 px-4 py-10" dir="rtl">
    <div class="w-full max-w-sm bg-white rounded-2xl shadow-lg shadow-slate-200/60 ring-1 ring-slate-200/70 p-6 sm:p-8">
        <div class="w-12 h-12 mx-auto mb-4 rounded-xl bg-brand-600 text-white flex items-center justify-center text-lg font-bold">{{ $support ? 'ت' : 'پ' }}</div>
        <h1 class="text-xl sm:text-2xl font-bold text-slate-800 text-center">{{ $support ? 'ورود به پنل پشتیبانی' : 'ورود به پنل مدیریت' }}</h1>
        <p class="text-sm text-slate-500 text-center mt-1 mb-6">{{ $support ? 'برای پاسخ به تیکت‌ها وارد شوید.' : 'برای مشاهده گزارش‌های سیستم وارد شوید.' }}</p>

        @if($errors->any())
            <div class="bg-red-50 ring-1 ring-red-100 text-red-600 text-sm rounded-lg px-4 py-2 mb-4">
                {{ $errors->first() }}
            </div>
        @endif

        <form method="POST" action="{{ route($support ? 'support.login.submit' : 'admin.login.submit') }}" class="flex flex-col gap-4">
            @csrf

            <div class="flex flex-col">
                <label for="username" class="text-xs text-slate-500 mb-1">نام کاربری</label>
                <input id="username" name="username" value="{{ old('username') }}" required autofocus autocomplete="username" dir="ltr"
                       class="border border-slate-300 rounded-xl px-3 py-2.5 text-sm outline-none focus:border-brand-500 focus:ring-4 focus:ring-brand-100 transition">
            </div>

            <div class="flex flex-col">
                <label for="password" class="text-xs text-slate-500 mb-1">رمز عبور</label>
                <input id="password" type="password" name="password" required autocomplete="current-password" dir="ltr"
                       class="border border-slate-300 rounded-xl px-3 py-2.5 text-sm outline-none focus:border-brand-500 focus:ring-4 focus:ring-brand-100 transition">
            </div>

            <button type="submit"
                    class="mt-2 bg-brand-600 hover:bg-brand-700 text-white text-sm font-semibold px-5 py-2.5 rounded-xl shadow-sm transition-colors">
                ورود
            </button>
        </form>
    </div>
</div>
@endsection
