{{-- Shown when a merchant left "Embed app in Shopify admin" on for their own app: Sevof itself can't run inside that frame. --}}
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Sevof</title>
    <style>
        :root { color-scheme: light dark; --canvas: #f6f6f4; --surface: #fff; --line: #dbdbd6; --ink: #354649; --muted: #5c5c58; }
        @media (prefers-color-scheme: dark) { :root { --canvas: #1a1a1a; --surface: #232323; --line: #3a3a3a; --ink: #f2f2ef; --muted: #a8a8a2; } }
        body { margin: 0; min-height: 100vh; display: grid; place-items: center; background: var(--canvas); color: var(--ink); font-family: system-ui, -apple-system, "Segoe UI", Roboto, sans-serif; }
        main { max-width: 420px; margin: 24px; padding: 32px; text-align: center; background: var(--surface); border: 1px solid var(--line); border-radius: 16px; }
        h1 { margin: 0 0 8px; font-size: 20px; font-weight: 600; }
        p { margin: 0 0 20px; font-size: 14px; line-height: 1.6; color: var(--muted); }
        a { display: inline-block; padding: 12px 24px; border-radius: 8px; background: #ff531a; color: #1a1a1a; font-size: 14px; font-weight: 600; text-decoration: none; }
        a:hover { background: #f0440c; }
        a:focus-visible { outline: 2px solid var(--ink); outline-offset: 2px; }
    </style>
</head>
<body>
<main>
    <h1>Your store is connected to Sevof</h1>
    <p>Manage your articles and publishing settings in the Sevof dashboard.</p>
    <a href="{{ $url }}" target="_top">Open Sevof</a>
</main>
</body>
</html>
