@php
    $field = 'h-9 w-full rounded-md border bg-surface px-3 text-[13px] outline-none focus:border-accent';
    $money = fn ($v) => '$'.\App\Support\Num::format((float) $v, 2);
    $tokens = fn ($v) => \App\Support\Num::format((int) $v, 0);
@endphp
<div class="space-y-6">
    <div>
        <nav class="flex items-center gap-1.5 text-[13px] text-muted" aria-label="{{ __('Location') }}">
            <a href="{{ route('ai.index') }}" wire:navigate class="flex items-center gap-1 hover:text-accent"><x-icon name="arrow-left" class="size-3.5" />AI</a>
            <x-icon name="chevron-right" class="size-3.5" />
            <span class="text-fg">{{ __('Settings') }}</span>
        </nav>
        <h1 class="mt-2 text-[22px] font-semibold tracking-tight">{{ __('AI settings') }}</h1>
        <p class="mt-1 text-[13px] text-muted">{{ __('The API provider, model, what AI may do by itself and spending.') }}</p>
    </div>

    <section class="rounded-xl border border-line bg-surface">
        <form wire:submit="save" class="max-w-3xl px-5 py-5 text-[13.5px]">
            <div class="divide-y divide-line">
                <div class="grid items-start gap-2 py-3.5 sm:grid-cols-[220px_1fr] sm:gap-6">
                    <span>AI</span>
                    <label class="flex items-center gap-2.5">
                        <input type="checkbox" wire:model="enabled" class="size-4 accent-accent">
                        {{ __('Use the assistant') }}
                    </label>
                </div>
                <div class="grid items-start gap-2 py-3.5 sm:grid-cols-[220px_1fr] sm:gap-6">
                    <label for="key" class="sm:pt-2">{{ __('API key') }}</label>
                    <div>
                        <div class="flex flex-wrap items-center gap-2">
                            <input id="key" type="password" wire:model="key" placeholder="{{ $masked ?? 'API key' }}" spellcheck="false" autocomplete="off"
                                   class="{{ $field }} font-mono sm:w-80 {{ $errors->has('key') ? 'border-crit' : 'border-line' }}">
                            <button type="button" wire:click="test" wire:loading.attr="disabled" wire:target="test"
                                    class="flex h-9 items-center gap-2 rounded-md border border-line bg-surface px-3 hover:bg-surface-2">
                                <x-icon name="loader-circle" class="animate-spin" wire:loading wire:target="test" />{{ __('Test the connection') }}
                            </button>
                            @if ($masked)
                                <button type="button" wire:click="removeKey" class="h-9 px-2 text-muted hover:text-crit">{{ __('Delete the key') }}</button>
                            @endif
                        </div>
                        @error('key')
                            <p class="mt-1.5 text-[13px] text-crit">{{ $message }}</p>
                        @else
                            @if ($check)
                                <p @class(['mt-1.5 text-[13px]', 'text-ok' => $check[0], 'text-crit' => ! $check[0]])>{{ $check[1] }}</p>
                            @else
                                <p class="mt-1.5 text-2xs text-muted">{{ __(':masked The key is stored encrypted with the panel\'s application key and is never shown again.', ['masked' => $masked ? __('Saved: :masked. Write a new one to change it.', ['masked' => $masked]) : ($provider === 'anthropic' ? __('Create a key in the Anthropic Console (console.anthropic.com).') : __('Create an API key in your provider\'s dashboard.'))]) }}</p>
                            @endif
                        @enderror
                    </div>
                </div>
                <div class="grid items-start gap-2 py-3.5 sm:grid-cols-[220px_1fr] sm:gap-6">
                    <span class="sm:pt-0.5">{{ __('API provider') }}</span>
                    <div class="space-y-2">
                        @foreach (['anthropic' => 'Anthropic', 'openai' => __('OpenAI-compatible')] as $value => $label)
                            <label class="flex items-start gap-2.5">
                                <input type="radio" wire:model.live="provider" value="{{ $value }}" class="mt-0.5 size-4 accent-accent">
                                <span>{{ $label }}</span>
                            </label>
                        @endforeach
                        <p class="text-2xs text-muted">{{ __('The OpenAI-compatible option works with OpenAI, OpenRouter, Ollama and similar services.') }}</p>
                    </div>
                </div>
                <div class="grid items-start gap-2 py-3.5 sm:grid-cols-[220px_1fr] sm:gap-6">
                    <label for="base" class="sm:pt-2">{{ __('API base URL') }}</label>
                    <div>
                        <input id="base" wire:model="baseUrl" spellcheck="false" autocomplete="off"
                               placeholder="{{ $provider === 'openai' ? 'https://api.openai.com/v1' : 'https://api.anthropic.com' }}"
                               class="{{ $field }} font-mono sm:w-96 {{ $errors->has('baseUrl') ? 'border-crit' : 'border-line' }}">
                        @error('baseUrl')
                            <p class="mt-1.5 text-[13px] text-crit">{{ $message }}</p>
                        @else
                            <p class="mt-1.5 text-2xs text-muted">{{ __('Leave empty to use the provider\'s own address.') }}</p>
                        @enderror
                    </div>
                </div>
                <div class="grid items-start gap-2 py-3.5 sm:grid-cols-[220px_1fr] sm:gap-6">
                    <label for="model" class="sm:pt-2">{{ __('Model') }}</label>
                    <div>
                        <input id="model" wire:model="model" spellcheck="false" autocomplete="off"
                               class="{{ $field }} font-mono sm:w-80 {{ $errors->has('model') ? 'border-crit' : 'border-line' }}">
                        @error('model')
                            <p class="mt-1.5 text-[13px] text-crit">{{ $message }}</p>
                        @else
                            <p class="mt-1.5 text-2xs text-muted">{{ __('Type the model name from your provider\'s documentation.') }}</p>
                        @enderror
                    </div>
                </div>
                <div class="grid items-start gap-2 py-3.5 sm:grid-cols-[220px_1fr] sm:gap-6">
                    <span>{{ __('Actions without approval') }}</span>
                    <div>
                        <label class="flex items-start gap-2.5">
                            <input type="checkbox" wire:model="auto" class="mt-0.5 size-4 accent-accent">
                            {{ __('It may block attacking addresses for up to 24 hours and limit sites for up to 2 hours') }}
                        </label>
                        <p class="mt-1 ml-[26px] text-2xs text-muted">{{ __('Both lift by themselves when they expire and can be undone with one click. When this is off, it offers these as suggestions too. Every other change always waits for your approval.') }}</p>
                    </div>
                </div>
                <div class="grid items-start gap-2 py-3.5 sm:grid-cols-[220px_1fr] sm:gap-6">
                    <label for="budget" class="sm:pt-2">{{ __('Monthly spending limit') }}</label>
                    <div>
                        <div class="flex items-center gap-2">
                            <span class="text-muted">$</span>
                            <input id="budget" wire:model="budget" inputmode="decimal" placeholder="{{ __('Unlimited') }}"
                                   class="{{ $field }} num w-32 {{ $errors->has('budget') ? 'border-crit' : 'border-line' }}">
                        </div>
                        @error('budget')
                            <p class="mt-1.5 text-[13px] text-crit">{{ $message }}</p>
                        @else
                            <p class="mt-1.5 text-2xs text-muted">{{ __('When this month\'s estimated spending reaches the limit, AI takes no new questions until the end of the month. Leave it empty for no limit.') }}</p>
                        @enderror
                    </div>
                </div>
            </div>
            <div class="mt-5">
                <button type="submit" class="h-9 rounded-md bg-accent px-3.5 font-medium text-accent-fg hover:brightness-110">{{ __('Save') }}</button>
            </div>
        </form>
        <p class="border-t border-line px-5 py-3 text-2xs text-muted">{{ __('Your questions and the panel information AI reads (site names, statuses, records, log lines) are sent to the selected AI provider for an answer. Passwords, .env values, private keys and API keys are not sent.') }}</p>
    </section>

    <section class="rounded-xl border border-line bg-surface">
        <h2 class="flex h-12 items-center border-b border-line px-5 text-[14.5px] font-semibold">{{ __('Usage') }}</h2>
        <div class="overflow-x-auto">
            <table class="w-full min-w-[480px] text-[13.5px]">
                <thead>
                    <tr class="border-b border-line text-left text-2xs tracking-[.06em] text-muted uppercase">
                        <th class="px-5 py-2.5 font-medium"></th>
                        <th class="px-5 py-2.5 text-right font-medium">{{ __('Requests') }}</th>
                        <th class="px-5 py-2.5 text-right font-medium">{{ __('Input tokens') }}</th>
                        <th class="px-5 py-2.5 text-right font-medium">{{ __('Output tokens') }}</th>
                        <th class="px-5 py-2.5 text-right font-medium">{{ __('Estimated cost') }}</th>
                    </tr>
                </thead>
                <tbody class="num divide-y divide-line">
                    @foreach (['this' => $thisMonth, 'last' => $lastMonth] as $month => $row)
                        <tr>
                            <td class="px-5 py-2.5">{{ $month === 'this' ? __('This month') : __('Last month') }}</td>
                            <td class="px-5 py-2.5 text-right">{{ $tokens($row->requests) }}</td>
                            <td class="px-5 py-2.5 text-right">{{ $tokens($row->input) }}</td>
                            <td class="px-5 py-2.5 text-right">{{ $tokens($row->output) }}</td>
                            <td class="px-5 py-2.5 text-right">{{ $money($row->cost) }}@if ($month === 'this' && $savedBudget) <span class="text-muted">/ {{ $money($savedBudget) }}</span>@endif</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        <p class="border-t border-line px-5 py-3 text-2xs text-muted">{{ __('Amounts are estimates from list prices; the exact bill is in your provider\'s dashboard.') }}</p>
    </section>
</div>
