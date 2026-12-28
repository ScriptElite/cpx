<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="robots" content="noindex, nofollow">
        <meta name="referrer" content="no-referrer">
        <title>{{ __('Setup link · Cpx') }}</title>
        <x-favicon />
        <script>
            try { const t = localStorage.getItem('cpx-theme'); if (t) document.documentElement.dataset.theme = t; } catch {}
        </script>
        @vite(['resources/css/app.css', 'resources/js/app.js'])
    </head>
    <body class="grid min-h-screen place-items-center px-4 py-10">
        <main class="w-full max-w-md">
            <div class="mb-6 flex items-center justify-center gap-2.5">
                <x-logo class="size-8" />
                <span class="text-[20px] font-semibold tracking-[-0.015em]">cpx</span>
            </div>
            <div class="rounded-xl border border-line bg-surface">
                <h1 class="flex h-12 items-center border-b border-line px-5 text-[14.5px] font-semibold">
                    {{ $used ? __('This panel is already set up') : __('The setup link does not work') }}
                </h1>
                <div class="space-y-3 p-5 text-[13.5px]">
                    @if ($used)
                        <p class="text-muted">{{ __('The administrator account has been created, so the setup link no longer works. Sign in with your email and password.') }}</p>
                    @else
                        <p class="text-muted">{{ __('The link has expired or a newer one was made. Connect to the server over SSH and get a new link:') }}</p>
                        <pre class="rounded-md bg-surface-2 px-3 py-2 font-mono text-[13px]">sudo cpx setup-url</pre>
                    @endif
                </div>
                <div class="border-t border-line px-5 py-3">
                    <a href="{{ route('login') }}" class="flex h-9 w-full items-center justify-center rounded-md border border-line px-3.5 text-[13.5px] hover:bg-surface-2">{{ __('Go to the sign-in page') }}</a>
                </div>
            </div>
            <x-locale-links />
        </main>
    </body>
</html>
