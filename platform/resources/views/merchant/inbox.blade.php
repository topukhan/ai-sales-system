<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="csrf-token" content="{{ csrf_token() }}"><title>Inbox — {{ $shopName }}</title>
@vite(['resources/css/app.css','resources/js/app.js'])</head>
<body class="bg-slate-50 text-slate-900"><div id="app" data-page="merchant-inbox" data-props='@json(['shopId' => $shopId, 'shopName' => $shopName])'></div></body></html>
