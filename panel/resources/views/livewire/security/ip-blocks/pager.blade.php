{{-- “1–25 / 47”及列表下方的翻页按钮（$rows 为其分页器）。 --}}
@if ($rows->total() > 0)
    <p class="num flex items-center gap-2 text-[13px] whitespace-nowrap">
        <span class="mr-1">{{ $rows->firstItem() }}–{{ $rows->lastItem() }} / {{ \App\Support\Num::format($rows->total()) }}</span>
        @if ($rows->hasPages())
            <button type="button" wire:click="previousPage" @disabled($rows->onFirstPage()) class="h-7 rounded-md border border-line px-2.5 text-[12.5px] text-fg hover:bg-surface-2 disabled:opacity-40">{{ __('Previous') }}</button>
            <button type="button" wire:click="nextPage" @disabled(! $rows->hasMorePages()) class="h-7 rounded-md border border-line px-2.5 text-[12.5px] text-fg hover:bg-surface-2 disabled:opacity-40">{{ __('Next') }}</button>
        @endif
    </p>
@endif
