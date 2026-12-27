{{-- Shown when a merchant left "Embed app in Shopify admin" on for their own app: Sevof itself can't run inside that frame. --}}
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Sevof</title>
    <style>
        body { margin: 0; min-height: 100vh; display: grid; place-items: center; background: #F6F6FB; color: #0D0F23; font-family: ui-sans-serif, system-ui, -apple-system, "Segoe UI", Roboto, sans-serif; }
        main { max-width: 420px; margin: 24px; padding: 32px; text-align: center; background: #fff; border: 1px solid #E4E5F0; border-radius: 20px; box-shadow: 0 1px 2px rgba(13,15,35,.06), 0 2px 8px rgba(13,15,35,.04); }
        h1 { margin: 0 0 8px; font-size: 20px; font-weight: 800; }
        p { margin: 0 0 20px; font-size: 14px; line-height: 1.6; color: #3B3F5C; }
        a { display: inline-block; padding: 12px 24px; border-radius: 14px; background: #5B47FB; color: #fff; font-size: 14px; font-weight: 700; text-decoration: none; box-shadow: 0 8px 22px -8px rgba(91,71,251,.7); }
        a:hover, a:focus-visible { background: #4733E6; }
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
