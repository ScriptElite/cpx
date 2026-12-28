@php
    use App\Services\Security\Waf;
    use App\Support\Badge;
    $tz = config('cpx.timezone');
    $field = 'h-9 rounded-md border bg-surface px-3 text-[13.5px] outline-none focus:border-accent';
    $btn = 'flex h-9 items-center gap-2 rounded-md border border-line bg-surface px-3.5 text-[13.5px] font-medium hover:bg-surface-2 disabled:opacity-40';
    $primary = 'flex h-9 items-center gap-2 rounded-md bg-accent px-3.5 text-[13.5px] font-medium text-accent-fg hover:brightness-110 disabled:opacity-40';
    $link = 'text-[13px] text-accent hover:underline whitespace-nowrap';
    $when = fn ($t) => \App\Support\When::withTime($t);
@endphp
<div class="space-y-6">
    <div>
        <x-site-header :site="$site" active="security" tool="WAF" />
        <h1 class="mt-6 text-[18px] font-semibold tracking-tight">{{ __('Web application firewall') }}</h1>
        <p class="mt-1 max-w-3xl text-[13px] text-muted">{{ __('ModSecurity and the OWASP Core Rule Set catch requests such as SQL injection, XSS and path traversal attacks on the site. The site runs with :site; on both stacks the WAF runs in front of Nginx.', ['site' => $site->stackLabel()]) }}</p>
    </div>

    @if (! $installed)
        <section class="rounded-xl border border-line bg-surface px-5 py-12 text-center text-[13.5px]">
            <p class="font-medium">{{ __('ModSecurity is not installed') }}</p>
            @if ($admin)
                <p class="mt-1 text-muted">{{ __('Install it on the server first to use the WAF.') }}</p>
                <a href="{{ route('components.index', ['tab' => 'other']) }}" wire:navigate class="{{ $primary }} mx-auto mt-4 w-fit"><x-icon name="package-plus" />{{ __('Install from Software') }}</a>
            @else
                <p class="mt-1 text-muted">{{ __('When your server administrator installs the WAF, you can manage it on this page.') }}</p>
            @endif
        </section>
    @else
        <section class="min-w-0 rounded-xl border border-line bg-surface">
            <form wire:submit="saveMode" class="flex flex-wrap items-center gap-3 border-b border-line px-5 py-3 text-[13.5px]">
                <label for="waf-mode">{{ __('Mode') }}</label>
                <select id="waf-mode" wire:model="mode" class="{{ $field }} {{ $errors->has('mode') ? 'border-crit' : 'border-line' }}">
                    <option value="">{{ __('Server setting (:modes)', ['modes' => Waf::MODES[$server['mode']]]) }}</option>
                    @foreach (Waf::MODES as $k => $l)
                        <option value="{{ $k }}">{{ $l }}</option>
                    @endforeach
                </select>
                <button type="submit" class="{{ $btn }}">{{ __('Save') }}</button>
                <x-status-badge class="ml-1" :status="match ($effective) { 'block' => new Badge(__('Attacks are blocked'), 'ok'), 'detect' => new Badge(__('Attacks are only logged'), 'info'), default => new Badge(__('Off'), 'warn') }" />
                <button type="button" wire:click="openExclude" class="{{ $btn }} ml-auto"><x-icon name="plus" />{{ __('Add exception') }}</button>
                @error('mode') <p class="w-full text-[13px] text-crit">{{ $message }}</p> @enderror
            </form>
            <div class="flex gap-5 overflow-x-auto overflow-y-hidden border-b border-line px-5 text-[13.5px]" role="tablist">
                @foreach ($this::TABS as $key => $label)
                    <button type="button" role="tab" aria-selected="{{ $tab === $key ? 'true' : 'false' }}" wire:click="$set('tab', @js($key))"
                            @class(['-mb-px h-11 border-b-2 whitespace-nowrap', 'border-accent font-medium text-fg' => $tab === $key, 'border-transparent text-muted hover:text-fg' => $tab !== $key])>
                        {{ $label }}{{ $key === 'exceptions' && $exclusions->isNotEmpty() ? ' ('.$exclusions->count().')' : '' }}
                    </button>
                @endforeach
            </div>

            @if ($tab === 'exceptions')
                <div class="relative overflow-x-auto">
                    <table class="w-full text-[13.5px] sm:min-w-[600px]">
                        <thead>
                            <tr class="border-b border-line text-left text-2xs tracking-[.06em] text-muted uppercase">
                                <th class="py-2.5 pr-3 pl-5 font-medium">{{ __('Rule') }}</th>
                                <th class="px-3 py-2.5 font-medium">{{ __('Where') }}</th>
                                <th class="hidden px-3 py-2.5 font-medium sm:table-cell">{{ __('Notice') }}</th>
                                <th class="py-2.5 pr-5 pl-3"></th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-line">
                            @forelse ($exclusions as $x)
                                <tr wire:key="x-{{ $x->id }}" class="hover:bg-surface-2/60">
                                    <td class="py-3 pr-3 pl-5 font-mono text-[13px] font-medium">{{ $x->rule_id }}</td>
                                    <td class="px-3 py-3 {{ $x->path === '' ? '' : 'font-mono text-[13px]' }}">{{ $x->pathLabel() }}</td>
                                    <td class="hidden px-3 py-3 text-muted sm:table-cell">{{ $x->note ?? '—' }}<span class="block text-2xs">{{ $x->user?->name }} · {{ \App\Support\When::date($x->created_at) }}</span></td>
                                    <td class="py-3 pr-5 pl-3 text-right"><button type="button" wire:click="removeExclusion({{ $x->id }})" class="text-[13px] text-crit hover:underline">{{ __('Remove') }}</button></td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="4" class="px-5 py-12 text-center">
                                        <p class="font-medium">{{ __('No exceptions') }}</p>
                                        <p class="mx-auto mt-1 max-w-md text-[13px] text-muted">{{ __('If a rule blocks the site\'s own requests (a false alarm), turn that rule off only for this site or under a path.') }}</p>
                                    </td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            @elseif ($wafError)
                <p class="px-5 py-10 text-center text-[13.5px] text-muted">{{ $wafError }}</p>
            @else
                <div class="relative overflow-x-auto">
                    <table class="w-full text-[13.5px] sm:min-w-[760px]">
                        <thead>
                            <tr class="border-b border-line text-left text-2xs tracking-[.06em] text-muted uppercase">
                                <th class="py-2.5 pr-3 pl-5 font-medium">{{ __('Time') }}</th>
                                <th class="px-3 py-2.5 font-medium">{{ __('Address') }}</th>
                                <th class="px-3 py-2.5 font-medium">{{ __('Requests') }}</th>
                                <th class="hidden px-3 py-2.5 font-medium lg:table-cell">{{ __('Rule') }}</th>
                                <th class="px-3 py-2.5 font-medium">{{ __('Result') }}</th>
                                <th class="py-2.5 pr-5 pl-3"></th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-line">
                            @forelse ($events as $e)
                                @php
                                    $rule = collect($e['rules'])->first();
                                    $path = parse_url((string) $e['uri'], PHP_URL_PATH) ?: '/';
                                @endphp
                                <tr wire:key="ev-{{ $e['id'] }}" class="align-top hover:bg-surface-2/60">
                                    <td class="num py-3 pr-3 pl-5 whitespace-nowrap text-muted">{{ $when(\Illuminate\Support\Carbon::parse($e['time'])) }}</td>
                                    <td class="px-3 py-3 font-mono text-[13px]">{{ $e['ip'] }}</td>
                                    <td class="max-w-[22rem] px-3 py-3"><span class="block truncate font-mono text-[13px]" title="{{ $e['method'] }} {{ $e['uri'] }}">{{ $e['method'] }} {{ $e['uri'] }}</span></td>
                                    <td class="hidden max-w-[18rem] px-3 py-3 lg:table-cell">
                                        @if ($rule)
                                            <span class="font-mono text-[13px]">{{ $rule['id'] }}</span>
                                            <span class="block truncate text-2xs text-muted" title="{{ $rule['message'] }}">{{ $rule['message'] }}</span>
                                        @endif
                                    </td>
                                    <td class="px-3 py-3 whitespace-nowrap"><x-status-badge :status="$e['blocked'] ? new Badge(__('Blocked'), 'crit') : new Badge(__('Logged'), 'warn')" /></td>
                                    <td class="py-3 pr-5 pl-3 text-right whitespace-nowrap">
                                        <div class="flex flex-col items-end gap-1">
                                        @if ($admin)
                                            @if (in_array($e['ip'], $blocked, true))
                                                <span class="text-2xs text-muted">{{ __('Blocked') }}</span>
                                            @else
                                                <button type="button" wire:click="openBlock(@js($e['ip']), {{ $site->id }}, @js('WAF: '.($rule ? $rule['id'].' '.$rule['message'] : $e['uri'])))" class="{{ $link }}">{{ __('Block IP') }}</button>
                                            @endif
                                        @endif
                                        @if ($rule)
                                            <button type="button" wire:click="openExclude({{ $rule['id'] }}, @js($path))" class="{{ $link }}" title="{{ __('If this request is the site\'s own') }}">{{ __('False alarm') }}</button>
                                        @endif
                                        </div>
                                    </td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="6" class="px-5 py-12 text-center">
                                        <p class="font-medium">{{ __('No attacks caught') }}</p>
                                        <p class="mt-1 text-[13px] text-muted">{{ __('Requests the WAF logged or blocked on this site appear here.') }}</p>
                                    </td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            @endif
            <p class="border-t border-line px-5 py-3 text-2xs text-muted">{{ __('Server setting: :modes, paranoia level :paranoia. See the false alarms with "Monitor only" first, then switch to "Block".', ['modes' => Waf::MODES[$server['mode']], 'paranoia' => $server['paranoia']]) }}</p>
        </section>
    @endif

    {{-- 添加例外 --}}
    <x-modal :title="__('Rule exception')" show="excluding">
        <form wire:submit="saveExclusion">
            <h2 class="flex h-12 items-center border-b border-line px-5 text-[14.5px] font-semibold">{{ __('Rule exception') }}</h2>
            <div class="grid items-start gap-x-4 gap-y-3 p-5 text-[13.5px] sm:grid-cols-[6rem_minmax(0,1fr)]">
                <label for="x-rule" class="sm:pt-2">{{ __('Rule') }}</label>
                <div>
                    <input id="x-rule" wire:model="ruleId" inputmode="numeric" placeholder="942100" class="{{ $field }} w-40 font-mono text-[13px] {{ $errors->has('ruleId') ? 'border-crit' : 'border-line' }}">
                    @error('ruleId') <p class="mt-1.5 text-[13px] text-crit">{{ $message }}</p> @enderror
                </div>
                <label for="x-path" class="sm:pt-2">{{ __('Path') }}</label>
                <div>
                    <input id="x-path" wire:model="path" placeholder="{{ __('empty: the whole site, for example /wp-admin/') }}" spellcheck="false" class="{{ $field }} w-full font-mono text-[13px] {{ $errors->has('path') ? 'border-crit' : 'border-line' }}">
                    @error('path')
                        <p class="mt-1.5 text-[13px] text-crit">{{ $message }}</p>
                    @else
                        <p class="mt-1.5 text-2xs text-muted">{{ __('The rule is turned off only for requests starting with this path.') }}</p>
                    @enderror
                </div>
                <label for="x-note" class="sm:pt-2">{{ __('Notice') }}</label>
                <div>
                    <input id="x-note" wire:model="note" maxlength="200" placeholder="{{ __('optional, for example Page editor') }}" class="{{ $field }} w-full {{ $errors->has('note') ? 'border-crit' : 'border-line' }}">
                    @error('note') <p class="mt-1.5 text-[13px] text-crit">{{ $message }}</p> @enderror
                </div>
            </div>
            <div class="flex justify-end gap-2 border-t border-line px-5 py-3">
                <button type="button" wire:click="$set('excluding', false)" class="{{ $btn }}">{{ __('Cancel') }}</button>
                <button type="submit" class="{{ $primary }}">{{ __('Turn off the rule') }}</button>
            </div>
        </form>
    </x-modal>

    @if ($admin)
        @include('livewire.security.block-modal')
    @endif
</div>
