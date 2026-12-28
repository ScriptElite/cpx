<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="robots" content="noindex, nofollow">
        <meta name="referrer" content="no-referrer">
        <title>{{ __('Confirm e-mail address · Cpx') }}</title>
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

            @if ($user === null)
                <div class="rounded-xl border border-line bg-surface">
                    <h1 class="flex h-12 items-center border-b border-line px-5 text-[14.5px] font-semibold">{{ __('This link does not work') }}</h1>
                    <p class="p-5 text-[13.5px] text-muted" role="status">{{ $error ?? __('This confirmation link is invalid, used or expired. Ask for a new one on the Account details page of the panel.') }}</p>
                    <div class="border-t border-line px-5 py-3">
                        <a href="{{ route('account.profile') }}" class="flex h-9 w-full items-center justify-center rounded-md bg-accent px-3.5 text-[13.5px] font-medium text-accent-fg hover:brightness-110">{{ __('Go to account details') }}</a>
                    </div>
                </div>
            @else
                <form method="POST" action="{{ route('account.email.confirm', ['token' => $token]) }}" class="rounded-xl border border-line bg-surface">
                    @csrf
                    <h1 class="flex h-12 items-center border-b border-line px-5 text-[14.5px] font-semibold">{{ __('Confirm your e-mail address') }}</h1>
                    <div class="space-y-3 p-5 text-[13.5px]">
                        <p><x-t text="The e-mail address of :name's account will be :email."><x-slot:name><span class="font-medium">{{ $user->name }}</span></x-slot:name><x-slot:email><span class="font-mono">{{ $user->pending_email }}</span></x-slot:email></x-t></p>
                        <p class="text-muted"><x-t text="From then on you sign in with this address, and password reset links and the panel's notices go to it. The current address :old will no longer be used."><x-slot:old><span class="font-mono text-fg">{{ $user->email }}</span></x-slot:old></x-t></p>
                    </div>
                    <div class="border-t border-line px-5 py-3">
                        <button type="submit" class="h-9 w-full rounded-md bg-accent px-3.5 text-[13.5px] font-medium text-accent-fg hover:brightness-110">{{ __('Confirm address') }}</button>
                    </div>
                </form>
            @endif
            <x-locale-links />
        </main>
    </body>
</html>
