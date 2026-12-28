{{-- 在 AI 拥有密钥并启用之前，代替聊天显示。 --}}
<div class="grid flex-1 place-items-center px-6 py-12 text-center text-[13.5px]">
    <div class="max-w-sm">
        <span class="mx-auto grid size-10 place-items-center rounded-full bg-accent-soft text-accent"><x-icon name="sparkles" class="size-5" /></span>
        <p class="mt-3 font-medium">{{ $hasKey ? __('AI is off') : __('AI needs a Claude API key') }}</p>
        <p class="mt-1 text-muted">{{ $hasKey
            ? __('Once you turn it on in the settings, you can ask about your server.')
            : __('Get an API key from your Anthropic account and enter it in the settings. The key is stored encrypted.') }}</p>
        <a href="{{ route('ai.settings') }}" wire:navigate class="mt-4 inline-flex h-9 items-center rounded-md bg-accent px-3.5 font-medium text-accent-fg hover:brightness-110">{{ __('AI settings') }}</a>
    </div>
</div>
