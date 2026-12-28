@php
    use App\Services\Stats\DiskBreakdown;
    use App\Support\Bytes;
    $total = max($disk['total'], 1);
    $links = [
        'web' => route('sites.files', $site),
        'mail' => $site->mailDomain ? route('mail.show', $site->mailDomain) : null,
        'databases' => route('databases.index', ['site' => $site->id]),
        'backups' => $site->laravelApp ? route('laravel.show', [$site->laravelApp, 'section' => 'backups']) : null,
    ];
@endphp
<div class="space-y-6">
    <x-site-header :site="$site" active="files" :tool="__('Disk usage')" />
    <div class="flex flex-wrap items-end justify-between gap-4">
        <div>
            <h1 class="text-[18px] font-semibold tracking-tight">{{ __('Disk usage') }}</h1>
            <p class="mt-1 text-[13px] text-muted">{{ __('The space the site takes on disk: files, email, databases and application backups.') }}</p>
        </div>
        <button type="button" wire:click="measure" wire:loading.attr="disabled" wire:target="measure" class="flex h-9 items-center gap-2 rounded-md border border-line bg-surface px-3.5 text-[13.5px] hover:bg-surface-2 disabled:opacity-60">
            <x-icon name="refresh-cw" class="size-3.5" wire:loading.class="animate-spin" wire:target="measure" />{{ __('Measure now') }}
        </button>
    </div>

    <section class="min-w-0 rounded-xl border border-line bg-surface">
        @if ($agentError)
            <p class="border-b border-line px-5 py-3 text-[13px] text-crit">{{ $agentError }}</p>
        @endif
        <div class="overflow-x-auto">
            <table class="w-full min-w-[560px] text-[13.5px]">
                <thead>
                    <tr class="border-b border-line text-left text-2xs tracking-[.06em] text-muted uppercase">
                        <th class="py-2.5 pr-3 pl-5 font-medium">{{ __('Part') }}</th>
                        <th class="px-3 py-2.5 text-right font-medium">{{ __('Size') }}</th>
                        <th class="w-56 px-3 py-2.5 font-medium">{{ __('Share') }}</th>
                        <th class="py-2.5 pr-5 pl-3"></th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-line">
                    @foreach (DiskBreakdown::PARTS as $key => [$label, $hint])
                        @php $bytes = $disk['parts'][$key]; @endphp
                        <tr class="hover:bg-surface-2/60">
                            <td class="py-3 pr-3 pl-5">
                                <span class="font-medium">{{ $label }}</span>
                                <span class="block text-2xs text-muted">{{ $hint }}</span>
                            </td>
                            <td class="num px-3 py-3 text-right whitespace-nowrap">{{ $bytes === null ? __('Not measured') : Bytes::format($bytes) }}</td>
                            <td class="px-3 py-3">
                                @if ($bytes !== null)
                                    <div class="flex items-center gap-2.5">
                                        <span class="h-1.5 w-32 overflow-hidden rounded-full bg-surface-2"><span class="block h-full rounded-full bg-muted" style="width: {{ $bytes > 0 ? max(1, round($bytes / $total * 100)) : 0 }}%"></span></span>
                                        <span class="num text-[12.5px] text-muted">{{ \App\Support\Num::percent(round($bytes / $total * 100)) }}</span>
                                    </div>
                                @endif
                            </td>
                            <td class="py-3 pr-5 pl-3 text-right">
                                @if ($links[$key])
                                    <a href="{{ $links[$key] }}" wire:navigate class="text-[13px] text-accent hover:underline">{{ __('Open') }}</a>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
                <tfoot>
                    <tr class="border-t border-line">
                        <td class="py-3 pr-3 pl-5 font-semibold">{{ __('Total') }}</td>
                        <td class="num px-3 py-3 text-right font-semibold whitespace-nowrap">{{ Bytes::format($disk['total']) }}</td>
                        <td colspan="2" class="py-3 pr-5 pl-3 text-[13px] text-muted">
                            @if ($customer?->package?->limit('disk'))
                                {{ __('Plan disk :package; counted together with all the account\'s sites.', ['package' => Bytes::format($customer->package->limit('disk'))]) }}
                            @endif
                        </td>
                    </tr>
                </tfoot>
            </table>
        </div>
        <p class="border-t border-line px-5 py-3 text-2xs text-muted">
            {{ $disk['measured_at'] ? __('Last measured :measured_at; files are measured every 30 minutes.', ['measured_at' => \App\Support\When::dateTime($disk['measured_at'])]) : __('Files have not been measured yet; they are measured every 30 minutes.') }}
            @if ($disk['server_backups'] > 0)
                {{ __('Copies in server backups :server_backups; these do not count toward the quota.', ['server_backups' => Bytes::format($disk['server_backups'])]) }}
            @endif
        </p>
    </section>
</div>
