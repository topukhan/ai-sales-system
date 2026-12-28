<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>{{ config('app.name') }}</title>
@vite(['resources/css/app.css'])</head>
<body class="bg-slate-50 text-slate-900"><main class="mx-auto max-w-xl space-y-4 p-4">
<h1 class="text-lg font-semibold">{{ config('app.name') }}</h1>
<p>Signed in as {{ auth()->user()->email }}.</p>
<form method="post" action="/logout">@csrf<button type="submit" class="min-h-11 rounded border bg-white px-4 text-sm">Log out</button></form>
</main></body></html>
