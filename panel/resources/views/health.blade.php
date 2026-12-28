<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>{{ __('Cpx health check') }}</title>
    <style>
        * { box-sizing: border-box; }
        body { margin: 0; min-height: 100vh; display: grid; place-items: center; background: #f3f4f6; color: #111827; font-family: ui-sans-serif, system-ui, sans-serif; }
        main { width: min(90%, 640px); display: flex; align-items: center; gap: 24px; padding: 24px; border-radius: 12px; background: white; box-shadow: 0 12px 36px #00000012; }
        .dot { width: 12px; height: 12px; flex: none; border-radius: 50%; background: {{ $exception ? '#dc2626' : '#22c55e' }}; box-shadow: 0 0 0 6px {{ $exception ? '#dc262620' : '#22c55e20' }}; }
        h1 { margin: 0; font-size: 20px; }
        p { margin: 8px 0 0; color: #6b7280; font-size: 14px; line-height: 1.6; }
    </style>
</head>
<body>
    <main>
        <span class="dot" aria-hidden="true"></span>
        <div>
            <h1>{{ $exception ? __('Application experiencing problems') : __('Application up') }}</h1>
            <p>
                {{ __('HTTP request received.') }}
                @if (defined('LARAVEL_START'))
                    {{ __('Response rendered in :ms ms.', ['ms' => round((microtime(true) - LARAVEL_START) * 1000)]) }}
                @endif
            </p>
        </div>
    </main>
</body>
</html>
