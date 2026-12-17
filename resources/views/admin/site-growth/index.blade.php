@extends('layouts.admin', ['title' => 'رشد سایت‌ها و نتایج یوتیکس'])

@php
    $fa = fn ($v) => strtr((string) $v, ['0' => '۰', '1' => '۱', '2' => '۲', '3' => '۳', '4' => '۴', '5' => '۵', '6' => '۶', '7' => '۷', '8' => '۸', '9' => '۹', '.' => '٫', ',' => '٬', '-' => '−']);
    $n = fn ($v) => $fa(number_format((float) $v));
    $p = fn ($v) => $v === null ? '—' : $fa(rtrim(rtrim(number_format(abs((float) $v), 1, '.', ''), '0'), '.')).'٪';
    $chg = fn ($v) => $v === null ? '—' : ($v >= 0 ? '↑ ' : '↓ ').$p($v);
    $jd = fn ($c, $f = '%d %B %Y') => $fa(\Morilog\Jalali\Jalalian::fromCarbon(\Carbon\Carbon::parse($c))->format($f));
    $verdicts = ['growing' => ['رشد', ''], 'stable' => ['ثابت', 'gold'], 'declining' => ['افت', 'red'], 'low_data' => ['داده‌ی کم', 'gray']];
    $spark = function (array $values, int $w = 120, int $h = 28) {
        $max = max(1, max($values ?: [0]));
        $step = count($values) > 1 ? $w / (count($values) - 1) : $w;
        return collect($values)->map(fn ($v, $i) => round($i * $step, 1).','.round($h - ($v / $max) * ($h - 2) - 1, 1))->implode(' ');
    };
    $since = $r['since'];
    $recent = $r['recent'];
@endphp

@push('styles')
    @include('admin.partials.report-styles')
    <style>
        .tabs { display:flex; gap:6px; margin:0 0 16px; }
        .tabs a { padding:9px 18px; border-radius:999px; font-weight:800; font-size:13px; background:#fff; border:1px solid #E8ECE9; color:var(--ink2); }
        .tabs a.on { background:var(--moss); color:#fff; border-color:var(--moss); }
        .split { display:flex; height:14px; border-radius:99px; overflow:hidden; background:#EEF2EF; margin:12px 0 8px; }
        .split i { display:block; height:100%; }
        .pill.gray { background:#EFEDE6; color:#6b7a74; }
        .show-card { background:#fff; border:1px solid #E8ECE9; border-radius:22px; padding:18px 20px; box-shadow:0 10px 30px -22px rgba(20,86,76,.45); }
        .show-card .big { font-size:34px; font-weight:900; color:var(--moss); line-height:1.1; }
        .mbars { display:flex; align-items:flex-end; gap:3px; height:70px; margin-top:12px; }
        .mbars i { flex:1; border-radius:4px 4px 2px 2px; background:#C9D9D4; min-height:2px; }
        .mbars i.after { background:var(--moss); }
        .act span { display:inline-block; font-size:11px; font-weight:800; padding:2px 9px; border-radius:99px; background:#F1F6F4; color:var(--deep); margin:2px 0 2px 4px; }
    </style>
@endpush

@section('content')
<div class="ch">
    <div class="ch-hero">
        <div class="act" style="position:absolute;left:24px;top:24px;z-index:1;display:flex;gap:8px">
            <a style="background:rgba(255,255,255,.12);border:1px solid rgba(255,255,255,.25);color:#fff;padding:7px 14px;border-radius:999px;font-size:12px" href="{{ route('admin.site-growth.index', ['tab' => $tab, 'refresh' => 1]) }}">محاسبه‌ی دوباره</a>
        </div>
        <h1>رشد سایت‌های متصل به سرچ کنسول</h1>
        <p>کلیک واقعی گوگل، روزبه‌روز، از {{ $r['history_from'] ? $jd($r['history_from']) : '—' }} · به‌روز تا {{ $jd($r['generated_at'], '%d %B، H:i') }}</p>
        <div class="ch-kpis">
            <div class="ch-kpi"><small>سایت متصل به سرچ کنسول</small><b>{{ $n($r['connected']) }}</b><span>{{ $n($r['with_history']) }} با تاریخچه‌ی کلیک</span></div>
            <div class="ch-kpi"><small>رشد از شروع یوتیکس</small><b>{{ $p($since['growing_pct']) }}</b><span>{{ $n($since['growing']) }} از {{ $n($since['judged']) }} سایت</span></div>
            <div class="ch-kpi"><small>افت از شروع یوتیکس</small><b>{{ $p($since['declining_pct']) }}</b><span>{{ $n($since['declining']) }} سایت · ثابت {{ $p($since['stable_pct']) }}</span></div>
            <div class="ch-kpi"><small>تغییر میانه‌ی کلیک</small><b>{{ $chg($since['median_change']) }}</b><span>از شروع یوتیکس</span></div>
            <div class="ch-kpi"><small>ماه اخیر: رشد / افت</small><b>{{ $p($recent['growing_pct']) }}</b><span>افت {{ $p($recent['declining_pct']) }} · {{ $n($recent['judged']) }} سایت</span></div>
            <div class="ch-kpi"><small>نتیجه‌ی قابل نمایش</small><b>{{ $n(count($r['showcase'])) }}</b><span>رشد ≥ {{ $fa(\App\Services\Admin\SiteGrowthReport::SHOWCASE_MIN_GROWTH) }}٪ با کار یوتیکس</span></div>
        </div>
    </div>

    <div class="tabs">
        <a href="{{ route('admin.site-growth.index', ['tab' => 'reality']) }}" class="{{ $tab === 'reality' ? 'on' : '' }}">واقعیت (همه‌ی سایت‌ها)</a>
        <a href="{{ route('admin.site-growth.index', ['tab' => 'showcase']) }}" class="{{ $tab === 'showcase' ? 'on' : '' }}">نتایج برای تبلیغ ({{ $n(count($r['showcase'])) }})</a>
    </div>

@if($tab === 'reality')
    <div class="ch-grid">
        @foreach([['از شروع یوتیکس', $since, '۲۸ روز آخر در برابر ۲۸ روزِ قبل از اضافه شدن سایت به یوتیکس. فقط سایت‌هایی که دست‌کم ۲۸ روز با یوتیکس بوده‌اند.'],
                  ['ماه اخیر', $recent, '۲۸ روز آخر در برابر ۲۸ روز قبلش. فصل و نوسان‌های خود گوگل هم در این عدد هست.']] as [$title, $s, $sub])
            <div class="ch-card">
                <h3>{{ $title }}</h3>
                <p class="sub">{{ $sub }} سایت‌هایی که در دوره‌ی پایه کمتر از {{ $fa(\App\Services\Admin\SiteGrowthReport::MIN_CLICKS) }} کلیک داشته‌اند ({{ $n($s['low_data']) }} سایت) حساب نشده‌اند.</p>
                <div class="split">
                    <i style="width: {{ $s['growing_pct'] ?? 0 }}%; background: var(--moss)"></i>
                    <i style="width: {{ $s['stable_pct'] ?? 0 }}%; background: var(--gold)"></i>
                    <i style="width: {{ $s['declining_pct'] ?? 0 }}%; background: var(--clay)"></i>
                </div>
                <div class="legend" style="margin-top:0">
                    <span><i style="background:var(--moss)"></i>رشد {{ $p($s['growing_pct']) }} ({{ $n($s['growing']) }})</span>
                    <span><i style="background:var(--gold)"></i>ثابت {{ $p($s['stable_pct']) }} ({{ $n($s['stable']) }})</span>
                    <span><i style="background:var(--clay)"></i>افت {{ $p($s['declining_pct']) }} ({{ $n($s['declining']) }})</span>
                </div>
                @php $maxB = max(1, collect($s['buckets'])->max('count')); @endphp
                <div style="margin-top:14px">
                    @foreach($s['buckets'] as $i => $b)
                        <div class="hb"><span>{{ $b['label'] }}</span><span class="t"><i style="width: {{ 100 * $b['count'] / $maxB }}%; background: {{ $i < 2 ? 'var(--clay)' : ($i === 2 ? 'var(--gold)' : 'var(--moss)') }}"></i></span><b>{{ $n($b['count']) }}</b></div>
                    @endforeach
                </div>
                <p class="note">جمع کلیک این سایت‌ها: {{ $n($s['clicks_before']) }} ← {{ $n($s['clicks_after']) }} ({{ $chg($s['clicks_before'] ? 100 * ($s['clicks_after'] - $s['clicks_before']) / $s['clicks_before'] : null) }}) · تغییر میانه {{ $chg($s['median_change']) }}</p>
            </div>
        @endforeach

        <div class="ch-card">
            <h3>آیا کار یوتیکس فرق می‌گذارد؟</h3>
            <p class="sub">رشد از شروع یوتیکس، برای سایت‌هایی که یوتیکس واقعاً رویشان کار کرده (مقاله‌ی منتشرشده، آپدیت مقاله یا سئوی محصول) در برابر سایت‌هایی که فقط وصل شده‌اند.</p>
            @foreach([['با کار یوتیکس', $r['since_active']], ['بدون کار یوتیکس', $r['since_inactive']]] as [$label, $s])
                <div class="cmp">
                    <div class="h"><div>{{ $label }}</div><span>{{ $n($s['judged']) }} سایت · میانه {{ $chg($s['median_change']) }}</span></div>
                    <div class="r"><span>رشد</span><span class="t"><i style="width: {{ $s['growing_pct'] ?? 0 }}%; background: var(--moss)"></i></span><b>{{ $p($s['growing_pct']) }}</b></div>
                    <div class="r"><span>افت</span><span class="t"><i style="width: {{ $s['declining_pct'] ?? 0 }}%; background: var(--clay)"></i></span><b>{{ $p($s['declining_pct']) }}</b></div>
                </div>
            @endforeach
            <p class="note">همبستگی است نه اثبات: صاحب سایتی که با یوتیکس کار می‌کند معمولاً روی سایتش فعال‌تر هم هست.</p>
        </div>
    </div>

    <div class="ch-sec">همه‌ی سایت‌ها</div>
    <div class="ch-card">
        <div class="scroll"><table class="ch-table">
            <thead><tr><th>سایت</th><th>صاحب</th><th>از</th><th>کار یوتیکس</th><th>کلیک ۲۸ روز قبل از یوتیکس ← اکنون</th><th>از شروع</th><th>ماه اخیر</th><th>۲۶ هفته</th></tr></thead>
            <tbody>
            @foreach($r['sites'] as $s)
                <tr>
                    <td dir="ltr" style="text-align:right;font-weight:700"><a href="https://{{ $s['domain'] }}" target="_blank" rel="noopener">{{ $s['domain'] }}</a></td>
                    <td>{{ $s['owner'] ?: '—' }} @if($s['paid'])<span class="pill">پولی</span>@endif</td>
                    <td class="num">{{ $jd($s['joined'], '%d %B') }}</td>
                    <td class="act">
                        @if($s['activity']['articles'])<span>{{ $n($s['activity']['articles']) }} مقاله</span>@endif
                        @if($s['activity']['refreshes'])<span>{{ $n($s['activity']['refreshes']) }} آپدیت</span>@endif
                        @if($s['activity']['product_seo'])<span>{{ $n($s['activity']['product_seo']) }} محصول</span>@endif
                        @if(! $s['active'])<span style="background:#F7F5F0;color:#8b968f">هیچ</span>@endif
                    </td>
                    <td class="num">{{ $s['since'] ? $n($s['since']['clicks_before']).' ← '.$n($s['since']['clicks_after']) : '—' }}</td>
                    <td>@if($s['since'])<span class="pill {{ $verdicts[$s['since']['verdict']][1] }}">{{ $s['since']['verdict'] === 'low_data' ? $verdicts['low_data'][0] : $chg($s['since']['change']) }}</span>@else <small style="color:#8b968f">کمتر از ۲۸ روز</small> @endif</td>
                    <td><span class="pill {{ $verdicts[$s['recent']['verdict']][1] }}">{{ $s['recent']['verdict'] === 'low_data' ? $verdicts['low_data'][0] : $chg($s['recent']['change']) }}</span></td>
                    <td><svg width="120" height="28" viewBox="0 0 120 28"><polyline fill="none" stroke="#1B6F63" stroke-width="1.6" points="{{ $spark($s['weekly']->all()) }}"/></svg></td>
                </tr>
            @endforeach
            </tbody>
        </table></div>
    </div>
@else
    <div class="ch-insights">
        <h2>نتایج قابل انتشار</h2>
        <ul>
            <li>سایت‌هایی که از شروع یوتیکس دست‌کم {{ $fa(\App\Services\Admin\SiteGrowthReport::SHOWCASE_MIN_GROWTH) }}٪ کلیک بیشتر گرفته‌اند، در دوره‌ی پایه دست‌کم {{ $fa(\App\Services\Admin\SiteGrowthReport::SHOWCASE_MIN_BASELINE) }} کلیک داشته‌اند (رشد واقعی، نه از ۳ به ۹) و یوتیکس واقعاً رویشان کار کرده (دست‌کم ۳ مقاله، ۳ مقاله‌ی آپدیت‌شده یا ۱۰ محصول سئوشده)؛ به ترتیب بیشترین کلیک اضافه.</li>
            <li>سایت‌هایی که هنوز ۲۸ روز با یوتیکس نبوده‌اند با «ماه اخیر» سنجیده شده‌اند و برچسبش را دارند.</li>
            <li>قبل از انتشار نام یا دامنه‌ی سایت، از صاحبش اجازه بگیرید؛ بدون اجازه با حوزه‌ی کاری (مثلاً «فروشگاه کفش زنانه») معرفی کنید.</li>
        </ul>
        <div style="display:flex;gap:8px;margin-top:12px;flex-wrap:wrap">
            <a class="pill" style="padding:8px 16px;font-size:12px" href="{{ route('admin.site-growth.export', ['format' => 'json']) }}">⬇ خروجی برای طراحی استوری (JSON)</a>
            <a class="pill gold" style="padding:8px 16px;font-size:12px" href="{{ route('admin.site-growth.export', ['format' => 'csv']) }}">⬇ خروجی اکسل (CSV)</a>
        </div>
    </div>

    @if(count($r['showcase']) === 0)
        <div class="ch-card"><p class="sub" style="margin:0">هنوز سایتی با این معیارها نیست.</p></div>
    @endif

    <div class="ch-grid">
        @foreach($r['showcase'] as $s)
            @php $c = $s[$s['basis']]; $maxM = max(1, collect($s['monthly'])->max('per_day')); $joinedMonth = $s['joined']->format('Y-m'); @endphp
            <div class="show-card">
                <div style="display:flex;justify-content:space-between;align-items:flex-start;gap:10px">
                    <div>
                        <div dir="ltr" style="text-align:right;font-weight:900;font-size:15px">{{ $s['domain'] }}</div>
                        <div style="font-size:12px;color:#6b7a74;margin-top:2px">{{ \Illuminate\Support\Str::limit((string) $s['niche'], 60) }}</div>
                    </div>
                    <span class="pill {{ $s['basis'] === 'since' ? '' : 'gold' }}">{{ $s['basis'] === 'since' ? 'از شروع یوتیکس' : 'ماه اخیر' }}</span>
                </div>
                <div style="display:flex;align-items:baseline;gap:10px;margin-top:12px">
                    <div class="big">{{ $chg($c['change']) }}</div>
                    <div style="font-size:12.5px;color:#6b7a74">کلیک از گوگل در ۲۸ روز<br><b style="color:var(--ink)">{{ $n($c['clicks_before']) }} ← {{ $n($c['clicks_after']) }}</b></div>
                </div>
                <div class="stat" style="margin-top:12px">
                    <div><small>نمایش در گوگل</small><b class="{{ ($c['impressions_change'] ?? 0) >= 0 ? 'up' : 'down' }}">{{ $chg($c['impressions_change']) }}</b></div>
                    <div><small>میانگین جایگاه</small><b style="white-space:nowrap;font-size:16px">{{ $c['position_before'] ? $fa($c['position_before']) : '—' }} ← {{ $c['position_after'] ? $fa($c['position_after']) : '—' }}</b></div>
                    <div><small>کلیک اضافه</small><b class="up">+{{ $n($s['gain']) }}</b></div>
                </div>
                <div class="mbars" title="کلیک ماهانه؛ ستون‌های پررنگ بعد از یوتیکس">
                    @foreach($s['monthly'] as $m)
                        <i class="{{ $m['month'] >= $joinedMonth ? 'after' : '' }}" style="height: {{ max(3, 100 * $m['per_day'] / $maxM) }}%" title="{{ $m['month'] }}: {{ $m['per_day'] }} کلیک در روز"></i>
                    @endforeach
                </div>
                <div class="note" style="margin-top:6px">میانگین کلیک روزانه‌ی هر ماه، {{ $fa(count($s['monthly'])) }} ماه اخیر · پررنگ = بعد از پیوستن به یوتیکس ({{ $jd($s['joined'], '%B %Y') }})</div>
                <div class="act" style="margin-top:8px">
                    @if($s['activity']['articles'])<span>{{ $n($s['activity']['articles']) }} مقاله‌ی یوتیکس</span>@endif
                    @if($s['activity']['refreshes'])<span>{{ $n($s['activity']['refreshes']) }} مقاله‌ی آپدیت‌شده</span>@endif
                    @if($s['activity']['product_seo'])<span>{{ $n($s['activity']['product_seo']) }} محصول سئوشده</span>@endif
                </div>
            </div>
        @endforeach
    </div>
@endif

    <p class="note" style="margin-top:20px">منبع: کلیک و نمایش روزانه‌ی کل هر سایت از سرچ کنسول (search_console_daily، همگام‌سازی شبانه). حساب‌های بدون اتصال فعال سرچ کنسول در این گزارش نیستند. نتیجه ۳۰ دقیقه کش می‌شود.</p>
</div>
@endsection
