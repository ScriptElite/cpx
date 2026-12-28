@php
    use App\Support\Countries;
    use App\Support\Num;
    $n = count($chosen);
    $blockedCount = count($blockedCodes);
    $title = $scopeOnly ? __('Change coverage') : __('Block a country');
    $scopes = [
        'web' => [__('Websites only (80, 443)'), __('Visitors see a 403 page. Mail, SSH, FTP and the panel are not affected; SSL certificate renewals keep working.')],
        'server' => [__('Whole server'), __('Besides the websites, SSH, FTP, the panel and mail sign-ins (IMAP, POP3, SMTP) are closed too. Incoming mail (25) and DNS (53) stay open; messages from mail servers in those countries are not lost. The webmail page keeps opening.')],
    ];
@endphp
{{-- 封禁国家 / 修改范围：国家列表，以及对其关闭的内容。 --}}
<x-modal :title="$title" show="blockingCountries" size="max-w-2xl">
    <form wire:submit="saveCountries" class="flex max-h-[calc(100vh-2rem)] flex-col">
        <h2 class="flex h-12 shrink-0 items-center border-b border-line px-5 text-[14.5px] font-semibold">{{ $title }}</h2>
        <div class="space-y-4 overflow-y-auto p-5 text-[13.5px]">
            @unless ($scopeOnly)
                <div class="grid gap-2 sm:grid-cols-[110px_1fr] sm:items-start">
                    <label for="country-query" class="sm:pt-2.5">{{ __('Countries') }}</label>
                    <div>
                        <div class="relative" x-data="{ open: false }" @click.outside="open = false">
                            <div @class(['flex min-h-10 flex-wrap items-center gap-1.5 rounded-md border bg-surface px-1.5 py-1.5 focus-within:border-accent', 'border-crit' => $errors->has('countryCodes'), 'border-line' => ! $errors->has('countryCodes')])>
                                @foreach ($chosen as $code)
                                    <span wire:key="chosen-{{ $code }}" class="inline-flex h-7 items-center gap-1.5 rounded border border-line bg-surface-2 pr-1 pl-2 text-[13px]">
                                        <span class="font-mono text-2xs font-medium text-muted">{{ $code }}</span>{{ Countries::name($code) }}
                                        <button type="button" wire:click="dropCountry('{{ $code }}')" class="grid size-5 place-items-center rounded text-muted hover:bg-surface hover:text-fg" aria-label="{{ __('Take :country off the list', ['country' => Countries::name($code)]) }}"><x-icon name="x" class="size-3.5" /></button>
                                    </span>
                                @endforeach
                                <input id="country-query" type="text" wire:model.live.debounce.200ms="countryQuery" placeholder="{{ __('Add a country…') }}" spellcheck="false" autocomplete="off"
                                       @focus="open = true" @input="open = true" @keydown.escape.stop="open = false"
                                       @if ($suggestions !== []) @keydown.enter.prevent="$wire.addCountry('{{ $suggestions[0] }}')" @else @keydown.enter.prevent @endif
                                       class="h-7 min-w-32 flex-1 bg-transparent px-1.5 text-[13.5px] outline-none">
                            </div>
                            @if ($suggestions !== [])
                                <ul x-show="open" x-cloak class="absolute top-full right-0 left-0 z-20 mt-1 max-h-56 overflow-y-auto rounded-lg border border-line bg-surface py-1 shadow-lg" role="listbox">
                                    @foreach ($suggestions as $code)
                                        <li wire:key="suggest-{{ $code }}">
                                            <button type="button" wire:click="addCountry('{{ $code }}')" class="flex w-full items-center gap-2 px-3 py-2 text-left hover:bg-surface-2" role="option">
                                                <span class="w-7 shrink-0 rounded border border-line bg-surface-2 py-px text-center font-mono text-2xs font-medium">{{ $code }}</span>{{ Countries::name($code) }}
                                            </button>
                                        </li>
                                    @endforeach
                                </ul>
                            @elseif (trim($countryQuery) !== '')
                                <p x-show="open" x-cloak class="absolute top-full right-0 left-0 z-20 mt-1 rounded-lg border border-line bg-surface px-3 py-2 text-[13px] text-muted shadow-lg">{{ __('No such country can be added.') }}</p>
                            @endif
                        </div>
                        @error('countryCodes') <p class="mt-1.5 text-[13px] break-words text-crit" role="alert">{{ $message }}</p> @enderror
                        @if ($n > 0)
                            <p class="num mt-1.5 text-2xs text-muted">{{ trans_choice('In the last 30 days this country sent :requests requests from :visitors visitors.|In the last 30 days these :count countries sent :requests requests from :visitors visitors.', $n, ['count' => Num::format($n), 'requests' => Num::format($chosenTraffic['requests']), 'visitors' => Num::format($chosenTraffic['visitors'])]) }}</p>
                        @else
                            <p class="mt-1.5 text-2xs text-muted">{{ __('Type its name or its two-letter code; you can also tick countries in the list first.') }}</p>
                        @endif
                    </div>
                </div>
            @endunless

            <div class="grid gap-2 sm:grid-cols-[110px_1fr] sm:items-start">
                <span id="country-scope">{{ __('Scope') }}</span>
                <div role="radiogroup" aria-labelledby="country-scope">
                    <div class="space-y-3">
                        @foreach ($scopes as $key => [$label, $help])
                            <label class="flex cursor-pointer items-start gap-2.5">
                                <input type="radio" wire:model.live="countryScope" value="{{ $key }}" class="mt-0.5 size-4 shrink-0 accent-accent">
                                <span><span class="font-medium">{{ $label }}</span><span class="mt-0.5 block text-2xs text-muted">{{ $help }}</span></span>
                            </label>
                        @endforeach
                    </div>
                    @error('countryScope') <p class="mt-1.5 text-[13px] break-words text-crit" role="alert">{{ $message }}</p> @enderror
                    @if ($blockedCount > 0)
                        <p class="mt-3 text-2xs text-muted">{{ trans_choice('The scope is the same for every blocked country; the :count country blocked now follows this choice too.|The scope is the same for every blocked country; the :count countries blocked now follow this choice too.', $blockedCount, ['count' => Num::format($blockedCount)]) }}</p>
                    @else
                        <p class="mt-3 text-2xs text-muted">{{ __('The scope is the same for every blocked country.') }}</p>
                    @endif
                </div>
            </div>

            @if (in_array('US', $chosen, true))
                <div class="flex items-start gap-3 rounded-lg border border-line border-l-4 border-l-warn bg-warn-soft px-4 py-3" role="alert">
                    <x-icon name="triangle-alert" class="mt-0.5 shrink-0 text-warn" />
                    <p><span class="font-medium">{{ __('If the United States are blocked, search engines cannot see your sites.') }}</span> {{ __('Google, Bing and most payment, shipping and monitoring services connect from addresses in the United States. You can add the ones you need to Allowed addresses one by one.') }}</p>
                </div>
            @endif

            <ul class="space-y-1.5 text-[13px] text-muted">
                <li class="flex items-start gap-2.5"><x-icon name="check" class="mt-0.5 shrink-0 text-ok" />{{ __('Always let through: Allowed addresses (:count), the server\'s own addresses and Cloudflare\'s proxy addresses.', ['count' => Num::format($allowedCount)]) }}</li>
                @if ($home !== null)
                    <li class="flex items-start gap-2.5"><x-icon name="check" class="mt-0.5 shrink-0 text-ok" />{{ __('The country you are connected from (:country) cannot be blocked.', ['country' => Countries::name($home)]) }}</li>
                @endif
                <li class="flex items-start gap-2.5"><x-icon name="check" class="mt-0.5 shrink-0 text-ok" /><span><x-t text="If you lock yourself out, :command on the server lifts every country block."><x-slot:command><span class="font-mono text-[12.5px] text-fg">cpx firewall countries off</span></x-slot:command></x-t></span></li>
            </ul>
        </div>
        <div class="flex shrink-0 justify-end gap-2 border-t border-line px-5 py-3">
            <button type="button" wire:click="$set('blockingCountries', false)" class="{{ $btn }}">{{ __('Cancel') }}</button>
            @if ($scopeOnly)
                <button type="submit" wire:loading.attr="disabled" wire:target="saveCountries" class="{{ $primary }}">{{ __('Save') }}</button>
            @else
                <button type="submit" wire:loading.attr="disabled" wire:target="saveCountries" @disabled($n === 0) class="{{ $danger }}"><x-icon name="ban" />{{ trans_choice('Block :count country|Block :count countries', max($n, 1), ['count' => Num::format(max($n, 1))]) }}</button>
            @endif
        </div>
    </form>
</x-modal>
