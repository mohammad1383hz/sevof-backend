<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="color-scheme" content="light dark">
    <meta name="supported-color-schemes" content="light dark">
    {{-- Inline styles are the light version; mail apps that support it switch to these. --}}
    <style>
        @media (prefers-color-scheme: dark) {
            .page { background: #1a1a1a !important; }
            .card { background: #232323 !important; border-color: #3a3a3a !important; }
            .ink { color: #f2f2ef !important; }
            .quiet { color: #a8a8a2 !important; }
            .code { background: #2b2b2b !important; color: #f2f2ef !important; }
        }
    </style>
</head>
<body class="page" style="margin:0;font-family:-apple-system,Segoe UI,Roboto,Arial,sans-serif;background:#f6f6f4;padding:24px;">
    <div class="card" style="max-width:480px;margin:0 auto;background:#ffffff;border:1px solid #dbdbd6;border-radius:16px;padding:32px;">
        <p class="ink" style="margin:0 0 24px;font-size:16px;font-weight:600;color:#354649;">
            <span style="display:inline-block;width:10px;height:10px;margin-right:6px;border-radius:3px;background:#ff531a;"></span>{{ config('app.name', 'Sevof') }}
        </p>
        <h2 class="ink" style="margin:0 0 8px;font-size:22px;font-weight:600;color:#354649;">Your verification code</h2>
        <p class="quiet" style="margin:0;font-size:15px;line-height:1.6;color:#5c5c58;">Enter this code to finish signing up for {{ config('app.name', 'Sevof') }}:</p>
        <div class="code" style="margin:24px 0;padding:16px;border-radius:10px;background:#ededea;color:#354649;font-size:32px;font-weight:600;letter-spacing:8px;text-align:center;">
            {{ $code }}
        </div>
        <p class="quiet" style="margin:0;font-size:13px;line-height:1.6;color:#5c5c58;">This code expires in 10 minutes. If you didn't request it, you can ignore this email.</p>
    </div>
</body>
</html>
