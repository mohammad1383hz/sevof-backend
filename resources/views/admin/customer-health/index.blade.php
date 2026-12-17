@extends('layouts.admin', ['title' => 'سلامت مشتری و اثر واقعی یوتیکس'])

@php
    $fa = fn ($v) => strtr((string) $v, ['0' => '۰', '1' => '۱', '2' => '۲', '3' => '۳', '4' => '۴', '5' => '۵', '6' => '۶', '7' => '۷', '8' => '۸', '9' => '۹', '.' => '٫', ',' => '٬']);
    $n = fn ($v) => $fa(number_format((float) $v));
    $p = fn ($v) => $v === null ? '—' : $fa(rtrim(rtrim(number_format((float) $v, 1, '.', ''), '0'), '.')).'٪';
    $toman = fn ($rial) => $fa(number_format($rial / 10 / 1_000_000)).' م';
    $delta = fn ($now, $prev) => $prev > 0 ? (int) round(100 * ($now - $prev) / $prev) : null;
    // فلش به جای +/− تا در متن راست‌به‌چپ جابه‌جا نشود
    $sign = fn ($d) => $d === null ? '' : $fa(abs($d)).'٪ '.($d >= 0 ? '↑' : '↓');
    $jd = fn ($c, $f = '%d %B') => $fa(\Morilog\Jalali\Jalalian::fromCarbon($c)->format($f));

    $m = $r['money'];
    $rn = $r['renewal'];
    $c = $r['content'];
    $reasonLabels = ['price' => 'قیمت', 'quality' => 'کیفیت', 'other' => 'سایر', 'no_website' => 'سایت ندارد', 'not_needed' => 'نیاز ندارم', 'complex' => 'پیچیده بود'];

    // نکته‌های کلیدی از خود داده
    $byUsage = collect($rn['by_usage']);
    $low = $byUsage->take(2);
    $lowRate = $low->sum('n') ? round($low->sum(fn ($b) => $b['n'] * $b['rate']) / $low->sum('n')) : null;
    $high = $byUsage->last();
    $bestFeature = collect($rn['features'])->filter(fn ($f) => $f['with']['n'] >= 10 && $f['without']['n'] >= 10)
        ->sortByDesc(fn ($f) => $f['with']['rate'] - $f['without']['rate'])->first();
    $insights = array_filter([
        $high['n'] ? "مشتری‌هایی که بیش از ۸۰٪ کریدیتشان را مصرف کرده‌اند {$p($high['rate'])} تمدید کرده‌اند؛ کسانی که زیر ۴۰٪ مصرف کرده‌اند فقط {$p($lowRate)}. مصرف = ماندن." : null,
        $bestFeature ? "بیشترین اثر روی تمدید: «{$bestFeature['label']}» — با آن {$p($bestFeature['with']['rate'])}، بدون آن {$p($bestFeature['without']['rate'])}." : null,
        "فقط {$p(collect($rn['features'])->firstWhere('label', 'انتشار مقاله')['adoption'] ?? null)} مشتری‌های پولی تا حالا مقاله‌ای از یوتیکس روی سایتشان منتشر کرده‌اند؛ بقیه تولید کرده‌اند ولی منتشر نکرده‌اند یا اصلاً تولید نکرده‌اند.",
        "{$p($c['with_impressions'])} مقاله‌های منتشرشده (بیش از ۲ هفته) در گوگل نمایش گرفته‌اند و {$p($c['index']['indexed'])} ایندکس شده‌اند. بزرگ‌ترین مانع: «".($c['index']['reasons'][0]['title'] ?? '—')."».",
        $r['refreshes']['effect']['measured'] ? "آپدیت مقاله‌های قدیمی: نمایش {$sign($delta($r['refreshes']['effect']['impressions'], $r['refreshes']['effect']['previous_impressions']))} و کلیک {$sign($delta($r['refreshes']['effect']['clicks'], $r['refreshes']['effect']['previous_clicks']))} در {$n($r['refreshes']['effect']['measured'])} مقاله‌ی قابل اندازه‌گیری." : null,
        $r['products']['effect']['measured'] ? "سئوی محصول: نمایش {$sign($delta($r['products']['effect']['impressions'], $r['products']['effect']['previous_impressions']))} ولی کلیک {$sign($delta($r['products']['effect']['clicks'], $r['products']['effect']['previous_clicks']))} — دیده‌شدن بیشتر شده، کلیک‌گرفتن نه." : null,
    ]);
@endphp

@push('styles')
    @include('admin.partials.report-styles')
@endpush

@section('content')
<div class="ch">
    {{-- ───── سربرگ و شاخص‌های اصلی ───── --}}
    <div class="ch-hero">
        <div class="act">
            <a href="{{ route('admin.customer-health.index', ['refresh' => 1]) }}">محاسبه‌ی دوباره</a>
        </div>
        <h1>سلامت مشتری و اثر واقعی یوتیکس</h1>
        <p>آیا مشتری‌ها برمی‌گردند، چرا می‌مانند، و محتوای ما واقعاً در گوگل دیده و کلیک می‌شود؟ · به‌روز تا {{ $jd($r['generated_at'], '%d %B، H:i') }}</p>
        <div class="ch-kpis">
            <div class="ch-kpi"><small>مشتری پولی</small><b>{{ $n($m['customers']) }}</b><span>تبدیل از کل کاربران {{ $p($m['conversion']) }}</span></div>
            <div class="ch-kpi"><small>فروش کل</small><b>{{ $toman($m['revenue']) }}</b><span>۳۰ روز اخیر {{ $toman($m['last30_revenue']) }} تومان</span></div>
            <div class="ch-kpi"><small>تمدید به‌موقع</small><b>{{ $p($rn['on_time_rate']) }}</b><span>از {{ $n($rn['ended']) }} اشتراک تمام‌شده</span></div>
            <div class="ch-kpi"><small>مشتری تکراری</small><b>{{ $p($m['customers'] ? 100 * $m['repeat_customers'] / $m['customers'] : null) }}</b><span>{{ $n($m['repeat_customers']) }} نفر · {{ $p($m['revenue'] ? 100 * $m['returning_revenue'] / $m['revenue'] : null) }} از فروش</span></div>
            <div class="ch-kpi"><small>مقاله‌ی ایندکس‌شده</small><b>{{ $p($c['index']['indexed']) }}</b><span>از {{ $n($c['index']['checked']) }} مقاله‌ی بررسی‌شده</span></div>
            <div class="ch-kpi"><small>مقاله با نمایش در گوگل</small><b>{{ $p($c['with_impressions']) }}</b><span>{{ $p($c['top10']) }} در صفحه‌ی اول</span></div>
        </div>
    </div>

    @if($insights)
        <div class="ch-insights">
            <h2>نکته‌های کلیدی همین الان</h2>
            <ul>@foreach($insights as $i)<li>{{ $i }}</li>@endforeach</ul>
        </div>
    @endif

    {{-- ───── پول و بازگشت مشتری ───── --}}
    <div class="ch-sec">فروش و بازگشت مشتری</div>
    <div class="ch-grid">
        <div class="ch-card">
            <h3>خریدهای هر ماه: مشتری جدید و برگشتی</h3>
            <p class="sub">هر ستون تعداد پرداخت موفق است؛ بالای ستون فروش آن ماه (میلیون تومان).</p>
            @php $maxPay = max(1, collect($m['monthly'])->max('payments')); @endphp
            <div class="vb">
                @foreach($m['monthly'] as $mo)
                    <div class="col">
                        <div class="v">{{ $toman($mo['revenue']) }}</div>
                        <div class="stack" style="height: {{ max(2, 100 * $mo['payments'] / $maxPay) }}%">
                            <div style="flex: {{ $mo['new'] }}; background: var(--moss)"></div>
                            <div style="flex: {{ $mo['returning'] }}; background: var(--gold)"></div>
                        </div>
                        <div class="l">{{ $mo['label'] }}<small>{{ $n($mo['new']) }} + {{ $n($mo['returning']) }}</small></div>
                    </div>
                @endforeach
            </div>
            <div class="legend"><span><i style="background:var(--moss)"></i>مشتری جدید</span><span><i style="background:var(--gold)"></i>خرید دوباره</span></div>
        </div>

        <div class="ch-card">
            <h3>کوهورت: چند درصد هر ماه برگشتند؟</h3>
            <p class="sub">مشتری‌هایی که اولین خریدشان در آن ماه بوده و بعداً دوباره خریده‌اند (ماه‌های اخیر هنوز فرصت تمدید نداشته‌اند).</p>
            @foreach($m['cohorts'] as $co)
                @php $rate = $co['customers'] ? 100 * $co['returned'] / $co['customers'] : 0; @endphp
                <div class="hb">
                    <span>{{ $co['label'] }} <small style="color:#8b968f">({{ $n($co['customers']) }} نفر)</small></span>
                    <span class="t"><i style="width: {{ $rate }}%"></i></span>
                    <b>{{ $p($rate) }}</b>
                </div>
            @endforeach
            <div class="stat" style="margin-top:16px">
                <div><small>فاصله‌ی خرید اول تا دوم</small><b>{{ $fa((int) round($m['median_days_between'] ?? 0)) }} روز</b></div>
                <div><small>ارتقا به پرو پلاس</small><b>{{ $n($m['upgrades']) }} نفر</b></div>
                <div><small>میانگین ارزش هر مشتری</small><b>{{ $fa(number_format($m['avg_ltv'] / 10 / 1000)) }} هزار</b></div>
            </div>
        </div>

        <div class="ch-card">
            <h3>سبد خرید بر اساس مدت</h3>
            <p class="sub">سهم هر مدت از تعداد پرداخت‌ها و فروش.</p>
            @php
                $periodColors = [1 => 'var(--moss)', 3 => 'var(--gold)', 6 => '#2a8a7b'];
                $totalPay = max(1, collect($m['periods'])->sum('count'));
                $acc = 0; $stops = [];
                foreach ($m['periods'] as $pp) { $from = $acc; $acc += 100 * $pp['count'] / $totalPay; $stops[] = ($periodColors[$pp['months']] ?? '#999')." {$from}% {$acc}%"; }
            @endphp
            <div class="row">
                <div class="donut" style="background: conic-gradient({{ implode(',', $stops) }})"><div><span><b>{{ $n($totalPay) }}</b><small>پرداخت</small></span></div></div>
                <div style="flex:1; min-width:150px">
                    @foreach($m['periods'] as $pp)
                        <div class="hb" style="grid-template-columns: 70px 1fr auto">
                            <span><i style="display:inline-block;width:10px;height:10px;border-radius:3px;background:{{ $periodColors[$pp['months']] ?? '#999' }}"></i> {{ $fa($pp['months']) }} ماهه</span>
                            <span style="font-size:12px;color:#6b7a74">{{ $n($pp['count']) }} خرید</span>
                            <b>{{ $toman($pp['revenue']) }}</b>
                        </div>
                    @endforeach
                </div>
            </div>
            <p class="note">نیمی از مشتری‌ها همان روز ثبت‌نام می‌خرند (میانه {{ $fa(round($m['median_days_to_first_pay'] ?? 0, 1)) }} روز).</p>
        </div>
    </div>

    {{-- ───── چه چیزی مشتری را نگه می‌دارد ───── --}}
    <div class="ch-sec">چه چیزی مشتری را نگه می‌دارد؟</div>
    <div class="ch-grid">
        <div class="ch-card">
            <h3>تمدید بر اساس مصرف کریدیت</h3>
            <p class="sub">درصد تمدید اشتراک‌های تمام‌شده (تا {{ $fa(14) }} روز بعد از پایان)، به تفکیک اینکه چقدر از کریدیتشان را مصرف کرده بودند.</p>
            <div class="vb">
                @foreach($rn['by_usage'] as $b)
                    <div class="col">
                        <div class="v">{{ $p($b['rate']) }}</div>
                        <div class="stack" style="height: {{ max(2, $b['rate'] ?? 0) }}%; background: linear-gradient(180deg, #2a8a7b, var(--deep))"></div>
                        <div class="l">{{ $b['label'] }}<small>{{ $n($b['n']) }} اشتراک</small></div>
                    </div>
                @endforeach
            </div>
            <p class="note">الان {{ $p($rn['active_low_usage']) }} از {{ $n($rn['active']) }} اشتراک فعال کمتر از ۱۰٪ کریدیتشان را مصرف کرده‌اند — این‌ها تمدید نمی‌کنند مگر کمکشان کنیم.</p>
        </div>

        <div class="ch-card">
            <h3>اثر هر فیچر روی تمدید</h3>
            <p class="sub">نرخ تمدید کسانی که قبل از پایان اشتراک از فیچر استفاده کرده‌اند، در برابر بقیه. فقط اشتراک‌هایی حساب شده‌اند که بعد از راه‌اندازی آن فیچر تمام شده‌اند.</p>
            @foreach($rn['features'] as $f)
                @php $lift = ($f['with']['rate'] ?? 0) - ($f['without']['rate'] ?? 0); @endphp
                <div class="cmp">
                    <div class="h"><div>{{ $f['label'] }} @if($f['with']['n'] >= 10 && $lift > 0)<span class="lift">+{{ $fa(round($lift)) }} واحد</span>@endif</div><span>استفاده‌ی مشتری‌ها {{ $p($f['adoption']) }}</span></div>
                    <div class="r"><span>با آن ({{ $n($f['with']['n']) }})</span><span class="t"><i style="width: {{ $f['with']['rate'] ?? 0 }}%; background: var(--moss)"></i></span><b>{{ $p($f['with']['rate']) }}</b></div>
                    <div class="r"><span>بدون ({{ $n($f['without']['n']) }})</span><span class="t"><i style="width: {{ $f['without']['rate'] ?? 0 }}%; background: #B9C2BD"></i></span><b>{{ $p($f['without']['rate']) }}</b></div>
                </div>
            @endforeach
            <p class="note">همبستگی است نه علیت: مشتری جدی‌تر هم بیشتر استفاده می‌کند و هم بیشتر می‌ماند. ولی جهتش روشن است: هر فیچری که مشتری را به نتیجه برساند، ماندن را بیشتر می‌کند.</p>
        </div>

        <div class="ch-card">
            <h3>چرا می‌روند؟ (نظرسنجی خروج، ۹۰ روز)</h3>
            <p class="sub">همه‌ی کاربران، رایگان و پولی.</p>
            @php $maxR = max(1, collect($r['exit_reasons'])->max()); @endphp
            @foreach($r['exit_reasons'] as $key => $cnt)
                <div class="hb"><span>{{ $reasonLabels[$key] ?? $key }}</span><span class="t"><i style="width: {{ 100 * $cnt / $maxR }}%; background: {{ $key === 'quality' ? 'var(--clay)' : 'var(--gold)' }}"></i></span><b>{{ $n($cnt) }}</b></div>
            @endforeach
        </div>
    </div>

    {{-- ───── محتوا در گوگل ───── --}}
    <div class="ch-sec">مقاله‌های یوتیکس در گوگل</div>
    <div class="ch-grid">
        <div class="ch-card">
            <h3>از انتشار تا کلیک</h3>
            <p class="sub">{{ $n($c['published']) }} مقاله منتشر شده؛ {{ $n($c['published_on_gsc']) }} روی سایت‌های متصل به سرچ کنسول. معیار پایین فقط مقاله‌هایی است که دست‌کم ۲ هفته از انتشارشان گذشته ({{ $n($c['mature']) }} مقاله)، در ۲۸ روز اخیر.</p>
            @foreach([['منتشرشده و پخته', 100], ['ایندکس‌شده (کل بررسی‌ها)', $c['index']['indexed']], ['نمایش در گوگل', $c['with_impressions']], ['در صفحه‌ی اول گوگل', $c['top10']], ['حداقل یک کلیک', $c['with_clicks']]] as [$label, $v])
                <div class="hb"><span>{{ $label }}</span><span class="t"><i style="width: {{ $v }}%"></i></span><b>{{ $p($v) }}</b></div>
            @endforeach
            <div class="stat" style="margin-top:14px">
                <div><small>کلیک ۲۸ روز</small><b>{{ $n($c['clicks']) }}</b></div>
                <div><small>نمایش ۲۸ روز</small><b>{{ $n($c['impressions']) }}</b></div>
                <div><small>CTR</small><b>{{ $p($c['ctr']) }}</b></div>
                <div><small>میانگین جایگاه</small><b>{{ $fa($c['position'] ?? '—') }}</b></div>
            </div>
        </div>

        <div class="ch-card">
            <h3>جایگاه مقاله‌ها در گوگل</h3>
            <p class="sub">مقاله‌هایی که نمایش گرفته‌اند، بر اساس میانگین جایگاه.</p>
            @php $maxPos = max(1, collect($c['positions'])->max('count')); @endphp
            <div class="vb">
                @foreach($c['positions'] as $i => $b)
                    <div class="col">
                        <div class="v">{{ $n($b['count']) }}</div>
                        <div class="stack" style="height: {{ max(2, 100 * $b['count'] / $maxPos) }}%; background: {{ $i < 2 ? 'var(--moss)' : ($i < 3 ? 'var(--gold)' : '#C9D0CC') }}"></div>
                        <div class="l">{{ $b['label'] }}</div>
                    </div>
                @endforeach
            </div>
            <h3 style="margin-top:18px; font-size:13.5px">کیفیت بر اساس ماه انتشار</h3>
            @foreach($c['by_month'] as $bm)
                <div class="hb"><span>{{ $bm['label'] }} <small style="color:#8b968f">({{ $n($bm['count']) }})</small></span><span class="t"><i style="width: {{ $bm['with_impressions'] }}%"></i></span><b>{{ $p($bm['with_impressions']) }}</b></div>
            @endforeach
            <p class="note">درصد مقاله‌های هر ماه که در گوگل نمایش گرفته‌اند.</p>
        </div>

        <div class="ch-card">
            <h3>چرا ایندکس نمی‌شوند؟</h3>
            <p class="sub">میانه‌ی زمان تا ایندکس: {{ $fa(round($c['index']['median_days'] ?? 0)) }} روز · مقاله‌های بالای ۳۰ روز: {{ $p($c['index']['old_indexed']) }} ایندکس · {{ $n($c['index']['unchecked']) }} هنوز بررسی نشده.</p>
            @php $maxReason = max(1, collect($c['index']['reasons'])->max('count')); @endphp
            @foreach($c['index']['reasons'] as $reason)
                <div class="hb" style="grid-template-columns: 1fr 70px auto"><span title="{{ $reason['fix'] }}">{{ $reason['title'] }}</span><span class="t"><i style="width: {{ 100 * $reason['count'] / $maxReason }}%; background: var(--clay)"></i></span><b>{{ $n($reason['count']) }}</b></div>
            @endforeach
            <div class="stat" style="margin-top:14px">
                <div><small>سایت‌های متصل (روند کل سایت)</small><b>{{ $n($c['site_trend']['sites']) }}</b></div>
                <div><small>رو به رشد</small><b class="up">{{ $n($c['site_trend']['growing']) }}</b></div>
                <div><small>رو به افت</small><b class="down">{{ $n($c['site_trend']['declining']) }}</b></div>
            </div>
            <p class="note">روند کل کلیک این سایت‌ها نسبت به ۲۸ روز قبل: {{ $sign($delta($c['site_trend']['clicks'], $c['site_trend']['previous_clicks'])) }} (سایت‌های با دست‌کم ۲۰ کلیک).</p>
        </div>

        <div class="ch-card wide">
            <h3>پربازده‌ترین مقاله‌ها</h3>
            <p class="sub">بیشترین کلیک در ۲۸ روز اخیر.</p>
            <div class="scroll"><table class="ch-table">
                <thead><tr><th>مقاله</th><th>سایت</th><th>کلیک</th><th>نمایش</th><th>جایگاه</th><th>نوع</th></tr></thead>
                <tbody>
                @foreach($c['top_pages'] as $tp)
                    <tr>
                        <td><a href="{{ $tp['url'] }}" target="_blank" rel="noopener">{{ \Illuminate\Support\Str::limit($tp['title'], 70) }}</a></td>
                        <td dir="ltr" style="text-align:right">{{ $tp['domain'] }}</td>
                        <td class="num">{{ $n($tp['clicks']) }} @if($tp['previous_clicks'])<small style="color:#8b968f">(قبلاً {{ $n($tp['previous_clicks']) }})</small>@endif</td>
                        <td class="num">{{ $n($tp['impressions']) }}</td>
                        <td class="num">{{ $tp['position'] ? $fa(round($tp['position'], 1)) : '—' }}</td>
                        <td><span class="pill {{ $tp['type'] === 'product_article' ? 'gold' : '' }}">{{ $tp['type'] === 'product_article' ? 'مقاله‌ی محصول' : 'مقاله' }}</span></td>
                    </tr>
                @endforeach
                </tbody>
            </table></div>
        </div>

        <div class="ch-card wide">
            <h3>نتیجه به تفکیک سایت</h3>
            <p class="sub">سهم یوتیکس = کلیک مقاله‌های یوتیکس ÷ کل کلیک سایت در همان ۲۸ روز. روند سایت = کل کلیک سایت نسبت به ۲۸ روز قبل.</p>
            <div class="scroll"><table class="ch-table">
                <thead><tr><th>سایت</th><th>مقاله‌ی پخته</th><th>ایندکس</th><th>با نمایش</th><th>کلیک</th><th>نمایش</th><th>سهم یوتیکس از کلیک</th><th>روند سایت</th></tr></thead>
                <tbody>
                @foreach(collect($c['sites'])->take(25) as $s)
                    <tr>
                        <td dir="ltr" style="text-align:right; font-weight:700">{{ $s['domain'] }}</td>
                        <td class="num">{{ $n($s['pages']) }}</td>
                        <td class="num">{{ $p($s['indexed']) }}</td>
                        <td class="num">{{ $p($s['with_impressions']) }}</td>
                        <td class="num">{{ $n($s['clicks']) }}</td>
                        <td class="num">{{ $n($s['impressions']) }}</td>
                        <td class="num">{{ $p($s['share']) }}</td>
                        <td class="num {{ ($s['site_trend'] ?? 0) >= 0 ? 'up' : 'down' }}">{{ $s['site_trend'] === null ? '—' : $sign($s['site_trend']) }}</td>
                    </tr>
                @endforeach
                </tbody>
            </table></div>
        </div>
    </div>

    {{-- ───── قبل و بعد ───── --}}
    <div class="ch-sec">قبل و بعد از کار یوتیکس</div>
    <div class="ch-grid">
        @foreach([['آپدیت مقاله‌های قدیمی', $r['refreshes'], "{$n($r['refreshes']['applied'])} آپدیت اعمال‌شده روی {$n($r['refreshes']['sites'])} سایت · {$n($r['refreshes']['discarded'])} رد/برگشت · {$n($r['refreshes']['failed'])} ناموفق"],
                  ['سئوی صفحه‌ی محصول', $r['products'], "{$n($r['products']['published'])} محصول منتشرشده روی {$n($r['products']['sites'])} سایت · {$n($r['products']['ready'])} آماده‌ی تأیید کاربر · خطا {$p($r['products']['failed_rate'])}"]] as [$title, $x, $subline])
            @php $e = $x['effect']; @endphp
            <div class="ch-card">
                <h3>{{ $title }}</h3>
                <p class="sub">{{ $subline }}<br>مقایسه‌ی ۲۸ روز اخیر با ۲۸ روز قبلش، برای {{ $n($e['measured']) }} صفحه که دست‌کم {{ $fa($e['min_days']) }} روز از تغییرشان گذشته.</p>
                <div class="ba">
                    @foreach([['نمایش در گوگل', $e['impressions'], $e['previous_impressions']], ['کلیک', $e['clicks'], $e['previous_clicks']]] as [$l, $now, $prev])
                        @php $d = $delta($now, $prev); @endphp
                        <div><small>{{ $l }}</small><div class="nums"><s>{{ $n($prev) }}</s><b>{{ $n($now) }}</b><em class="{{ ($d ?? 0) >= 0 ? 'up' : 'down' }}">{{ $sign($d) }}</em></div></div>
                    @endforeach
                </div>
                <div class="stat">
                    <div><small>صفحه با نمایش بیشتر</small><b class="up">{{ $n($e['improved']) }}</b></div>
                    <div><small>صفحه با نمایش کمتر</small><b class="down">{{ $n($e['declined']) }}</b></div>
                    <div><small>جایگاه بهتر / بدتر</small><b>{{ $n($e['position_better']) }} / {{ $n($e['position_worse']) }}</b></div>
                </div>
            </div>
        @endforeach

        <div class="ch-card">
            <h3>سئو دکتر</h3>
            <p class="sub">اسکن کامل سایت. امتیاز = آخرین اسکن هر سایت.</p>
            <div class="row">
                <div class="donut" style="background: conic-gradient(var(--moss) 0 {{ $r['audits']['avg_score'] ?? 0 }}%, var(--mint) 0)"><div><span><b>{{ $fa($r['audits']['avg_score'] ?? '—') }}</b><small>میانگین امتیاز</small></span></div></div>
                <div class="stat" style="flex:1; min-width:180px">
                    <div><small>اسکن موفق</small><b>{{ $n($r['audits']['done']) }}</b></div>
                    <div><small>سایت</small><b>{{ $n($r['audits']['sites']) }}</b></div>
                    <div><small>اسکن دوباره</small><b>{{ $n($r['audits']['repeat_sites']) }}</b></div>
                    <div><small>بهتر شدند</small><b class="up">{{ $n($r['audits']['improved_sites']) }}</b></div>
                </div>
            </div>
            <p class="note">سایت‌هایی که دوباره اسکن شده‌اند به‌طور میانگین {{ $fa($r['audits']['avg_gain'] ?? 0) }} امتیاز بالا رفته‌اند · {{ $n($r['audits']['with_autofix']) }} اسکن با رفع خودکار · خطای اسکن {{ $p($r['audits']['failed_rate']) }}.</p>
        </div>
    </div>

    {{-- ───── لیست اقدام ───── --}}
    <div class="ch-sec">همین هفته با این‌ها تماس بگیرید</div>
    <div class="ch-grid">
        @foreach([['در خطر: اشتراکشان تا ۱۴ روز دیگر تمام می‌شود', 'تمدید نخریده‌اند؛ کم‌مصرف‌ها اول. قبل از تمام شدن کمکشان کنید به نتیجه برسند.', $rn['at_risk']],
                  ['از دست رفته: ۴۵ روز اخیر تمام شده و برنگشته‌اند', 'بپرسید چرا نماندند؛ پرمصرف‌ها مشتری راضی‌ای بوده‌اند که فقط یادآوری یا پیشنهاد می‌خواهند.', $rn['lost']]] as [$title, $sub, $list])
            <div class="ch-card">
                <h3>{{ $title }} <span class="pill {{ $loop->first ? 'gold' : 'red' }}">{{ $n(count($list)) }} نفر</span></h3>
                <p class="sub">{{ $sub }}</p>
                <div class="scroll" style="max-height:420px; overflow-y:auto"><table class="ch-table">
                    <thead><tr><th>کاربر</th><th>تماس</th><th>مصرف</th><th>پایان</th><th>مقاله‌ی منتشرشده</th><th>سرچ کنسول</th></tr></thead>
                    <tbody>
                    @foreach($list as $u)
                        <tr>
                            <td><a href="{{ route('admin.users.show', $u['user_id']) }}">{{ $u['name'] ?: '—' }}</a></td>
                            <td dir="ltr" style="text-align:right">{{ $u['phone'] }}</td>
                            <td class="num"><span class="pill {{ $u['usage'] < 40 ? 'red' : '' }}">{{ $p($u['usage']) }}</span></td>
                            <td class="num">{{ $jd($u['ends_at']) }}</td>
                            <td class="num">{{ $n($u['articles']) }}</td>
                            <td>{!! $u['gsc'] ? '<span class="pill">وصل</span>' : '<span class="pill red">نه</span>' !!}</td>
                        </tr>
                    @endforeach
                    </tbody>
                </table></div>
            </div>
        @endforeach
    </div>

    <p class="note" style="margin-top:20px">منبع: پرداخت‌های موفق، اشتراک‌های پولی، بررسی روزانه‌ی ایندکس (URL Inspection) و آخرین بازه‌ی ۲۸ روزه‌ی سرچ کنسول هر سایت. حساب‌های ادمین حساب نشده‌اند. نتیجه ۳۰ دقیقه کش می‌شود.</p>
</div>
@endsection
