{{-- 安全扫描的发现项，用于“安全 → 扫描”和站点的扫描页面。 --}}
@php
    // 当前页可勾选的发现项；表头的全选框据此判断本页是否已全部勾选。
    // 服务器设置项与单项操作一致：不提供忽略/修复，因此也不提供勾选。
    $pageIds = $findings->getCollection()->filter(fn ($f) => $f->status === 'open' && ! $f->isServer())->pluck('id')->map(fn ($id) => (string) $id)->all();
    $selectedKeys = array_map('strval', $selected);
    $allOnPage = $pageIds !== [] && array_diff($pageIds, $selectedKeys) === [];
@endphp
@if ($findingStatus === 'open' && $findings->total() > 0)
    <div class="flex flex-wrap items-center gap-2 border-b border-line bg-surface-2/40 px-5 py-3 text-[13px]">
        <span class="mr-auto text-muted">{{ __('Apply to all :count open findings, including other pages', ['count' => $findings->total()]) }}</span>
        <button type="button" wire:click="fixAllFindings" wire:loading.attr="disabled" wire:confirm="{{ __('Apply the recommended fix to every finding that can be fixed automatically?') }}" class="{{ $btn }}"><x-icon name="shield-check" />{{ __('Fix all') }}</button>
        <button type="button" wire:click="deleteAllFindings" wire:loading.attr="disabled" wire:confirm="{{ __('Move every file that can be quarantined to the File Manager trash?') }}" class="{{ $btn }} text-crit"><x-icon name="trash-2" />{{ __('Delete all') }}</button>
        <button type="button" wire:click="ignoreAllFindings" wire:loading.attr="disabled" wire:confirm="{{ __('Ignore every open finding? Ignored findings are not shown in later scans either.') }}" class="{{ $btn }}"><x-icon name="eye-off" />{{ __('Ignore all') }}</button>
    </div>
@endif
@if ($selected !== [])
    <div class="flex flex-wrap items-center gap-2 border-b border-line bg-accent/5 px-5 py-3 text-[13px]">
        <span class="mr-auto font-medium">{{ __(':count findings selected', ['count' => count($selected)]) }}</span>
        @if ($findingStatus === 'open')
            <button type="button" wire:click="fixSelectedFindings" wire:loading.attr="disabled" wire:confirm="{{ __('Apply the recommended fix to the selected findings?') }}" class="{{ $btn }}"><x-icon name="shield-check" />{{ __('Fix selected') }}</button>
            <button type="button" wire:click="ignoreSelectedFindings" wire:loading.attr="disabled" wire:confirm="{{ __('Ignore the selected findings? Ignored findings are not shown in later scans either.') }}" class="{{ $btn }}"><x-icon name="eye-off" />{{ __('Ignore selected') }}</button>
        @endif
        <button type="button" wire:click="clearSelection" class="{{ $btn }} text-muted"><x-icon name="x" />{{ __('Clear selection') }}</button>
    </div>
@endif
<div class="relative overflow-x-auto">
    <table class="w-full text-[13.5px] sm:min-w-[760px]">
        <thead>
            <tr class="border-b border-line text-left text-2xs tracking-[.06em] text-muted uppercase">
                <th class="w-10 py-2.5 pr-1 pl-5 font-medium">
                    @if ($pageIds !== [])
                        <input type="checkbox" class="size-4 cursor-pointer accent-accent" aria-label="{{ __('Select every finding on this page') }}" title="{{ __('Select every finding on this page') }}"
                            @checked($allOnPage) x-on:change="$wire.toggleSelectedPage($event.target.checked, [{{ implode(',', $pageIds) }}])"
                            wire:key="page-box-{{ $findings->currentPage() }}-{{ $allOnPage ? 1 : 0 }}">
                    @endif
                </th>
                <th class="w-24 py-2.5 pr-3 font-medium">{{ __('Severity') }}</th>
                <th class="px-3 py-2.5 font-medium">{{ __('Problem') }}</th>
                @if ($showSite)
                    <th class="hidden px-3 py-2.5 font-medium md:table-cell">{{ __('Site') }}</th>
                @endif
                <th class="hidden py-2.5 pr-5 pl-3 sm:table-cell"></th>
            </tr>
        </thead>
        <tbody class="divide-y divide-line">
            @forelse ($findings as $f)
                @php $on = in_array((string) $f->id, $selectedKeys, true); @endphp
                <tr wire:key="finding-{{ $f->id }}" @class(['align-top', 'bg-accent-soft/40' => $on, 'hover:bg-surface-2/60' => ! $on])>
                    <td class="py-3 pr-1 pl-5">
                        @if ($f->status === 'open' && ! $f->isServer())
                            <input type="checkbox" wire:model.live="selected" value="{{ $f->id }}"
                                aria-label="{{ __('Select this finding') }}" title="{{ __('Select this finding') }}"
                                class="size-4 cursor-pointer accent-accent">
                        @endif
                    </td>
                    <td class="py-3 pr-3"><x-status-badge :status="$f->severityBadge()" /></td>
                    <td class="max-w-[15rem] py-3 pr-5 pl-3 sm:max-w-[34rem] sm:px-3">
                        <span class="font-medium">{{ $f->title() }}</span>
                        @if ($f->path !== '')
                            <span class="mt-0.5 block truncate font-mono text-[12.5px] text-muted" title="{{ $f->path }}">{{ $f->path }}</span>
                        @endif
                        @if ($f->detailText())
                            <span class="mt-0.5 block text-[12.5px] text-muted">{{ $f->detailText() }}</span>
                        @endif
                        @if ($f->status !== 'open')
                            <span class="mt-0.5 block text-2xs text-muted">{{ $f->statusLabel() }}{{ $f->resolver ? ' · '.$f->resolver->name : '' }}{{ $f->resolved_at ? ' · '.\App\Support\When::dateTime($f->resolved_at) : '' }}</span>
                        @endif
                        @if ($showSite && $f->site)
                            <span class="mt-0.5 block font-mono text-2xs text-muted md:hidden">{{ $f->site->domain }}</span>
                        @endif
                        <div class="mt-2 flex flex-wrap gap-x-3 gap-y-1 sm:hidden">
                            @include('livewire.security.finding-actions', ['f' => $f])
                        </div>
                    </td>
                    @if ($showSite)
                        <td class="hidden px-3 py-3 md:table-cell">
                            @if ($f->site)
                                <a href="{{ route('sites.scan', $f->site) }}" wire:navigate class="font-mono text-[13px] hover:text-accent">{{ $f->site->domain }}</a>
                            @else
                                <span class="text-muted">{{ __('Server') }}</span>
                            @endif
                        </td>
                    @endif
                    <td class="hidden py-3 pr-5 pl-3 text-right whitespace-nowrap sm:table-cell">
                        <div class="flex justify-end gap-3">
                        @include('livewire.security.finding-actions', ['f' => $f])
                        </div>
                    </td>
                </tr>
            @empty
                <tr>
                    <td colspan="{{ $showSite ? 5 : 4 }}" class="px-5 py-12 text-center">
                        <p class="font-medium">{{ __('No findings') }}</p>
                        <p class="mt-1 text-[13px] text-muted">{{ __('The scan looks for malicious files, exposed .env and backup files, wrong permissions and outdated software.') }}</p>
                    </td>
                </tr>
            @endforelse
        </tbody>
    </table>
</div>
<div class="num flex flex-wrap items-center gap-3 border-t border-line px-5 py-3 text-2xs text-muted">
    <span>{{ __('Quarantined files cannot be run or downloaded; they wait in the File Manager\'s trash for :quarantine_days days and can be restored from there.', ['quarantine_days' => \App\Services\Security\Scans::QUARANTINE_DAYS]) }}</span>
    @if ($findings->hasPages())
        <span class="ml-auto flex items-center gap-1">
            <button type="button" wire:click="previousPage" @disabled($findings->onFirstPage()) class="h-7 rounded-md border border-line px-2.5 text-[12.5px] text-fg hover:bg-surface-2 disabled:opacity-40">{{ __('Previous') }}</button>
            <span class="px-2">{{ __('Page :findings of :findings2', ['findings' => $findings->currentPage(), 'findings2' => $findings->lastPage()]) }}</span>
            <button type="button" wire:click="nextPage" @disabled(! $findings->hasMorePages()) class="h-7 rounded-md border border-line px-2.5 text-[12.5px] text-fg hover:bg-surface-2 disabled:opacity-40">{{ __('Next') }}</button>
        </span>
    @endif
</div>
