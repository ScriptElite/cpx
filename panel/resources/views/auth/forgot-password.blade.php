<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="robots" content="noindex, nofollow">
        <title>{{ __('Forgot password · Cpx') }}</title>
        <x-favicon />
        <script>
            try { const t = localStorage.getItem('cpx-theme'); if (t) document.documentElement.dataset.theme = t; } catch {}
        </script>
        @vite(['resources/css/app.css', 'resources/js/app.js'])
    </head>
    <body class="grid min-h-screen place-items-center px-4 py-10">
        <main class="w-full max-w-sm">
            <div class="mb-6 flex items-center justify-center gap-2.5">
                <x-logo class="size-8" />
                <span class="text-[20px] font-semibold tracking-[-0.015em]">cpx</span>
            </div>

            @if ($mailProblem)
                <div class="rounded-xl border border-line bg-surface">
                    <h1 class="flex h-12 items-center border-b border-line px-5 text-[14.5px] font-semibold">{{ __('Reset your password') }}</h1>
                    <div class="space-y-3 p-5 text-[13.5px]" role="status">
                        <p>{{ __('This server cannot send email right now, so a reset link cannot reach you by email.') }}</p>
                        <p class="text-muted"><x-t text="If you run the server, connect over SSH and get a reset link with :code."><x-slot:code><code class="font-mono text-fg">sudo cpx reset-password {{ old('email') ?: '<'.__('email').'>' }}</code></x-slot:code></x-t></p>
                        <p class="text-muted">{{ __('If you are a customer or cannot reach the server, ask your server administrator for the link.') }}</p>
                    </div>
                    <div class="border-t border-line px-5 py-3">
                        <a href="{{ route('login') }}" class="flex h-9 w-full items-center justify-center rounded-md border border-line px-3.5 text-[13.5px] font-medium hover:bg-surface-2">{{ __('Back to sign in') }}</a>
                    </div>
                </div>
            @else
                <form method="POST" action="{{ route('password.email') }}" class="rounded-xl border border-line bg-surface">
                    @csrf
                    <h1 class="flex h-12 items-center border-b border-line px-5 text-[14.5px] font-semibold">{{ __('Reset your password') }}</h1>
                    <div class="space-y-4 p-5 text-[13.5px]">
                        @if (session('status'))
                            <p class="rounded-md bg-ok-soft px-3 py-2 text-[13px]" role="status">{{ session('status') }}</p>
                        @else
                            <p class="text-muted">{{ __('Type the email address you sign in with and we will send you a link to set a new password. The link works for :minutes minutes.', ['minutes' => $minutes]) }}</p>
                        @endif
                        <div>
                            <label for="email" class="mb-1.5 block">{{ __('Email') }}</label>
                            <input id="email" name="email" type="email" value="{{ old('email') }}" required autofocus autocomplete="username"
                                   class="h-9 w-full rounded-md border bg-surface px-3 outline-none focus:border-accent {{ $errors->has('email') ? 'border-crit' : 'border-line' }}">
                            @error('email')
                                <p class="mt-1.5 text-[13px] text-crit">{{ $message }}</p>
                            @enderror
                        </div>
                    </div>
                    <div class="border-t border-line px-5 py-3">
                        <button type="submit" class="h-9 w-full rounded-md bg-accent px-3.5 text-[13.5px] font-medium text-accent-fg hover:brightness-110">{{ __('Send reset link') }}</button>
                    </div>
                </form>
                <p class="mt-4 text-center text-[13px]"><a href="{{ route('login') }}" class="text-accent hover:underline">{{ __('Back to sign in') }}</a></p>
            @endif
            <x-locale-links />
        </main>
    </body>
</html>
