<!doctype html>
<html lang="{{ app()->getLocale() }}">
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title>{{ $title }} · {{ $domain }}</title>
<style>
body{margin:0;min-height:100vh;display:grid;place-items:center;font-family:system-ui,-apple-system,"Segoe UI",sans-serif;background:#f6f8f8;color:#11191c}
main{max-width:30rem;padding:2rem 1.5rem;text-align:center}
.code{font-size:3rem;font-weight:700;color:#0d7479;margin:0}
h1{font-size:1.4rem;margin:.25rem 0 .75rem}
p{margin:.25rem 0;line-height:1.55;color:#4b5b60}
a{color:#0d7479}
.en{margin-top:1.25rem;font-size:.9rem}
.logo{display:block;margin:0 auto .9rem}
@media (prefers-color-scheme:dark){body{background:#0f1719;color:#e3ecec}p{color:#9fb1b4}.code,a{color:#34b8bc}}
</style>
<main>
<svg class="logo" width="40" height="40" viewBox="0 0 32 32" aria-hidden="true"><rect width="32" height="32" rx="9" fill="#0d7479"/><path d="M21.5 12.2a6.4 6.4 0 1 0 0 7.6" fill="none" stroke="#fff" stroke-width="2.6" stroke-linecap="round"/><circle cx="23" cy="16" r="1.7" fill="#fff"/></svg>
<p class="code">{{ $code }}</p>
<h1>{{ $title }}</h1>
<p>{{ $text }}</p>
<p><a href="/">{{ __('Return to the :domain home page', ['domain' => $domain]) }}</a></p>
@if ($english)
<p class="en" lang="en">{{ $english }}</p>
@endif
</main>
</html>
