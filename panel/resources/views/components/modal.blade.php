@props(['title', 'show', 'size' => 'max-w-lg', 'close' => null])
{{-- 小型对话框，绑定到 Livewire 的布尔属性（$show），或绑定到 $wire
     上的表达式，并通过 $close 语句将其隐藏。 --}}
@php $close ??= '$wire.'.$show.' = false'; @endphp
<div x-data x-show="$wire.{!! $show !!}" x-cloak @keydown.escape.window="if ($wire.{!! $show !!}) {{ $close }}"
     class="fixed inset-0 z-50 grid place-items-center bg-black/40 p-4">
    <div {{ $attributes->class(['w-full rounded-xl border border-line bg-surface shadow-xl', $size]) }}
         role="dialog" aria-modal="true" aria-label="{{ $title }}" @click.outside="if ($wire.{!! $show !!}) {{ $close }}">
        {{ $slot }}
    </div>
</div>
