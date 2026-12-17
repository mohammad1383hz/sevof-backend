@extends('layouts.admin')
@use('App\Http\Controllers\Admin\AdminSupportController', 'S')

@section('content')
@php
    $periods = [1 => '۲۴ ساعت', 7 => '۷ روز', 30 => '۳۰ روز', 90 => '۹۰ روز'];
    $delayClass = fn ($m) => $m === null ? 'text-slate-400' : ($m > $lateAfter ? 'text-red-600 font-semibold' : ($m > $lateAfter / 2 ? 'text-amber-600' : 'text-emerald-600'));
    $cards = [
        ['تیکت جدید در بازه', number_format($summary['tickets']), null, 'text-slate-800'],
        ['بی‌پاسخ الان', number_format($summary['open']), $summary['oldestOpen'] !== null ? 'قدیمی‌ترین: '.S::duration($summary['oldestOpen']) : null, $summary['open'] ? 'text-amber-600' : 'text-slate-800'],
        ['میانگین زمان پاسخ', S::duration($summary['avg']), null, $delayClass($summary['avg'])],
        ['پاسخ با تأخیر', number_format($summary['late']), 'بیش از '.S::duration($lateAfter), $summary['late'] ? 'text-red-600' : 'text-slate-800'],
        ['ارجاع رسیدگی‌نشده', number_format($summary['referred']), null, $summary['referred'] ? 'text-violet-700' : 'text-slate-800'],
    ];
@endphp

<div class="max-w-6xl mx-auto">
    <div class="flex flex-col sm:flex-row sm:items-end sm:justify-between gap-4 mb-5">
        <div>
            <h1 class="text-lg sm:text-xl font-bold text-slate-800">گزارش پاسخ‌گویی تیکت‌ها</h1>
            <p class="text-[13px] text-slate-500 mt-1">زمان پاسخ = فاصلهٔ پیام کاربر تا اولین پاسخ کارشناس بعد از آن (ساعت واقعی، نه ساعت کاری).</p>
        </div>
        <nav class="flex gap-1 p-1 bg-white rounded-xl ring-1 ring-slate-200/70 shadow-sm overflow-x-auto self-start sm:self-auto">
            @foreach($periods as $d => $label)
                <a href="{{ route('admin.ticket-report', array_filter(['days' => $d, 'admin' => $filterAdmin])) }}"
                   class="px-3.5 py-1.5 rounded-lg text-[13px] whitespace-nowrap transition-colors {{ $days === $d ? 'bg-brand-600 text-white font-medium' : 'text-slate-600 hover:bg-slate-100' }}">{{ $label }}</a>
            @endforeach
        </nav>
    </div>

    {{-- خلاصه --}}
    <div class="grid grid-cols-2 lg:grid-cols-5 gap-3 mb-6">
        @foreach($cards as [$label, $value, $hint, $cls])
            <div class="bg-white rounded-2xl shadow-sm ring-1 ring-slate-200/70 p-4 {{ $loop->last ? 'col-span-2 lg:col-span-1' : '' }}">
                <div class="text-xs text-slate-500">{{ $label }}</div>
                <div class="text-lg sm:text-xl font-bold mt-1 {{ $cls }}">{{ $value }}</div>
                @if($hint)<div class="text-[11px] text-slate-400 mt-0.5">{{ $hint }}</div>@endif
            </div>
        @endforeach
    </div>

    {{-- عملکرد هر کارشناس --}}
    <h2 class="font-semibold text-slate-800 mb-3">عملکرد کارشناس‌ها</h2>
    <section class="bg-white rounded-2xl shadow-sm ring-1 ring-slate-200/70 overflow-hidden mb-8">
        <div class="hidden md:block overflow-x-auto">
            <table class="w-full text-[13px] text-right">
                <thead class="bg-slate-50 text-slate-500 text-xs">
                    <tr>
                        <th class="py-3 px-4 font-medium">کارشناس</th>
                        <th class="py-3 px-4 font-medium">پاسخ‌ها</th>
                        <th class="py-3 px-4 font-medium">تیکت‌ها</th>
                        <th class="py-3 px-4 font-medium">میانگین زمان پاسخ</th>
                        <th class="py-3 px-4 font-medium">بیشترین تأخیر</th>
                        <th class="py-3 px-4 font-medium">با تأخیر</th>
                        <th class="py-3 px-4 font-medium">بسته‌شده</th>
                        <th class="py-3 px-4 font-medium">ارجاع به مدیر</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                @forelse($stats as $st)
                    <tr class="hover:bg-slate-50/80 transition-colors {{ $filterAdmin === $st['admin']->id ? 'bg-brand-50/60' : '' }}">
                        <td class="py-3 px-4">
                            <a href="{{ route('admin.ticket-report', ['days' => $days, 'admin' => $st['admin']->id]) }}" class="font-medium text-slate-800 hover:text-brand-600">{{ $st['admin']->name }}</a>
                            <div class="text-[11px] text-slate-400">{{ $st['admin']->isSupport() ? 'کارشناس' : 'مدیر' }}{{ $st['admin']->is_active ? '' : ' · غیرفعال' }}</div>
                        </td>
                        <td class="py-3 px-4 text-slate-700">{{ number_format($st['replies']) }}</td>
                        <td class="py-3 px-4 text-slate-700">{{ number_format($st['tickets']) }}</td>
                        <td class="py-3 px-4 {{ $delayClass($st['avg']) }}">{{ S::duration($st['avg']) }}</td>
                        <td class="py-3 px-4 {{ $delayClass($st['max']) }}">{{ S::duration($st['max']) }}</td>
                        <td class="py-3 px-4">
                            <span class="{{ $st['late'] ? 'text-red-600 font-semibold' : 'text-slate-400' }}">{{ $st['late'] }}</span>
                            <span class="text-slate-400 text-xs">از {{ $st['answered'] }}</span>
                        </td>
                        <td class="py-3 px-4 text-slate-700">{{ $st['closed'] }}</td>
                        <td class="py-3 px-4 text-slate-700">{{ $st['referred'] }}</td>
                    </tr>
                @empty
                    <tr><td colspan="8" class="py-12 text-center text-slate-400">در این بازه پاسخی ثبت نشده.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>

        <div class="md:hidden divide-y divide-slate-100">
            @forelse($stats as $st)
                <a href="{{ route('admin.ticket-report', ['days' => $days, 'admin' => $st['admin']->id]) }}" class="block p-4 active:bg-slate-50 {{ $filterAdmin === $st['admin']->id ? 'bg-brand-50/60' : '' }}">
                    <div class="flex items-center justify-between mb-2">
                        <span class="font-semibold text-slate-800">{{ $st['admin']->name }}</span>
                        <span class="text-xs text-slate-500">{{ number_format($st['replies']) }} پاسخ · {{ $st['tickets'] }} تیکت</span>
                    </div>
                    <div class="grid grid-cols-2 gap-x-4 gap-y-1.5 text-xs">
                        <div class="text-slate-500">میانگین: <span class="{{ $delayClass($st['avg']) }}">{{ S::duration($st['avg']) }}</span></div>
                        <div class="text-slate-500">بیشترین: <span class="{{ $delayClass($st['max']) }}">{{ S::duration($st['max']) }}</span></div>
                        <div class="text-slate-500">با تأخیر: <span class="{{ $st['late'] ? 'text-red-600 font-semibold' : 'text-slate-700' }}">{{ $st['late'] }} از {{ $st['answered'] }}</span></div>
                        <div class="text-slate-500">بسته: <span class="text-slate-700">{{ $st['closed'] }}</span> · ارجاع: <span class="text-slate-700">{{ $st['referred'] }}</span></div>
                    </div>
                </a>
            @empty
                <div class="py-12 text-center text-slate-400 text-sm">در این بازه پاسخی ثبت نشده.</div>
            @endforelse
        </div>
    </section>

    {{-- تیکت به تیکت --}}
    <div class="flex flex-wrap items-center justify-between gap-2 mb-3">
        <h2 class="font-semibold text-slate-800">
            تیکت‌های این بازه
            @if($filterAdmin)
                <span class="text-sm font-normal text-slate-500">— پاسخ‌داده‌شده توسط {{ $people[$filterAdmin]->name ?? '—' }}</span>
            @endif
        </h2>
        @if($filterAdmin)
            <a href="{{ route('admin.ticket-report', ['days' => $days]) }}" class="text-xs text-brand-600 hover:underline">نمایش همه</a>
        @endif
    </div>
    <section class="bg-white rounded-2xl shadow-sm ring-1 ring-slate-200/70 overflow-hidden">
        <div class="hidden md:block overflow-x-auto">
            <table class="w-full text-[13px] text-right">
                <thead class="bg-slate-50 text-slate-500 text-xs">
                    <tr>
                        <th class="py-3 px-4 font-medium">تیکت</th>
                        <th class="py-3 px-4 font-medium">کاربر</th>
                        <th class="py-3 px-4 font-medium">پاسخ‌دهنده‌ها</th>
                        <th class="py-3 px-4 font-medium">اولین پاسخ بعد از</th>
                        <th class="py-3 px-4 font-medium">بیشترین تأخیر</th>
                        <th class="py-3 px-4 font-medium">منتظر پاسخ</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                @forelse($rows as $row)
                    @php $t = $row['ticket']; $url = route('admin.tickets.show', $t); @endphp
                    <tr class="hover:bg-slate-50/80 cursor-pointer transition-colors" onclick="location.href='{{ $url }}'">
                        <td class="py-3 px-4 max-w-[260px]">
                            <a href="{{ $url }}" class="block font-medium text-slate-800 truncate hover:text-brand-600">{{ $t->subject }}</a>
                            <span class="text-xs text-slate-400 font-mono" dir="ltr">#{{ $t->id }}</span>
                        </td>
                        <td class="py-3 px-4">
                            <div class="text-slate-700">{{ $t->user->name ?? '—' }}</div>
                            <div class="text-xs text-slate-400" dir="ltr">{{ $t->user->phone ?? '' }}</div>
                        </td>
                        <td class="py-3 px-4 text-slate-600">{{ collect($row['responders'])->map(fn ($id) => $people[$id]->name ?? '—')->join('، ') ?: '—' }}</td>
                        <td class="py-3 px-4 {{ $delayClass($row['first']) }}">{{ S::duration($row['first']) }}</td>
                        <td class="py-3 px-4 {{ $delayClass($row['max']) }}">{{ S::duration($row['max']) }}</td>
                        <td class="py-3 px-4">
                            @if($row['waiting'] !== null)
                                <span class="inline-flex px-2 py-0.5 rounded-full text-[11px] font-medium ring-1 {{ $row['waiting'] > $lateAfter ? 'bg-red-50 text-red-600 ring-red-200' : 'bg-amber-50 text-amber-700 ring-amber-200' }}">{{ S::duration($row['waiting']) }}</span>
                            @else
                                <span class="text-slate-300">—</span>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="6" class="py-12 text-center text-slate-400">تیکتی در این بازه نیست.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>

        <div class="md:hidden divide-y divide-slate-100">
            @forelse($rows as $row)
                @php $t = $row['ticket']; @endphp
                <a href="{{ route('admin.tickets.show', $t) }}" class="block p-4 active:bg-slate-50">
                    <div class="flex items-start justify-between gap-3 mb-1.5">
                        <span class="text-sm font-medium text-slate-800 line-clamp-2">{{ $t->subject }}</span>
                        @if($row['waiting'] !== null)
                            <span class="shrink-0 inline-flex px-2 py-0.5 rounded-full text-[11px] font-medium ring-1 {{ $row['waiting'] > $lateAfter ? 'bg-red-50 text-red-600 ring-red-200' : 'bg-amber-50 text-amber-700 ring-amber-200' }}">منتظر {{ S::duration($row['waiting']) }}</span>
                        @endif
                    </div>
                    <div class="text-xs text-slate-500 mb-1">{{ $t->user->name ?? '—' }} · {{ collect($row['responders'])->map(fn ($id) => $people[$id]->name ?? '—')->join('، ') ?: 'بدون پاسخ' }}</div>
                    <div class="flex gap-4 text-xs text-slate-500">
                        <span>اولین پاسخ: <span class="{{ $delayClass($row['first']) }}">{{ S::duration($row['first']) }}</span></span>
                        <span>بیشترین: <span class="{{ $delayClass($row['max']) }}">{{ S::duration($row['max']) }}</span></span>
                    </div>
                </a>
            @empty
                <div class="py-12 text-center text-slate-400 text-sm">تیکتی در این بازه نیست.</div>
            @endforelse
        </div>
    </section>
</div>
@endsection
