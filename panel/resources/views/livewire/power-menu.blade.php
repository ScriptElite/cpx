{{-- 右上角快捷操作：重启面板 / 重启服务器。仅完整管理员在布局中渲染本组件。 --}}
<div
    class="relative"
    x-data="{ open: false, restarting: '' }"
    @click.outside="open = false"
    @keydown.escape.window="open = false"
    @panel-restarting.window="restarting = 'panel'; setTimeout(() => location.reload(), 7000)"
    @server-restarting.window="restarting = 'server'"
>
    <button type="button" @click="open = !open" :aria-expanded="open" aria-label="{{ __('Power') }}" title="{{ __('Power') }}"
        class="rounded-md p-2 text-muted hover:bg-surface-2 hover:text-fg">
        <x-icon name="power" class="size-[18px]" />
    </button>

    <div x-show="open" x-transition x-cloak
        class="absolute right-0 z-50 mt-1.5 w-48 overflow-hidden rounded-lg border border-line bg-surface shadow-lg">
        <button type="button"
            wire:click="restartPanel"
            wire:confirm="{{ __('Restart the panel? This page will reload shortly.') }}"
            class="flex w-full items-center gap-2.5 px-3 py-2 text-left text-[13px] hover:bg-surface-2">
            <x-icon name="refresh-cw" class="size-4 shrink-0" />{{ __('Restart panel') }}
        </button>
        <button type="button"
            wire:click="restartServer"
            wire:confirm="{{ __('Restart the server? All sites and services will be briefly unavailable.') }}"
            class="flex w-full items-center gap-2.5 border-t border-line px-3 py-2 text-left text-[13px] text-crit hover:bg-surface-2">
            <x-icon name="rotate-cw" class="size-4 shrink-0" />{{ __('Restart server') }}
        </button>
    </div>

    {{-- 重启提示遮罩 --}}
    <div x-show="restarting !== ''" x-cloak class="fixed inset-0 z-[100] grid place-items-center bg-black/50">
        <div class="rounded-lg border border-line bg-surface px-6 py-5 text-center shadow-xl">
            <x-icon name="loader-circle" class="mx-auto size-6 animate-spin text-accent" />
            <p class="mt-2 text-[14px] font-medium"
               x-text="restarting === 'panel' ? '{{ __('The panel is restarting…') }}' : '{{ __('The server is restarting…') }}'"></p>
        </div>
    </div>
</div>
