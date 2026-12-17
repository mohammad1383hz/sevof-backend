@extends('layouts.admin')

@section('content')
@php
    $input = 'w-full rounded-xl border border-slate-300 bg-white px-3 py-2.5 text-sm outline-none focus:border-brand-500 focus:ring-4 focus:ring-brand-100 transition';
@endphp
<div class="max-w-6xl mx-auto">
    <div class="mb-5">
        <h1 class="text-lg sm:text-xl font-bold text-slate-800">کارشناس‌های پشتیبانی</h1>
        <p class="text-[13px] text-slate-500 mt-1">
            کارشناس فقط تیکت‌ها را می‌بیند و از این آدرس وارد می‌شود:
            <a href="{{ route('support.login') }}" target="_blank" class="font-mono text-brand-600 hover:underline break-all" dir="ltr">{{ route('support.login') }}</a>
        </p>
    </div>

    @if(session('success'))
        <div class="mb-4 rounded-xl bg-emerald-50 ring-1 ring-emerald-200 text-emerald-700 text-sm px-4 py-3 break-words">{{ session('success') }}</div>
    @endif
    @if($errors->any())
        <div class="mb-4 rounded-xl bg-red-50 ring-1 ring-red-200 text-red-600 text-sm px-4 py-3">{{ $errors->first() }}</div>
    @endif

    <div class="grid grid-cols-1 lg:grid-cols-[320px_1fr] gap-6 items-start">
        {{-- ساخت کارشناس جدید --}}
        <form method="POST" action="{{ route('admin.supporters.store') }}" class="bg-white rounded-2xl shadow-sm ring-1 ring-slate-200/70 p-5 flex flex-col gap-3 lg:sticky lg:top-20">
            @csrf
            <h2 class="font-semibold text-slate-800 mb-1">کارشناس جدید</h2>
            <label class="text-xs text-slate-500">نام و نام خانوادگی
                <input name="name" value="{{ old('name') }}" required maxlength="100" class="mt-1 {{ $input }}">
            </label>
            <label class="text-xs text-slate-500">نام کاربری (انگلیسی)
                <input name="username" value="{{ old('username') }}" required maxlength="100" dir="ltr" class="mt-1 {{ $input }}">
            </label>
            <label class="text-xs text-slate-500">رمز عبور (حداقل ۸ کاراکتر)
                <input name="password" type="password" required minlength="8" autocomplete="new-password" dir="ltr" class="mt-1 {{ $input }}">
            </label>
            <button type="submit" class="mt-2 px-5 py-2.5 rounded-xl bg-brand-600 hover:bg-brand-700 text-white text-sm font-semibold shadow-sm transition-colors">
                ساخت کارشناس
            </button>
        </form>

        {{-- لیست کارشناس‌ها --}}
        <section class="flex flex-col gap-3">
            @forelse($supporters as $s)
                <div class="bg-white rounded-2xl shadow-sm ring-1 ring-slate-200/70 p-4 sm:p-5">
                    <div class="flex flex-wrap items-center justify-between gap-3">
                        <div class="flex items-center gap-3 min-w-0">
                            <div class="shrink-0 w-11 h-11 rounded-full flex items-center justify-center font-bold
                                        {{ $s->is_active ? 'bg-brand-50 text-brand-700' : 'bg-slate-100 text-slate-400' }}">{{ mb_substr($s->name, 0, 1) }}</div>
                            <div class="min-w-0">
                                <div class="font-semibold text-slate-800 truncate">
                                    {{ $s->name }}
                                    @unless($s->is_active)
                                        <span class="mr-1 inline-flex px-2 py-0.5 rounded-full text-[11px] font-medium bg-slate-100 text-slate-500 ring-1 ring-slate-200">غیرفعال</span>
                                    @endunless
                                </div>
                                <div class="text-xs text-slate-400"><span dir="ltr">{{ $s->username }}</span> · {{ number_format($replyCounts[$s->id] ?? 0) }} پاسخ · آخرین ورود: <span dir="ltr">{{ $s->last_login_at?->format('Y-m-d H:i') ?? '—' }}</span></div>
                            </div>
                        </div>
                        <div class="flex items-center gap-2">
                            <a href="{{ route('admin.ticket-report', ['admin' => $s->id]) }}" class="px-3 py-1.5 rounded-lg text-xs font-medium ring-1 ring-slate-200 text-slate-600 hover:bg-slate-50 transition">گزارش</a>
                            <form method="POST" action="{{ route('admin.supporters.update', $s) }}">
                                @csrf @method('PATCH')
                                <input type="hidden" name="is_active" value="{{ $s->is_active ? 0 : 1 }}">
                                <button type="submit" class="px-3 py-1.5 rounded-lg text-xs font-medium ring-1 transition
                                        {{ $s->is_active ? 'ring-red-200 text-red-600 bg-red-50 hover:bg-red-100' : 'ring-emerald-200 text-emerald-700 bg-emerald-50 hover:bg-emerald-100' }}">
                                    {{ $s->is_active ? 'غیرفعال کردن' : 'فعال کردن' }}
                                </button>
                            </form>
                        </div>
                    </div>

                    <details class="mt-3">
                        <summary class="cursor-pointer text-xs text-slate-500 hover:text-brand-600 select-none">ویرایش نام / تغییر رمز</summary>
                        <form method="POST" action="{{ route('admin.supporters.update', $s) }}" class="mt-3 grid grid-cols-1 sm:grid-cols-[1fr_1fr_auto] gap-2 items-end">
                            @csrf @method('PATCH')
                            <input name="name" value="{{ $s->name }}" required maxlength="100" class="{{ $input }}" aria-label="نام">
                            <input name="password" type="password" minlength="8" placeholder="رمز جدید (خالی = بدون تغییر)" autocomplete="new-password" dir="ltr" class="{{ $input }}" aria-label="رمز جدید">
                            <button type="submit" class="px-4 py-2.5 rounded-xl bg-slate-800 hover:bg-slate-900 text-white text-sm font-medium transition-colors">ذخیره</button>
                        </form>
                    </details>
                </div>
            @empty
                <div class="bg-white rounded-2xl shadow-sm ring-1 ring-slate-200/70 py-14 text-center text-slate-400 text-sm">
                    هنوز کارشناسی تعریف نشده. از فرم کنار یکی بسازید.
                </div>
            @endforelse
        </section>
    </div>
</div>
@endsection
