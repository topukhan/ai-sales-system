<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="description" content="@yield('description')">
<title>@yield('title') — AI Sales System</title>
<style>
:root{color-scheme:light dark;--bg:#fff;--text:#17202a;--muted:#5b6770;--line:#d9dee3;--link:#075ea8}
@media(prefers-color-scheme:dark){:root{--bg:#11161c;--text:#edf2f7;--muted:#a7b3bf;--line:#2b3540;--link:#7cc4ff}}
*{box-sizing:border-box}body{margin:0;background:var(--bg);color:var(--text);font:16px/1.65 system-ui,-apple-system,"Segoe UI",sans-serif}
main{width:min(760px,100% - 32px);margin:0 auto;padding:40px 0 64px}
nav{display:flex;flex-wrap:wrap;gap:8px 18px;padding-bottom:20px;border-bottom:1px solid var(--line)}
a{color:var(--link)}a:focus-visible{outline:3px solid var(--link);outline-offset:3px}
h1{font-size:clamp(1.8rem,6vw,2.5rem);line-height:1.15;margin:32px 0 8px}
h2{font-size:1.2rem;margin:30px 0 6px}p,li{overflow-wrap:anywhere}.updated{color:var(--muted);margin-top:0}
footer{margin-top:48px;padding-top:20px;border-top:1px solid var(--line);color:var(--muted)}
</style>
</head>
<body>
<main>
<nav aria-label="Legal pages">
<a href="{{ route('legal.privacy') }}">Privacy Policy</a>
<a href="{{ route('legal.terms') }}">Terms of Service</a>
<a href="{{ route('legal.data-deletion') }}">Data Deletion</a>
<a href="{{ route('login') }}">Merchant login</a>
</nav>
@yield('content')
<footer>AI Sales System is an open-source project by Tofayel Ahmed Topu. Contact: <a href="https://topukhan.pro.bd">topukhan.pro.bd</a>.</footer>
</main>
</body>
</html>
