{{-- Sevof page inside Shopify admin. Holds no store data: public/shopify/app.js loads everything from /api/v1/shopify/app/*. --}}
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
<script src="/shopify/app.js?v={{ filemtime(public_path('shopify/app.js')) }}"></script>
</body>
</html>
