@php
    $field = 'rounded-md border bg-surface px-3 py-2 text-[13.5px] outline-none focus:border-accent';
    $primary = 'flex h-9 items-center gap-2 rounded-md bg-accent px-3.5 text-[13.5px] font-medium text-accent-fg hover:brightness-110 disabled:opacity-40';
@endphp
<div class="space-y-6">
    <div>
        <x-site-header :site="$site" active="settings" :tool="__('Settings')" />
        <h1 class="mt-6 text-[18px] font-semibold tracking-tight">{{ __('Site settings') }}</h1>
        <p class="mt-1 max-w-3xl text-[13px] text-muted">{{ __('Options that apply to this domain only; other sites on the server are not affected.') }}</p>
    </div>

    <section class="min-w-0 rounded-xl border border-line bg-surface">
        <form wire:submit="save">
            <div class="border-b border-line px-5 py-4">
                <h2 class="font-medium">{{ __('Security scan whitelist') }}</h2>
                <p class="mt-1 max-w-3xl text-[13px] text-muted">{{ __('Files that match these patterns are left out of the scan, so archives and database dumps can be offered for download. One pattern per line; * stands for any text.') }}</p>
            </div>
            <div class="px-5 py-4">
                <label for="scan-whitelist" class="mb-1.5 block text-[13px]">{{ __('Patterns') }}</label>
                <textarea id="scan-whitelist" wire:model="whitelist" rows="6" spellcheck="false"
                    placeholder="public_html/download/*.zip&#10;public_html/download/*.sql"
                    class="{{ $field }} w-full font-mono text-[13px] {{ $errors->has('whitelist') ? 'border-crit' : 'border-line' }}"></textarea>
                @error('whitelist')
                    <p class="mt-1.5 text-[13px] text-crit">{{ $message }}</p>
                @else
                    <p class="mt-1.5 text-2xs text-muted">{{ __('A path may be written with or without the web root, so download/*.zip and public_html/download/*.zip both work. Uploaded files are checked with the same list.') }}</p>
                @enderror
            </div>
            <div class="flex justify-end gap-2 border-t border-line px-5 py-3">
                <button type="submit" class="{{ $primary }}">{{ __('Save') }}</button>
            </div>
        </form>
    </section>
</div>
