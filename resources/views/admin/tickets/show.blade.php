@extends('layouts.admin')

@section('content')
@php
    $area       = $panelArea ?? 'admin';
    $ticketUser = $ticket->user;
    $isClosed   = $ticket->status === 'closed';
    $initial    = $ticketUser ? mb_substr(trim($ticketUser->name ?: '؟'), 0, 1) : '؟';
    $statusMap  = [
        'open'     => ['در انتظار پاسخ', 'bg-amber-50 text-amber-700 ring-amber-200'],
        'answered' => ['پاسخ داده شده', 'bg-emerald-50 text-emerald-700 ring-emerald-200'],
        'closed'   => ['بسته شده', 'bg-slate-100 text-slate-500 ring-slate-200'],
    ];
    $priorityMap = [
        'high'   => ['زیاد', 'bg-red-50 text-red-600 ring-red-200'],
        'normal' => ['معمولی', 'bg-sky-50 text-sky-700 ring-sky-200'],
        'low'    => ['کم', 'bg-slate-50 text-slate-500 ring-slate-200'],
    ];
    [$statusLabel, $statusClass]     = $statusMap[$ticket->status] ?? [$ticket->status, 'bg-slate-100 text-slate-500 ring-slate-200'];
    [$priorityLabel, $priorityClass] = $priorityMap[$ticket->priority] ?? [$ticket->priority ?: '—', 'bg-slate-50 text-slate-500 ring-slate-200'];
@endphp

<div class="max-w-6xl mx-auto">

    {{-- مسیر بازگشت --}}
    <a href="{{ route($area.'.tickets.index') }}" class="inline-flex items-center gap-1 text-[13px] text-slate-500 hover:text-brand-600 mb-4 transition-colors">
        <svg xmlns="http://www.w3.org/2000/svg" class="w-4 h-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="9 18 15 12 9 6"/></svg>
        بازگشت به لیست تیکت‌ها
    </a>

    {{-- هدر --}}
    <div class="flex flex-wrap items-center gap-2 mb-6">
        <h1 class="text-lg sm:text-xl font-bold text-slate-800 break-words leading-relaxed">{{ $ticket->subject }}</h1>
        <span class="inline-flex items-center px-2.5 py-1 rounded-full text-xs font-medium ring-1 {{ $statusClass }}">{{ $statusLabel }}</span>
        <span class="inline-flex items-center px-2.5 py-1 rounded-full text-xs font-medium ring-1 {{ $priorityClass }}">اولویت {{ $priorityLabel }}</span>
        <span class="text-xs text-slate-400 font-mono" dir="ltr">#{{ $ticket->id }}</span>
    </div>

    @if(session('success'))
        <div class="mb-4 flex items-center gap-2 rounded-xl bg-emerald-50 ring-1 ring-emerald-200 text-emerald-700 text-sm px-4 py-3">
            <svg xmlns="http://www.w3.org/2000/svg" class="w-5 h-5 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="20 6 9 17 4 12"/></svg>
            {{ session('success') }}
        </div>
    @endif
    @if(session('warning'))
        <div class="mb-4 rounded-xl bg-amber-50 ring-1 ring-amber-200 text-amber-700 text-sm px-4 py-3">{{ session('warning') }}</div>
    @endif

    @if($ticket->isReferredPending())
        <div class="mb-4 rounded-xl bg-violet-50 ring-1 ring-violet-200 text-violet-800 text-sm px-4 py-3">
            <div class="font-semibold">
                ارجاع‌شده به مدیر
                <span class="font-normal text-violet-600">— توسط {{ $ticket->referrer->name ?? 'کارشناس' }} · <span dir="ltr">{{ $ticket->referred_at->format('Y-m-d H:i') }}</span></span>
            </div>
            @if($ticket->referral_note)
                <p class="mt-1.5 leading-7 whitespace-pre-line break-words">{{ $ticket->referral_note }}</p>
            @endif
            @if($area === 'admin')
                <p class="mt-1.5 text-xs text-violet-500">با پاسخ دادن یا بستن تیکت، ارجاع رسیدگی‌شده حساب می‌شود.</p>
            @endif
        </div>
    @endif

    <div class="grid grid-cols-1 lg:grid-cols-[1fr_300px] gap-6 items-start">

        {{-- ===================== گفتگو ===================== --}}
        <div class="flex flex-col gap-6 min-w-0">
            {{-- گفتگو داخل خودش اسکرول می‌خورد تا فرم پاسخ همیشه زیرش دیده شود --}}
            <section id="ticket-thread" class="bg-white rounded-2xl shadow-sm ring-1 ring-slate-200/70 p-4 sm:p-6 max-h-[55vh] overflow-y-auto overscroll-contain">
                <div class="flex flex-col gap-5">
                    @forelse($ticket->replies as $reply)
                        @php $staff = $reply->is_staff_reply; @endphp
                        <div class="flex gap-3 {{ $staff ? 'flex-row-reverse' : '' }}">
                            <div class="shrink-0 w-9 h-9 rounded-full flex items-center justify-center text-sm font-bold
                                        {{ $staff ? 'bg-brand-600 text-white' : 'bg-slate-200 text-slate-600' }}">
                                {{ $staff ? 'پ' : $initial }}
                            </div>
                            <div class="min-w-0 max-w-[85%] sm:max-w-[75%]">
                                <div class="flex items-center gap-2 mb-1.5 text-xs {{ $staff ? 'flex-row-reverse' : '' }}">
                                    <span class="font-semibold text-slate-700">
                                        {{ $staff ? ($reply->admin->name ?? 'پشتیبانی') : ($reply->user->name ?? 'کاربر') }}
                                    </span>
                                    <span class="text-slate-400" dir="ltr">{{ $reply->created_at->format('Y-m-d H:i') }}</span>
                                </div>
                                <div class="rounded-2xl px-4 py-3 text-[14px] leading-7 whitespace-pre-line break-words
                                            {{ $staff ? 'bg-brand-50 text-slate-800 ring-1 ring-brand-100 rounded-tl-sm' : 'bg-slate-50 text-slate-700 ring-1 ring-slate-200 rounded-tr-sm' }}">{{ $reply->message }}</div>

                                @if($reply->attachments->isNotEmpty())
                                    <div class="flex flex-wrap gap-2 mt-2 {{ $staff ? 'justify-end' : '' }}">
                                        @foreach($reply->attachments as $attachment)
                                            <a href="{{ $attachment->url }}" target="_blank" rel="noopener" class="block">
                                                <img src="{{ $attachment->url }}" alt="{{ $attachment->original_name }}"
                                                     class="w-24 h-24 sm:w-32 sm:h-32 rounded-xl object-cover ring-1 ring-slate-200 hover:opacity-90 transition">
                                            </a>
                                        @endforeach
                                    </div>
                                @endif
                            </div>
                        </div>
                    @empty
                        <p class="text-center text-slate-400 py-6">پیامی در این تیکت نیست.</p>
                    @endforelse
                </div>
            </section>
            <script>
                // با باز شدن تیکت، آخرین پیام‌ها دیده شوند
                (function () {
                    var t = document.getElementById('ticket-thread');
                    var toBottom = function () { t.scrollTop = t.scrollHeight; };
                    toBottom();
                    window.addEventListener('load', toBottom); // بعد از لود عکس‌های ضمیمه دوباره
                })();
            </script>

            {{-- ===================== فرم پاسخ ===================== --}}
            @if(!$isClosed)
                <form method="POST" action="{{ route($area.'.tickets.reply', $ticket) }}" enctype="multipart/form-data"
                      class="bg-white rounded-2xl shadow-sm ring-1 ring-slate-200/70 p-4 sm:p-6">
                    @csrf
                    <label for="reply-message" class="block text-sm font-semibold text-slate-700 mb-2">پاسخ شما</label>
                    <textarea id="reply-message" name="message" rows="5" required placeholder="پاسخ خود را بنویسید..."
                              class="w-full rounded-xl border border-slate-300 bg-white px-4 py-3 text-[14px] leading-7 text-slate-800 placeholder:text-slate-400
                                     outline-none focus:border-brand-500 focus:ring-4 focus:ring-brand-100 transition">{{ old('message') }}</textarea>
                    @error('message')<small class="text-red-500 text-xs mt-1 block">{{ $message }}</small>@enderror

                    <div class="mt-4">
                        <label class="block text-xs font-medium text-slate-500 mb-1.5">ضمیمه تصویر (اختیاری، حداکثر ۵ عکس)</label>
                        <input type="file" name="images[]" accept="image/*" multiple
                               class="block w-full text-sm text-slate-600 rounded-xl border border-dashed border-slate-300 p-2
                                      file:ml-3 file:py-1.5 file:px-4 file:rounded-lg file:border-0 file:text-sm file:font-medium file:bg-brand-50 file:text-brand-700 hover:file:bg-brand-100 file:cursor-pointer">
                        @error('images')<small class="text-red-500 text-xs mt-1 block">{{ $message }}</small>@enderror
                        @error('images.*')<small class="text-red-500 text-xs mt-1 block">{{ $message }}</small>@enderror
                    </div>

                    <div class="mt-5 pt-5 border-t border-slate-100 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
                        {{-- پیامک: پیش‌فرض خاموش --}}
                        <label class="flex items-center gap-3 select-none {{ $ticketUser?->phone ? 'cursor-pointer' : 'opacity-50 cursor-not-allowed' }}">
                            <span class="relative inline-flex shrink-0">
                                <input type="checkbox" name="send_sms" value="1" class="peer sr-only" @disabled(!$ticketUser?->phone)>
                                <span class="w-11 h-6 rounded-full bg-slate-300 transition-colors peer-checked:bg-brand-600 peer-focus-visible:ring-4 peer-focus-visible:ring-brand-100"></span>
                                <span class="absolute top-0.5 right-0.5 w-5 h-5 rounded-full bg-white shadow transition-transform peer-checked:-translate-x-5"></span>
                            </span>
                            <span>
                                <span class="block text-sm font-medium text-slate-700">ارسال پیامک اطلاع‌رسانی به کاربر</span>
                                <span class="block text-xs text-slate-400">
                                    @if($ticketUser?->phone)
                                        پیش‌فرض خاموش است؛ فقط اگر روشن کنید به <span dir="ltr">{{ $ticketUser->phone }}</span> پیامک می‌رود.
                                    @else
                                        کاربر شماره موبایل ندارد.
                                    @endif
                                </span>
                            </span>
                        </label>

                        <button type="submit"
                                class="inline-flex items-center justify-center gap-2 px-6 py-2.5 rounded-xl bg-brand-600 hover:bg-brand-700 text-white text-sm font-semibold shadow-sm transition-colors">
                            <svg xmlns="http://www.w3.org/2000/svg" class="w-4 h-4 -scale-x-100" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="22" y1="2" x2="11" y2="13"/><polygon points="22 2 15 22 11 13 2 9 22 2"/></svg>
                            ارسال پاسخ
                        </button>
                    </div>
                </form>
            @else
                <div class="rounded-2xl bg-slate-50 ring-1 ring-slate-200 text-slate-500 text-sm text-center px-4 py-4">این تیکت بسته شده است.</div>
            @endif
        </div>

        {{-- ===================== اطلاعات کاربر ===================== --}}
        <aside class="bg-white rounded-2xl shadow-sm ring-1 ring-slate-200/70 p-5 lg:sticky lg:top-20">
            <div class="flex items-center gap-3 mb-4">
                <div class="shrink-0 w-12 h-12 rounded-full bg-slate-200 text-slate-600 flex items-center justify-center text-lg font-bold">{{ $initial }}</div>
                <div class="min-w-0">
                    <div class="font-semibold text-slate-800 truncate">{{ $ticketUser->name ?? 'بدون نام' }}</div>
                    <div class="text-xs text-slate-400">کاربر #{{ $ticketUser->id ?? '—' }}</div>
                </div>
            </div>

            @php
                [$pkgKey, $pkgTitle, $pkgNote] = $package;
                $pkgClass = [
                    'active'  => 'bg-emerald-50 ring-emerald-200 text-emerald-800',
                    'expired' => 'bg-amber-50 ring-amber-200 text-amber-800',
                    'none'    => 'bg-slate-50 ring-slate-200 text-slate-600',
                ][$pkgKey];
            @endphp
            <div class="mb-4 rounded-xl ring-1 px-3.5 py-3 {{ $pkgClass }}">
                <div class="text-[11px] opacity-70 mb-0.5">وضعیت پکیج</div>
                <div class="font-semibold text-[13px]">{{ $pkgTitle }}</div>
                @if($pkgNote)
                    <div class="text-xs opacity-80 mt-0.5">{{ $pkgNote }}</div>
                @endif
            </div>

            <dl class="text-[13px] divide-y divide-slate-100">
                <div class="flex justify-between gap-3 py-2">
                    <dt class="text-slate-400">موبایل</dt>
                    <dd class="text-slate-700 truncate" dir="ltr">{{ $ticketUser->phone ?? '—' }}</dd>
                </div>
                <div class="flex justify-between gap-3 py-2">
                    <dt class="text-slate-400">ایمیل</dt>
                    <dd class="text-slate-700 truncate" dir="ltr">{{ $ticketUser->email ?? '—' }}</dd>
                </div>
                <div class="flex justify-between gap-3 py-2">
                    <dt class="text-slate-400">ایجاد تیکت</dt>
                    <dd class="text-slate-700" dir="ltr">{{ $ticket->created_at?->format('Y-m-d H:i') }}</dd>
                </div>
                <div class="flex justify-between gap-3 py-2">
                    <dt class="text-slate-400">آخرین پیام</dt>
                    <dd class="text-slate-700" dir="ltr">{{ $ticket->last_reply_at?->format('Y-m-d H:i') ?? '—' }}</dd>
                </div>
            </dl>

            <div class="flex flex-col gap-2 mt-5">
                @if($area === 'support' && !$ticket->isReferredPending())
                    <details class="group rounded-xl ring-1 ring-violet-200 bg-violet-50/60 open:bg-violet-50">
                        <summary class="list-none cursor-pointer select-none px-4 py-2 text-sm font-medium text-violet-700 text-center">
                            ارجاع به مدیر
                        </summary>
                        <form method="POST" action="{{ route('support.tickets.refer', $ticket) }}" class="px-3 pb-3">
                            @csrf
                            <textarea name="note" rows="3" maxlength="2000" placeholder="چرا ارجاع می‌دی؟ (اختیاری)"
                                      class="w-full rounded-lg border border-violet-200 bg-white px-3 py-2 text-[13px] leading-6 outline-none focus:border-violet-400 focus:ring-4 focus:ring-violet-100 transition"></textarea>
                            <button type="submit" class="mt-2 w-full px-4 py-2 rounded-lg bg-violet-600 hover:bg-violet-700 text-white text-sm font-semibold transition-colors">
                                ارسال برای مدیر
                            </button>
                        </form>
                    </details>
                @endif

                @if($ticketUser && $area === 'admin')
                    <a href="{{ route('admin.users.show', $ticketUser->id) }}"
                       class="inline-flex items-center justify-center px-4 py-2 rounded-xl text-sm font-medium ring-1 ring-slate-200 text-slate-600 hover:bg-slate-50 transition">
                        پروفایل کاربر
                    </a>
                    <form action="{{ route('admin.users.impersonate', $ticketUser->id) }}" method="POST" target="_blank"
                          onsubmit="return confirm('وارد حساب کاربر #{{ $ticketUser->id }} ({{ e($ticketUser->name) }}) بشی؟');">
                        @csrf
                        <button type="submit"
                                class="w-full inline-flex items-center justify-center gap-1.5 px-4 py-2 rounded-xl text-sm font-medium ring-1 ring-emerald-200 text-emerald-700 bg-emerald-50 hover:bg-emerald-100 transition">
                            ورود به حساب کاربر
                        </button>
                    </form>
                @endif

                @if(!$isClosed)
                    <form method="POST" action="{{ route($area.'.tickets.close', $ticket) }}" onsubmit="return confirm('این تیکت بسته بشه؟');">
                        @csrf
                        <button type="submit"
                                class="w-full px-4 py-2 rounded-xl text-sm font-medium ring-1 ring-red-200 text-red-600 bg-red-50 hover:bg-red-100 transition">
                            بستن تیکت
                        </button>
                    </form>
                @endif
            </div>
        </aside>
    </div>
</div>
@endsection
