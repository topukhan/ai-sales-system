<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Invitation — {{ config('app.name') }}</title>
@vite(['resources/css/app.css'])</head>
<body class="bg-slate-50 text-slate-900"><main class="mx-auto max-w-xl space-y-4 p-4">
<h1 class="text-lg font-semibold">Join a team</h1>
@isset($error)<p role="alert" class="text-sm text-red-700">{{ $error }}</p>@endisset

@if ($isOpened)
    @auth
        <p>You are signed in as <strong>{{ auth()->user()->email }}</strong>. The invitation only works for the email address it was sent to.</p>
        <form method="post" action="/invitation/accept">@csrf<button type="submit" class="min-h-11 rounded bg-slate-900 px-4 text-sm text-white">Accept invitation</button></form>
        <form method="post" action="/logout">@csrf<button type="submit" class="min-h-11 rounded border bg-white px-4 text-sm">Use another account</button></form>
        <p class="text-sm text-slate-600">After logging out, open the link again.</p>
    @else
        <p>Log in or create an account with the email address the invitation was sent to. You will come back here to accept it.</p>
        <p class="flex gap-3"><a class="inline-flex min-h-11 items-center rounded bg-slate-900 px-4 text-sm text-white" href="/login">Log in</a>
        <a class="inline-flex min-h-11 items-center rounded border bg-white px-4 text-sm" href="/register">Create an account</a></p>
    @endauth
    <form method="post" action="/invitation">@csrf<button type="submit" class="min-h-11 text-sm text-slate-600 underline">Not now</button></form>
@endif

<form id="open-invitation" method="post" action="/invitation" class="space-y-2" @if ($isOpened) hidden @endif>@csrf
    <label for="token" class="block text-sm font-medium">Invitation code: the part of the link after #</label>
    <input id="token" name="token" autocomplete="off" spellcheck="false" required class="min-h-11 w-full rounded border px-3 text-sm">
    <button type="submit" class="min-h-11 rounded border bg-white px-4 text-sm">Continue</button>
</form>
<script>
    // The code after # never leaves the browser by itself. Take it out of the address bar and history, then post it once.
    const code = location.hash.slice(1);
    if (code) {
        history.replaceState(null, '', location.pathname);
        const form = document.getElementById('open-invitation');
        form.elements.token.value = code;
        form.submit();
    }
</script>
</main></body></html>
