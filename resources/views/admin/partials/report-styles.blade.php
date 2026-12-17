{{-- استایل مشترک گزارش‌های ادمین (سلامت مشتری، رشد سایت‌ها) --}}
<style>
    .ch { --moss:#1B6F63; --deep:#14564C; --mint:#DCEFEA; --gold:#B08D57; --gold-l:#EDE3CF; --clay:#B3453A; --clay-l:#F7EEEA; --ink:#1E2A28; --ink2:#4b5d56; --sand:#E4E0D5; --cream:#FBFAF6; color:var(--ink); }
    .ch * { box-sizing:border-box; }
    .ch-hero { position:relative; overflow:hidden; border-radius:28px; padding:28px 30px; color:#fff; margin-bottom:18px;
        background:radial-gradient(60% 90% at 100% 0%, #2a8a7b 0%, transparent 60%), linear-gradient(135deg, var(--moss), var(--deep)); }
    .ch-hero::after { content:''; position:absolute; width:380px; height:380px; left:-120px; bottom:-220px; border-radius:50%; border:2px solid rgba(220,239,234,.15); }
    .ch-hero h1 { font-size:26px; font-weight:900; margin:0; }
    .ch-hero p { color:var(--mint); margin:6px 0 0; font-size:13px; }
    .ch-hero .act { position:absolute; left:24px; top:24px; display:flex; gap:8px; z-index:1; }
    .ch-hero .act a { background:rgba(255,255,255,.12); border:1px solid rgba(255,255,255,.25); color:#fff; padding:7px 14px; border-radius:999px; font-size:12px; }
    .ch-hero .act a:hover { background:rgba(255,255,255,.22); }
    .ch-kpis { display:grid; grid-template-columns:repeat(auto-fit, minmax(160px, 1fr)); gap:12px; margin-top:22px; position:relative; z-index:1; }
    .ch-kpi { background:rgba(255,255,255,.1); border:1px solid rgba(255,255,255,.16); border-radius:18px; padding:14px 16px; }
    .ch-kpi small { display:block; color:var(--mint); font-size:12px; }
    .ch-kpi b { display:block; font-size:28px; font-weight:900; line-height:1.3; margin-top:2px; }
    .ch-kpi span { font-size:11.5px; color:rgba(255,255,255,.75); }

    .ch-insights { background:linear-gradient(135deg, #fff, #F4F8F6); border:1.5px solid var(--gold-l); border-radius:22px; padding:18px 22px; margin-bottom:18px; }
    .ch-insights h2 { font-size:15px; font-weight:900; margin:0 0 10px; color:var(--deep); }
    .ch-insights li { position:relative; padding-right:22px; margin:8px 0; line-height:1.9; font-size:13.5px; }
    .ch-insights li::before { content:''; position:absolute; right:4px; top:10px; width:9px; height:9px; border-radius:50%; background:var(--gold); }

    .ch-sec { font-size:18px; font-weight:900; margin:26px 4px 12px; color:var(--deep); display:flex; align-items:center; gap:10px; }
    .ch-sec::before { content:''; width:6px; height:22px; border-radius:6px; background:var(--moss); }
    .ch-grid { display:grid; grid-template-columns:repeat(auto-fit, minmax(330px, 1fr)); gap:14px; }
    .ch-card { background:#fff; border:1px solid #E8ECE9; border-radius:22px; padding:20px 22px; box-shadow:0 10px 30px -22px rgba(20,86,76,.45); }
    .ch-card h3 { font-size:15px; font-weight:900; margin:0; }
    .ch-card .sub { color:#6b7a74; font-size:12px; margin:4px 0 14px; line-height:1.8; }
    .ch-card.wide { grid-column:1 / -1; }

    .vb { display:flex; align-items:flex-end; gap:12px; height:190px; padding-top:22px; }
    .vb .col { flex:1; display:flex; flex-direction:column; align-items:center; justify-content:flex-end; height:100%; min-width:0; }
    .vb .stack { width:100%; max-width:62px; display:flex; flex-direction:column-reverse; border-radius:12px 12px 6px 6px; overflow:hidden; }
    .vb .v { font-size:12px; font-weight:800; margin-bottom:6px; white-space:nowrap; }
    .vb .l { font-size:12px; color:#6b7a74; margin-top:8px; white-space:nowrap; }
    .vb .l small { display:block; text-align:center; font-size:10.5px; }
    .legend { display:flex; gap:14px; font-size:12px; color:#6b7a74; margin-top:12px; flex-wrap:wrap; }
    .legend i { display:inline-block; width:10px; height:10px; border-radius:3px; margin-left:5px; vertical-align:middle; }

    .hb { display:grid; grid-template-columns:minmax(90px, 30%) 1fr auto; align-items:center; gap:10px; margin:9px 0; font-size:13px; }
    .hb .t { height:12px; border-radius:99px; background:#EEF2EF; overflow:hidden; }
    .hb .t i { display:block; height:100%; border-radius:99px; background:var(--moss); }
    .hb b { font-weight:900; min-width:46px; text-align:left; }

    .cmp { padding:10px 0; border-bottom:1px dashed #E8ECE9; }
    .cmp:last-child { border-bottom:0; }
    .cmp .h { display:flex; justify-content:space-between; font-size:13px; font-weight:800; }
    .cmp .h span { font-weight:500; color:#6b7a74; font-size:11.5px; }
    .cmp .r { display:grid; grid-template-columns:62px 1fr 48px; align-items:center; gap:8px; font-size:11.5px; margin-top:5px; color:#6b7a74; }
    .cmp .r .t { height:9px; border-radius:99px; background:#F1F3F1; overflow:hidden; }
    .cmp .r .t i { display:block; height:100%; border-radius:99px; }
    .cmp .r b { color:var(--ink); text-align:left; }
    .lift { display:inline-block; font-size:11px; font-weight:900; padding:1px 8px; border-radius:99px; background:var(--mint); color:var(--deep); margin-right:6px; }

    .donut { width:150px; height:150px; border-radius:50%; display:grid; place-items:center; flex:none; }
    .donut div { width:106px; height:106px; border-radius:50%; background:#fff; display:grid; place-items:center; text-align:center; }
    .donut b { font-size:26px; font-weight:900; display:block; line-height:1.1; }
    .donut small { font-size:11px; color:#6b7a74; }
    .row { display:flex; align-items:center; gap:22px; flex-wrap:wrap; }
    .row .stat { grid-template-columns:1fr 1fr; }

    .stat { display:grid; grid-template-columns:repeat(auto-fit, minmax(110px, 1fr)); gap:10px; }
    .stat div { background:#F6F8F7; border-radius:14px; padding:10px 12px; }
    .stat small { display:block; font-size:11.5px; color:#6b7a74; }
    .stat b { font-size:20px; font-weight:900; }
    .up { color:#178a55 !important; } .down { color:var(--clay) !important; }

    .ba { display:grid; grid-template-columns:1fr 1fr; gap:10px; margin-bottom:12px; }
    .ba > div { border-radius:16px; padding:12px 14px; background:#F6F8F7; }
    .ba small { font-size:11.5px; color:#6b7a74; display:block; }
    .ba .nums { display:flex; align-items:baseline; gap:6px; margin-top:4px; flex-wrap:wrap; }
    .ba .nums s { color:#8b968f; font-size:13px; }
    .ba .nums b { font-size:22px; font-weight:900; }
    .ba .nums em { font-style:normal; font-size:12px; font-weight:900; }

    .ch-table { width:100%; border-collapse:collapse; font-size:12.5px; }
    .ch-table th { text-align:right; font-weight:800; color:#6b7a74; font-size:11.5px; padding:8px 6px; border-bottom:1.5px solid #E8ECE9; white-space:nowrap; }
    .ch-table td { padding:9px 6px; border-bottom:1px solid #F1F3F1; vertical-align:middle; }
    .ch-table tr:last-child td { border-bottom:0; }
    .ch-table .num { font-weight:800; white-space:nowrap; }
    .ch-table a { color:var(--moss); font-weight:700; }
    .pill { display:inline-block; font-size:11px; font-weight:800; padding:2px 9px; border-radius:99px; background:var(--mint); color:var(--deep); white-space:nowrap; }
    .pill.red { background:var(--clay-l); color:var(--clay); } .pill.gold { background:var(--gold-l); color:#6b4f22; }
    .scroll { overflow-x:auto; }
    .note { font-size:11.5px; color:#8b968f; margin-top:10px; line-height:1.8; }
</style>
