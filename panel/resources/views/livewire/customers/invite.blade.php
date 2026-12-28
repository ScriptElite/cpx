{{-- 客户的登录链接，创建后仅显示一次。 --}}
<div class="fixed inset-0 z-50 grid place-items-center bg-black/40 p-4">
    <div class="w-full max-w-lg rounded-xl border border-line bg-surface shadow-xl" role="dialog" aria-modal="true" aria-label="{{ __('Sign-in link') }}" x-data="{ copied: false }">
        <h2 class="flex h-12 items-center border-b border-line px-5 text-[14.5px] font-semibold">{{ __('The customer\'s sign-in link') }}</h2>
        <div class="space-y-2 p-5 text-[13.5px]">
            <div class="flex gap-2">
                <input readonly value="{{ $link }}" aria-label="{{ __('Link') }}" class="h-9 min-w-0 flex-1 rounded-md border border-line bg-surface-2 px-3 font-mono text-[13px]">
                <button type="button" @click="navigator.clipboard.writeText(@js($link)); copied = true" class="h-9 rounded-md border border-line px-3 text-[13px] hover:bg-surface-2"><span x-show="! copied">{{ __('Copy') }}</span><span x-show="copied" x-cloak>{{ __('Copied') }}</span></button>
            </div>
            <p class="text-2xs text-muted">{{ __('Send the link to the customer; when they open it they set their password and enter their panel. It is valid for :days days. Cpx does not email this link.', ['days' => \App\Http\Controllers\Auth\InvitationController::DAYS]) }}</p>
        </div>
        <div class="flex justify-end gap-2 border-t border-line px-5 py-3">
            @if ($next ?? null)
                <a href="{{ $next }}" wire:navigate class="flex h-9 items-center rounded-md border border-line px-3.5 text-[13.5px] hover:bg-surface-2">{{ __('Go to the customer') }}</a>
            @endif
            <button type="button" wire:click="{!! $close !!}" class="h-9 rounded-md bg-accent px-3.5 text-[13.5px] font-medium text-accent-fg hover:brightness-110">{{ __('OK') }}</button>
        </div>
    </div>
</div>
