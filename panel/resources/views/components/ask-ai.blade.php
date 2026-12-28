@props(['question', 'label' => null, 'before' => ''])
{{-- 把问题交给 AI：以 $question 开启新对话并打开抽屉。 --}}
@if (auth()->user()?->is_admin && ! auth()->user()->isReadOnly())
    <button type="button" x-data x-on:click="{{ $before }} Livewire.dispatch('ai-ask', { text: @js($question) })"
            {{ $attributes->class('flex h-8 shrink-0 items-center gap-1.5 rounded-md bg-accent-soft px-2.5 text-[13px] font-medium text-accent hover:bg-accent/15') }}>
        <x-icon name="sparkles" class="size-3.5" />{{ $label ?? __("Ask AI about this") }}
    </button>
@endif
