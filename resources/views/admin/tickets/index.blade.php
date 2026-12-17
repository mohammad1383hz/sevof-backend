@extends('layouts.admin')

@section('content')
@php
    $area = $panelArea ?? 'admin';
    $statusMap = [
        'open'     => ['در انتظار پاسخ', 'bg-amber-50 text-amber-700 ring-amber-200'],
        'answered' => ['پاسخ داده شده', 'bg-emerald-50 text-emerald-700 ring-emerald-200'],
        'closed'   => ['بسته شده', 'bg-slate-100 text-slate-500 ring-slate-200'],
    ];
    $priorityMap = [
        'high'   => ['زیاد', 'text-red-600'],
        'normal' => ['معمولی', 'text-slate-600'],
        'low'    => ['کم', 'text-slate-400'],
    ];
    $tabs = [
        'open'     => ['بی‌پاسخ', $counts['open'] ?? 0],
        'referred' => [$area === 'admin' ? 'ارجاع‌شده به من' : 'ارجاع‌شده به مدیر', $counts['referred'] ?? 0],
        ''         => ['همه', null],
        'answered' => ['پاسخ داده شده', null],
        'closed'   => ['بسته شده', null],
    ];
@endphp

<div class="max-w-6xl mx-auto">
    <div class="flex flex-col lg:flex-row lg:items-end lg:justify-between gap-4 mb-5">
        <div>
            <h1 class="text-lg sm:text-xl font-bold text-slate-800">تیکت‌های پشتیبانی</h1>
            <p class="text-[13px] text-slate-500 mt-1">{{ number_format($tickets->total()) }} تیکت</p>
        </div>

        {{-- فیلتر وضعیت؛ در موبایل افقی اسکرول می‌خورد --}}
        <nav class="flex gap-1 p-1 bg-white rounded-xl ring-1 ring-slate-200/70 shadow-sm overflow-x-auto -mx-1 sm:mx-0">
            @foreach($tabs as $value => [$label, $badge])
                @php $active = (string) $status === (string) $value; @endphp
                <a href="{{ route($area.'.tickets.index', $value ? ['status' => $value] : []) }}"
                   class="inline-flex items-center gap-1.5 px-3.5 py-1.5 rounded-lg text-[13px] whitespace-nowrap transition-colors
                          {{ $active ? 'bg-brand-600 text-white font-medium' : 'text-slate-600 hover:bg-slate-100' }}">
                    {{ $label }}
                    @if($badge)
                        <span class="min-w-5 h-5 px-1.5 inline-flex items-center justify-center rounded-full text-[11px] font-bold
                                     {{ $active ? 'bg-white/25 text-white' : ($value === 'referred' ? 'bg-violet-100 text-violet-700' : 'bg-amber-100 text-amber-700') }}">{{ $badge }}</span>
                    @endif
                </a>
            @endforeach
        </nav>
    </div>

    @if(session('success'))
        <div class="mb-4 flex items-center gap-2 rounded-xl bg-emerald-50 ring-1 ring-emerald-200 text-emerald-700 text-sm px-4 py-3">
            <svg xmlns="http://www.w3.org/2000/svg" class="w-5 h-5 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="20 6 9 17 4 12"/></svg>
            {{ session('success') }}
        </div>
    @endif

    <section class="bg-white rounded-2xl shadow-sm ring-1 ring-slate-200/70 overflow-hidden">
        {{-- جدول دسکتاپ --}}
        <div class="hidden md:block overflow-x-auto">
            <table class="w-full text-[13px] text-right">
                <thead class="bg-slate-50 text-slate-500 text-xs">
                    <tr>
                        <th class="py-3 px-4 font-medium">موضوع</th>
                        <th class="py-3 px-4 font-medium">کاربر</th>
                        <th class="py-3 px-4 font-medium">اولویت</th>
                        <th class="py-3 px-4 font-medium">وضعیت</th>
                        <th class="py-3 px-4 font-medium">آخرین پاسخ کارشناس</th>
                        <th class="py-3 px-4 font-medium">آخرین پیام</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                @forelse($tickets as $ticket)
                    @php
                        [$sLabel, $sClass] = $statusMap[$ticket->status] ?? [$ticket->status, 'bg-slate-100 text-slate-500 ring-slate-200'];
                        [$pLabel, $pClass] = $priorityMap[$ticket->priority] ?? [$ticket->priority ?: '—', 'text-slate-500'];
                        $url = route($area.'.tickets.show', $ticket);
                    @endphp
                    <tr class="hover:bg-slate-50/80 cursor-pointer transition-colors" onclick="location.href='{{ $url }}'">
                        <td class="py-3.5 px-4 max-w-[280px]">
                            <a href="{{ $url }}" class="block font-medium text-slate-800 truncate hover:text-brand-600">{{ $ticket->subject }}</a>
                            <span class="text-xs text-slate-400 font-mono" dir="ltr">#{{ $ticket->id }}</span>
                            @if($ticket->isReferredPending())
                                <span class="mr-1 inline-flex items-center px-2 py-0.5 rounded-full text-[11px] font-medium bg-violet-50 text-violet-700 ring-1 ring-violet-200">ارجاع به مدیر</span>
                            @endif
                        </td>
                        <td class="py-3.5 px-4">
                            <div class="text-slate-700">{{ $ticket->user->name ?? '—' }}</div>
                            <div class="text-xs text-slate-400" dir="ltr">{{ $ticket->user->phone ?? $ticket->user->email ?? '' }}</div>
                        </td>
                        <td class="py-3.5 px-4 font-medium {{ $pClass }}">{{ $pLabel }}</td>
                        <td class="py-3.5 px-4">
                            <span class="inline-flex items-center px-2.5 py-1 rounded-full text-xs font-medium ring-1 whitespace-nowrap {{ $sClass }}">{{ $sLabel }}</span>
                        </td>
                        <td class="py-3.5 px-4 text-slate-600">{{ $ticket->latestStaffReply?->admin?->name ?? '—' }}</td>
                        <td class="py-3.5 px-4 text-slate-500 text-xs whitespace-nowrap" dir="ltr">{{ $ticket->last_reply_at?->format('Y-m-d H:i') ?? '—' }}</td>
                    </tr>
                @empty
                    <tr><td colspan="6" class="py-12 text-center text-slate-400">تیکتی یافت نشد.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>

        {{-- کارت‌های موبایل --}}
        <div class="md:hidden divide-y divide-slate-100">
            @forelse($tickets as $ticket)
                @php
                    [$sLabel, $sClass] = $statusMap[$ticket->status] ?? [$ticket->status, 'bg-slate-100 text-slate-500 ring-slate-200'];
                    [$pLabel, $pClass] = $priorityMap[$ticket->priority] ?? [$ticket->priority ?: '—', 'text-slate-500'];
                @endphp
                <a href="{{ route($area.'.tickets.show', $ticket) }}" class="block p-4 active:bg-slate-50">
                    <div class="flex items-start justify-between gap-3 mb-2">
                        <span class="text-sm font-medium text-slate-800 line-clamp-2">{{ $ticket->subject }}</span>
                        <span class="shrink-0 inline-flex items-center px-2 py-0.5 rounded-full text-[11px] font-medium ring-1 whitespace-nowrap {{ $sClass }}">{{ $sLabel }}</span>
                    </div>
                    @if($ticket->isReferredPending())
                        <span class="inline-flex mb-2 items-center px-2 py-0.5 rounded-full text-[11px] font-medium bg-violet-50 text-violet-700 ring-1 ring-violet-200">ارجاع به مدیر</span>
                    @endif
                    <div class="flex items-center justify-between gap-2 text-xs text-slate-500">
                        <span class="truncate">{{ $ticket->user->name ?? '—' }} · <span class="{{ $pClass }}">اولویت {{ $pLabel }}</span></span>
                        <span class="shrink-0" dir="ltr">{{ $ticket->last_reply_at?->format('m-d H:i') ?? '—' }}</span>
                    </div>
                    @if($ticket->latestStaffReply?->admin)
                        <div class="text-[11px] text-slate-400 mt-1">آخرین پاسخ: {{ $ticket->latestStaffReply->admin->name }}</div>
                    @endif
                </a>
            @empty
                <div class="py-12 text-center text-slate-400 text-sm">تیکتی یافت نشد.</div>
            @endforelse
        </div>
    </section>

    <div class="mt-5">{{ $tickets->links() }}</div>
</div>
@endsection
