@php
    use App\Models\ApiKey;
    $field = 'h-9 rounded-md border bg-surface px-3 text-[13.5px] outline-none focus:border-accent';
    $btn = 'flex h-9 items-center gap-2 rounded-md border border-line bg-surface px-3.5 text-[13.5px] font-medium hover:bg-surface-2 disabled:opacity-40';
    $primary = 'flex h-9 items-center gap-2 rounded-md bg-accent px-3.5 text-[13.5px] font-medium text-accent-fg hover:brightness-110 disabled:opacity-40';
    $row = 'grid items-start gap-2 py-4 sm:grid-cols-[220px_1fr] sm:gap-6';
@endphp
<div class="space-y-6">
    <div>
        <h1 class="text-[22px] font-semibold tracking-tight">{{ __('Command line sign-in') }}</h1>
        <p class="mt-1 text-[13px] text-muted">{{ __('The cpx command line tool asks for your approval to work with this account.') }}</p>
    </div>

    <section class="max-w-3xl rounded-xl border border-line bg-surface">
        @if ($done === 'approved')
            <div class="flex items-start gap-3 px-5 py-6 text-[13.5px]" role="status">
                <x-icon name="circle-check" class="mt-0.5 shrink-0 text-ok" />
                <div>
                    <p class="font-medium">{{ __('Sign-in approved.') }}</p>
                    <p class="mt-1 text-muted">{{ __('You can go back to the command line; it signs in within a few seconds. You can sign this session out any time on the Account security page.') }}</p>
                </div>
            </div>
        @elseif ($done === 'denied')
            <div class="flex items-start gap-3 px-5 py-6 text-[13.5px]" role="status">
                <x-icon name="circle-x" class="mt-0.5 shrink-0 text-muted" />
                <p>{{ __('Sign-in refused; the command line cannot use this account.') }}</p>
            </div>
        @elseif ($login === null || ! $login->isPending())
            <form wire:submit="lookup" class="px-5 py-5 text-[13.5px]">
                @if ($code !== '')
                    <p class="mb-3 text-muted">{{ __('The sign-in in this link has expired or was used. Start again with cpx login.') }}</p>
                @endif
                <label for="cli-code" class="mb-1.5 block">{{ __('Type the code the command line shows') }}</label>
                <div class="flex flex-wrap items-center gap-2">
                    <input id="cli-code" wire:model="typed" autocomplete="off" maxlength="9" placeholder="ABCD-2345" class="{{ $field }} w-44 font-mono uppercase tracking-widest {{ $errors->has('typed') ? 'border-crit' : 'border-line' }}">
                    <button type="submit" class="{{ $btn }}">{{ __('Continue') }}</button>
                </div>
                @error('typed') <p class="mt-1.5 text-[13px] text-crit">{{ $message }}</p> @enderror
            </form>
        @else
            <form wire:submit="approve">
                <div class="divide-y divide-line px-5 text-[13.5px]">
                    <div class="{{ $row }}">
                        <span>{{ __('Code') }}</span>
                        <div>
                            <p class="font-mono text-[18px] tracking-widest">{{ $login->code }}</p>
                            <p class="mt-1 text-2xs text-muted">{{ __('Make sure the command line shows the same code. If it does not, refuse.') }}</p>
                        </div>
                    </div>
                    <div class="{{ $row }}">
                        <span>{{ __('Computer') }}</span>
                        <p><span class="font-mono">{{ $login->client }}</span>@if ($login->ip) <span class="text-muted">· <span class="font-mono">{{ $login->ip }}</span></span>@endif</p>
                    </div>
                    <div class="{{ $row }}">
                        <span>{{ __('Account') }}</span>
                        <p>{{ $user->name }} <span class="text-muted">· {{ $user->roleName() }}</span></p>
                    </div>
                    <div class="{{ $row }}">
                        <span class="sm:pt-1">{{ __('Privileges') }}</span>
                        <div class="space-y-2">
                            @foreach (ApiKey::SCOPES as $value => [$name, $text])
                                <label class="flex items-start gap-2 {{ $user->isReadOnly() && $value === 'write' ? 'opacity-40' : '' }}">
                                    <input type="radio" wire:model="scope" value="{{ $value }}" class="mt-1" @disabled($user->isReadOnly() && $value === 'write')>
                                    <span><span class="font-medium">{{ __($name) }}</span><br><span class="text-muted">{{ $value === 'write' ? __('Does everything you can do in the panel from the command line too.') : __('Only reads; cannot change anything.') }}</span></span>
                                </label>
                            @endforeach
                            @error('scope') <p class="text-[13px] text-crit">{{ $message }}</p> @enderror
                        </div>
                    </div>
                </div>
                <div class="flex justify-end gap-2 border-t border-line px-5 py-3">
                    <button type="button" wire:click="deny" class="{{ $btn }}">{{ __('Refuse') }}</button>
                    <button type="submit" class="{{ $primary }}"><x-icon name="terminal" />{{ __('Approve') }}</button>
                </div>
            </form>
        @endif
    </section>
</div>
