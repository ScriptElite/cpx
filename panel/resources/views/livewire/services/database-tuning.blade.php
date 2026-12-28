@php
    use App\Support\Bytes;
    use App\Support\Num;
    use App\Support\When;
    $btn = 'flex h-9 items-center gap-2 rounded-md border border-line bg-surface px-3.5 text-[13.5px] font-medium hover:bg-surface-2 disabled:opacity-40';
    $primary = 'flex h-9 items-center gap-2 rounded-md bg-accent px-3.5 text-[13.5px] font-medium text-accent-fg hover:brightness-110 disabled:opacity-40';
    $readOnly = auth()->user()->isReadOnly();
    $windowLevel = $level === \App\Services\Tuning\TuningSettings::WINDOW;
    $kind = $report['kind'] ?? null;
    $Opt = \App\Services\Tuning\Optimization::class;
@endphp
<div>
    @if ($error)
        <p class="mx-5 mt-4 rounded-lg bg-crit-soft px-3 py-2 text-[13px] text-crit" role="alert">{{ $error }}</p>
    @endif

    @if ($report === null)
        <div class="flex flex-wrap items-center gap-x-3 gap-y-2 p-5 text-[13.5px]">
            <x-icon name="info" class="text-muted" />
            <span class="flex-1">{{ __('Optimization is off: nothing is measured and no suggestions are shown.') }}</span>
            <a href="{{ route('services.index', ['tab' => 'optimization']) }}" wire:navigate class="font-medium text-accent hover:underline">{{ __('Optimization settings') }}</a>
        </div>
    @elseif (! $report['measured'])
        <div class="flex flex-wrap items-center gap-x-3 gap-y-2 p-5 text-[13.5px]">
            <x-icon name="gauge" class="text-muted" />
            <span class="flex-1">{{ __('Not measured yet. Measurements are taken every hour; suggestions are more accurate with at least an hour of data.') }}</span>
            @unless ($readOnly)
                <button type="button" wire:click="measure" wire:loading.attr="disabled" wire:target="measure" class="{{ $btn }}"><x-icon name="refresh-cw" wire:loading.class="animate-spin" wire:target="measure" />{{ __('Measure now') }}</button>
            @endunless
        </div>
    @else
        @php $machine = $report['machine']; @endphp
        <div class="space-y-4 p-5">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <p class="text-[13px] text-muted">
                    {{ __('Based on the last :period of measurements', ['period' => $report['hours'] >= 48 ? __(':n days', ['n' => Num::format(round($report['hours'] / 24))]) : __(':n hours', ['n' => Num::format(max(1, round($report['hours'])))])]) }}
                    · {{ __('server :ram RAM, :cpus cores', ['ram' => Bytes::format(((int) ($machine['memory_mb'] ?? 0)) << 20), 'cpus' => $machine['cpus'] ?? '—']) }}@if ($machine['disk'] ?? null), {{ ['nvme' => 'NVMe', 'ssd' => 'SSD', 'hdd' => __('spinning disk')][$machine['disk']] ?? '' }}@endif
                    · {{ __('last measured :when', ['when' => mb_strtolower(When::withTime($report['measured_at']))]) }}
                </p>
                @unless ($readOnly)
                    <button type="button" wire:click="measure" wire:loading.attr="disabled" wire:target="measure" class="flex items-center gap-1.5 text-[13px] text-accent hover:underline">
                        <x-icon name="refresh-cw" class="size-3.5" wire:loading.class="animate-spin" wire:target="measure" />{{ __('Measure now') }}
                    </button>
                @endunless
            </div>
            <div class="grid grid-cols-2 gap-px overflow-hidden rounded-lg border border-line bg-line lg:grid-cols-4">
                @foreach ($report['cells'] as [$label, $value, $note, $tone])
                    <div class="bg-surface px-4 py-3">
                        <p class="text-2xs text-muted">{{ $label }}</p>
                        <p @class(['num mt-1 text-[18px] font-semibold', 'text-warn' => $tone === 'warn'])>{{ $value }}</p>
                        <p class="text-2xs text-muted">{{ $note }}</p>
                    </div>
                @endforeach
            </div>
            @if ($report['notice'] ?? null)
                <p class="flex items-start gap-2 rounded-lg border border-warn/30 bg-warn-soft px-3 py-2 text-[13px]"><x-icon name="triangle-alert" class="mt-0.5 text-warn" />{{ $report['notice'] }}</p>
            @endif
            @if ($aiOn)
                <p class="flex items-center gap-1.5 text-2xs text-muted"><x-icon name="sparkles" class="size-3.5 text-accent" />{{ __('Explanations are from AI. The values come from measurement rules; AI only picks within the safe range.') }}</p>
            @else
                <div class="flex flex-wrap items-center gap-x-3 gap-y-2 rounded-lg bg-surface-2 px-3 py-2.5 text-[13px]">
                    <x-icon name="info" class="text-muted" />
                    <span class="flex-1">{{ $kind !== 'database' ? __('Suggestions come from the measurement rules. Turn on AI to have the reasons written for this server.') : __('Suggestions come from measurement rules. Turn on AI to have it explain which index would speed up slow queries.') }}</span>
                    @if (auth()->user()->isFullAdmin())
                        <a href="{{ route('ai.settings') }}" wire:navigate class="font-medium text-accent hover:underline">{{ __('AI settings') }}</a>
                    @endif
                </div>
            @endif
        </div>

        <h3 class="flex h-11 items-center gap-2 border-t border-b border-line px-5 text-[14px] font-semibold">{{ __('Suggestions') }} <span class="font-normal text-muted">· {{ $report['count'] }}</span></h3>
        @if ($report['cards'] === [])
            <p class="flex items-center gap-2 px-5 py-4 text-[13.5px]"><x-icon name="circle-check" class="text-ok" />{{ __('No suggestions right now; the settings fit the measurements.') }}</p>
        @endif
        <div class="divide-y divide-line">
            @foreach ($report['cards'] as $card)
                @php $change = $card['change'] ?? null; @endphp
                <div class="px-5 py-4" wire:key="card-{{ $card['key'] }}-{{ $card['state'] }}">
                    <div class="flex flex-wrap items-start justify-between gap-3">
                        <div class="min-w-0">
                            <p class="text-[14px] font-semibold">{{ $card['title'] }}</p>
                            <p class="mt-1 flex flex-wrap items-center gap-x-2 gap-y-1 text-[13px]">
                                <span class="font-mono text-muted">{{ $card['setting'] }}</span>
                                <span class="font-mono"><span class="text-muted line-through decoration-muted/50">{{ $card['from_label'] }}</span> → <b class="font-semibold">{{ $card['to_label'] }}</b></span>
                            </p>
                        </div>
                        @unless ($readOnly)
                            <div class="flex flex-wrap items-center gap-2">
                                @if ($card['state'] === 'new' && $card['blocked'] === null)
                                    <button type="button" wire:click="confirm('{{ $card['key'] }}')" class="{{ $primary }}">{{ __('Apply') }}</button>
                                    @unless ($windowLevel)
                                        <button type="button" wire:click="applyTonight('{{ $card['key'] }}')" class="{{ $btn }}"><x-icon name="calendar-clock" />{{ __('Apply tonight') }}</button>
                                    @endunless
                                    <button type="button" wire:click="dismiss('{{ $card['key'] }}')" class="flex h-9 items-center px-2 text-[13px] text-muted hover:text-fg">{{ __('Dismiss') }}</button>
                                @elseif ($card['state'] === 'new')
                                    <button type="button" wire:click="dismiss('{{ $card['key'] }}')" class="flex h-9 items-center px-2 text-[13px] text-muted hover:text-fg">{{ __('Dismiss') }}</button>
                                @elseif ($card['state'] === 'watching' && $tuner->canUndo($change))
                                    <button type="button" wire:click="undo({{ $change->id }})" class="{{ $btn }}"><x-icon name="undo-2" />{{ __('Undo') }}</button>
                                @elseif ($card['state'] === 'scheduled')
                                    <button type="button" wire:click="cancel({{ $change->id }})" class="{{ $btn }}"><x-icon name="x" />{{ __('Cancel') }}</button>
                                @endif
                            </div>
                        @endunless
                    </div>
                    @if (in_array($card['state'], ['new', 'scheduled'], true))
                        @if ($card['why_ai'])
                            <div class="mt-2.5 flex gap-2.5 rounded-lg bg-accent-soft/60 px-3 py-2.5 text-[13px] leading-relaxed"><x-icon name="sparkles" class="mt-0.5 text-accent" /><p>{{ $card['why_ai'] }}</p></div>
                        @else
                            <p class="mt-2 text-[13px] leading-relaxed">{{ $card['why'] }}</p>
                        @endif
                        <p class="mt-2 flex flex-wrap items-center gap-x-4 gap-y-1 text-2xs text-muted">
                            @php $disruption = $card['disruption'] ?? 'none'; @endphp
                            <span @class(['flex items-center gap-1', 'text-warn' => $disruption === 'restart'])><x-icon :name="['reload' => 'refresh-cw', 'restart' => 'rotate-ccw'][$disruption] ?? 'zap'" class="size-3.5" />{{ $Opt::disruptionText($this->unit, $disruption) }}</span>
                            <span>{{ __('Measured: :measure', ['measure' => $card['measure']]) }}</span>
                            @if ($card['memory_mb'] > 0)
                                <span>{{ __('Memory: +:size', ['size' => Bytes::format($card['memory_mb'] << 20)]) }}</span>
                            @elseif ($card['memory_mb'] < 0)
                                <span>{{ __('Memory: −:size', ['size' => Bytes::format(-$card['memory_mb'] << 20)]) }}</span>
                            @endif
                        </p>
                        @if ($card['blocked'] !== null)
                            <div class="mt-3 flex items-start gap-2 rounded-lg border border-warn/30 bg-warn-soft px-3 py-2 text-[13px]">
                                <x-icon name="triangle-alert" class="mt-0.5 text-warn" />
                                <span>{{ __('Not enough room in the memory budget: this needs :size more. Raise the memory limit or free memory from another service.', ['size' => Bytes::format($card['blocked'] << 20)]) }}</span>
                            </div>
                        @endif
                    @endif
                    @if ($card['state'] === 'watching')
                        <div class="mt-3 flex flex-wrap items-center gap-2 rounded-lg border border-info/30 bg-info-soft px-3 py-2 text-[13px]">
                            <x-icon name="loader-circle" class="animate-spin text-info" />
                            <span><b class="font-medium">{{ __('Applied, being watched:') }}</b> {{ __(':minutes minutes left. If the service stops or the server starts swapping, the old value comes back by itself.', ['minutes' => max(1, (int) ceil(now()->diffInMinutes($change->watch_until)))]) }}</span>
                        </div>
                    @elseif ($card['state'] === 'scheduled')
                        <div class="mt-3 flex items-center gap-2 rounded-lg bg-surface-2 px-3 py-2 text-[13px]">
                            <x-icon name="calendar-clock" class="text-muted" />
                            {{ __('Will be applied :when (maintenance window :start–:end).', ['when' => When::withTime($change->scheduled_for), 'start' => $window[0], 'end' => $window[1]]) }}
                        </div>
                    @elseif ($card['state'] === 'rolled')
                        <div class="mt-3 flex items-start gap-2 rounded-lg border border-warn/30 bg-warn-soft px-3 py-2 text-[13px]">
                            <x-icon name="triangle-alert" class="mt-0.5 text-warn" />
                            <span><b class="font-medium">{{ __('Rolled back by itself (:when).', ['when' => When::withTime($change->finished_at)]) }}</b> {{ $change->note }} {{ __('The value was set back to :value. This suggestion will not be shown again for 7 days.', ['value' => $change->from_label]) }}</span>
                        </div>
                    @endif
                </div>
            @endforeach
        </div>

        @if ($report['fine'] !== [])
            <details class="group border-t border-line">
                <summary class="flex h-11 cursor-pointer list-none items-center gap-2 px-5 text-[13.5px] font-medium">
                    <x-icon name="circle-check" class="text-ok" />{{ __(':count settings that are fine', ['count' => count($report['fine'])]) }}
                    <span class="ml-auto text-2xs font-normal text-muted group-open:hidden">{{ __('Show') }}</span>
                    <span class="ml-auto hidden text-2xs font-normal text-muted group-open:inline">{{ __('Hide') }}</span>
                </summary>
                <div class="overflow-x-auto border-t border-line">
                    <table class="w-full text-[13.5px]">
                        <tbody class="divide-y divide-line">
                            @foreach ($report['fine'] as [$label, $key, $value, $note])
                                <tr>
                                    <td class="py-2 pr-3 pl-5 align-top">{{ $label }}<span class="block font-mono text-2xs text-muted">{{ $key }}</span></td>
                                    <td class="num px-3 py-2 align-top font-mono text-[13px] whitespace-nowrap">{{ $value }}</td>
                                    <td class="px-3 py-2 pr-5 text-[13px] text-muted">{{ $note }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </details>
        @endif
    @endif

    @if ($report !== null && $report['recent']->isNotEmpty())
        <h3 class="flex h-11 items-center border-t border-b border-line px-5 text-[14px] font-semibold">{{ __('Applied in the last 7 days') }}</h3>
        <div class="divide-y divide-line">
            @foreach ($report['recent'] as $c)
                <div class="flex flex-wrap items-center gap-x-4 gap-y-2 px-5 py-2.5 text-[13.5px]" wire:key="recent-{{ $c->id }}">
                    <span class="min-w-0 flex-1">{{ $c->title }} <span class="font-mono text-[13px] text-muted">{{ $c->from_label }} → {{ $c->to_label }}</span></span>
                    <span class="text-[13px] text-muted">{{ When::withTime($c->applied_at) }} · {{ $c->user?->name ?? __('Cpx (automatic)') }}</span>
                    @if (! $readOnly && $tuner->canUndo($c))
                        <button type="button" wire:click="undo({{ $c->id }})" wire:confirm="{{ __('Restore the previous value (:value)?', ['value' => $c->from_label]) }}" class="text-[13px] text-accent hover:underline">{{ __('Undo') }}</button>
                    @endif
                </div>
            @endforeach
        </div>
    @endif

    @if ($report !== null)
        @if ($kind === 'database')
            @include('livewire.services.partials.slow-queries', ['slow' => $report['slow'], 'showSite' => true])
        @endif
        <p class="border-t border-line px-5 py-3 text-2xs text-muted">{{ $report['footer'] ?? $Opt::footer($this->unit) }}</p>
    @endif

    <x-modal :title="$confirm['title'] ?? __('Apply')" show="confirming" size="max-w-xl" close="$wire.set('confirming', null)">
        @if ($confirm)
            @php $budget = $report['budget']; @endphp
            <h2 class="flex h-12 items-center border-b border-line px-5 text-[14.5px] font-semibold">{{ $confirm['title'] }}</h2>
            <div class="space-y-4 p-5 text-[13.5px]">
                <dl class="grid grid-cols-1 gap-x-4 gap-y-2 sm:grid-cols-[160px_1fr]">
                    <dt class="text-muted">{{ __('Setting') }}</dt><dd class="font-mono text-[13px]">{{ $confirm['setting'] }}</dd>
                    <dt class="text-muted">{{ __('Change') }}</dt><dd class="font-mono text-[13px]">{{ $confirm['from_label'] }} → {{ $confirm['to_label'] }}</dd>
                    <dt class="text-muted">{{ __('Downtime') }}</dt><dd @class(['text-warn' => ($confirm['disruption'] ?? 'none') === 'restart'])>{{ $Opt::disruptionText($this->unit, $confirm['disruption'] ?? 'none', true) }}</dd>
                    @if ($confirm['memory_mb'] > 0)
                        <dt class="text-muted">{{ __('Memory budget') }}</dt>
                        <dd>{{ Bytes::format($budget['used'] << 20) }} → {{ Bytes::format(($budget['used'] + $confirm['memory_mb']) << 20) }} <span class="text-muted">/ {{ __(':size limit', ['size' => Bytes::format($budget['limit'] << 20)]) }}</span></dd>
                    @endif
                </dl>
                @if ($windowLevel)
                    <p class="flex items-center gap-2"><x-icon name="calendar-clock" class="text-muted" />{{ __('Will be applied in the maintenance window (:when).', ['when' => When::withTime($nextWindow)]) }}</p>
                @else
                    <fieldset class="space-y-2">
                        <legend class="mb-1 font-medium">{{ __('When') }}</legend>
                        <label class="flex items-center gap-2.5"><input type="radio" wire:model="when" value="now" class="size-4 accent-accent">{{ __('Now') }}</label>
                        <label class="flex items-center gap-2.5"><input type="radio" wire:model="when" value="window" class="size-4 accent-accent">{{ __('In the maintenance window (:when)', ['when' => When::withTime($nextWindow)]) }}</label>
                    </fieldset>
                @endif
                <p class="rounded-lg bg-surface-2 px-3 py-2.5 text-[13px]">{{ __('It is watched for the next :minutes minutes; if the service stops or the server starts swapping, it goes back to :value by itself. You can undo it with one click for :days days.', ['minutes' => \App\Services\Tuning\Tuner::WATCH_MINUTES, 'value' => $confirm['from_label'], 'days' => \App\Services\Tuning\Tuner::UNDO_DAYS]) }}</p>
            </div>
            <div class="flex justify-end gap-2 border-t border-line px-5 py-3">
                <button type="button" wire:click="$set('confirming', null)" class="h-9 rounded-md border border-line px-3.5 text-[13.5px] hover:bg-surface-2">{{ __('Cancel') }}</button>
                <button type="button" wire:click="apply" wire:loading.attr="disabled" wire:target="apply" class="{{ $primary }}"><x-icon name="loader-circle" class="animate-spin" wire:loading wire:target="apply" />{{ __('Apply') }}</button>
            </div>
        @endif
    </x-modal>
</div>
