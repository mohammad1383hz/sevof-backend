{{-- Sevof page inside Shopify admin. Holds no store data: the script lives in the front repo
    (public/shopify-app/app.js) and loads everything from /api/v1/shopify/app/* on this origin. --}}
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="shopify-api-key" content="{{ $clientId }}">
    <title>Sevof</title>
    {{-- App Bridge must be the first script. It adds the session token to our same-origin fetch calls. --}}
    <script src="https://cdn.shopify.com/shopifycloud/app-bridge.js"></script>
    <script src="https://cdn.shopify.com/shopifycloud/polaris-2.js"></script>
</head>
<body>
<s-page heading="Sevof">
    <div id="app">
        <s-section><s-spinner accessibilityLabel="Loading" size="large"></s-spinner></s-section>
    </div>
</s-page>
<script src="{{ rtrim((string) config('app.front_url'), '/') }}/shopify-app/app.js"></script>
</body>
</html>
