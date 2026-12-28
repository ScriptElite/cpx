@php
    use App\Models\IpAllow;
    use App\Services\Monitor\IpBlocks;
    use App\Services\Security\IpAllows;
    // 仅当该地址可以被添加时提供。
    $offer = $allowing && $mine !== '' && IpBlocks::flaw($mine) === null && IpAllows::match($mine, IpAllow::all()) === null && ! in_array($mine, $server, true) ? $mine : null;
@endphp
{{-- 添加允许的地址 --}}
<x-modal :title="__('Add allowed address')" show="allowing" size="max-w-xl">
    <form wire:submit="saveAllow">
        <h2 class="flex h-12 items-center border-b border-line px-5 text-[14.5px] font-semibold">{{ __('Add allowed address') }}</h2>
        <div class="grid gap-x-4 gap-y-3 p-5 text-[13.5px] sm:grid-cols-[110px_1fr]">
            <label for="allow-address" class="sm:pt-2">{{ __('Address') }}</label>
            <div>
                <input id="allow-address" wire:model="allowAddress" spellcheck="false" autocomplete="off" placeholder="203.0.113.7"
                       class="{{ $field }} font-mono text-[13px] {{ $errors->has('allowAddress') ? 'border-crit' : 'border-line' }}">
                @error('allowAddress') <p class="mt-1.5 text-[13px] text-crit" role="alert">{{ $message }}</p> @enderror
                <p class="mt-1.5 text-2xs text-muted">{{ __('One address or a range (CIDR); at most /16, /48 for IPv6.') }}
                    @if ($offer)
                        <button type="button" x-on:click="$wire.allowAddress = @js($offer)" class="text-accent hover:underline"><x-t text="Use your current address (:address)"><x-slot:address><span class="font-mono">{{ $offer }}</span></x-slot:address></x-t></button>
                    @endif
                </p>
            </div>
            <label for="allow-note" class="sm:pt-2">{{ __('Notice') }}</label>
            <div>
                <input id="allow-note" wire:model="allowNote" maxlength="200" class="{{ $field }} {{ $errors->has('allowNote') ? 'border-crit' : 'border-line' }}">
                @error('allowNote') <p class="mt-1.5 text-[13px] text-crit">{{ $message }}</p> @enderror
                <p class="mt-1.5 text-2xs text-muted">{{ __('Say whose address this is; for example "Office (static IP)".') }}</p>
            </div>
        </div>
        <p class="border-t border-line px-5 py-3 text-[13px] text-muted">{{ __('If the address is blocked, the block is removed. An allowed address cannot be blocked by hand, by Fail2ban or by Cpx AI, and a country block does not stop it, even when an attack comes from it.') }}</p>
        <div class="flex justify-end gap-2 border-t border-line px-5 py-3">
            <button type="button" wire:click="$set('allowing', false)" class="{{ $btn }}">{{ __('Cancel') }}</button>
            <button type="submit" wire:loading.attr="disabled" wire:target="saveAllow" class="{{ $primary }}">{{ __('Add to allowed') }}</button>
        </div>
    </form>
</x-modal>
