<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="csrf-token" content="{{ csrf_token() }}"><title>{{ config('app.name') }}</title>
@vite(['resources/css/app.css','resources/js/app.js'])</head>
<body class="bg-slate-50 text-slate-900">
<header class="mx-auto flex max-w-3xl flex-wrap items-center justify-between gap-2 p-4">
<div class="min-w-0"><p class="font-semibold">{{ config('app.name') }}</p><p class="truncate text-sm text-slate-600">{{ auth()->user()->email }}</p></div>
<form method="post" action="/logout">@csrf<button type="submit" class="btn-ghost min-h-11">Log out</button></form>
</header>
<div id="app" data-page="merchant-home" data-props='@json($props)'></div></body></html>
