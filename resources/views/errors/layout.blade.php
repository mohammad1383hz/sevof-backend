<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>@yield('code') · @yield('title') · Sevof</title>
    <style>
        *{box-sizing:border-box}
        :root{color-scheme:light dark;--canvas:#f6f6f4;--surface:#fff;--line:#dbdbd6;--ink:#354649;--muted:#5c5c58;--soft:#ffe9e1;--signal-text:#b5330b}
        @media (prefers-color-scheme:dark){:root{--canvas:#1a1a1a;--surface:#232323;--line:#3a3a3a;--ink:#f2f2ef;--muted:#a8a8a2;--soft:#432418;--signal-text:#ff8a61}}
        body{margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;padding:16px;background:var(--canvas);color:var(--ink);font:16px/1.6 system-ui,-apple-system,"Segoe UI",Roboto,sans-serif}
        .card{width:100%;max-width:440px;padding:32px;text-align:center;background:var(--surface);border:1px solid var(--line);border-radius:16px}
        .icon{display:inline-flex;align-items:center;justify-content:center;width:64px;height:64px;margin-bottom:12px;border-radius:16px;background:var(--soft);color:var(--signal-text)}
        .icon svg{width:32px;height:32px}
        .code{font-size:40px;font-weight:600;line-height:1.2}
        h1{margin:4px 0 8px;font-size:20px;font-weight:600}
        p{margin:0;color:var(--muted);font-size:15px}
        .foot{margin-top:12px;font-size:13px}
        .actions{display:flex;gap:8px;justify-content:center;flex-wrap:wrap;margin-top:24px}
        .btn{display:inline-block;padding:9px 18px;border-radius:8px;font:600 14px/1.4 system-ui,-apple-system,"Segoe UI",Roboto,sans-serif;text-decoration:none;cursor:pointer;border:1px solid transparent}
        .btn:focus-visible{outline:2px solid var(--ink);outline-offset:2px}
        .btn-primary{background:#ff531a;color:#1a1a1a}
        .btn-secondary{background:transparent;border-color:var(--line);color:var(--ink)}
    </style>
</head>
<body>
    @php($sevofFront = rtrim((string) config('app.front_url'), '/') ?: url('/'))
    <main class="card">
        <div class="icon" aria-hidden="true">@yield('icon')</div>
        <div class="code">@yield('code')</div>
        <h1>@yield('title', 'Something went wrong')</h1>
        <p>@yield('description')</p>
        @hasSection('footnote')
            <p class="foot">@yield('footnote')</p>
        @endif
        <div class="actions">
            <a class="btn btn-primary" href="{{ $sevofFront }}">Go to Sevof</a>
            @hasSection('secondaryLabel')
                <button type="button" class="btn btn-secondary" onclick="@yield('secondaryAction', 'history.back()')">@yield('secondaryLabel')</button>
            @endif
        </div>
    </main>
</body>
</html>
