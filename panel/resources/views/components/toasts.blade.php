{{--
    通知。Livewire 组件会派发浏览器事件：
        $this->dispatch('toast', message: '...', source: $this->getId(), undo: ['method' => 'undoX', 'args' => [1]]);
    撤销按钮会在发送该通知的组件上调用对应方法。通过会话闪现的通知
    （session('toast')）会在页面加载时显示：一条消息，或在重新加载后
    提供撤销用的 ['message' => ..., 'undo' => ['name' => 组件名,
    'method' => ..., 'args' => [...]]]。
--}}
<div
    x-data="{
        toasts: [],
        add(t) {
            const id = Date.now() + Math.random();
            this.toasts.push({ id, ...t });
            setTimeout(() => this.remove(id), t.undo ? 8000 : 4000);
        },
        remove(id) { this.toasts = this.toasts.filter(t => t.id !== id); },
        undo(t) {
            this.remove(t.id);
            const c = t.component ? window.Livewire?.find(t.component) : window.Livewire?.all().find(x => x.name === t.undo.name)?.$wire;
            if (c) c.$call(t.undo.method, ...(t.undo.args ?? []));
        },
    }"
    x-init="@if (session('toast')) add(@js(is_array(session('toast')) ? session('toast') : ['message' => session('toast')])) @endif"
    @toast.window="add({ ...$event.detail, component: $event.detail.source ?? $event.target.closest('[wire\\:id]')?.getAttribute('wire:id') })"
    class="pointer-events-none fixed inset-x-0 bottom-4 z-[60] flex flex-col items-center gap-2 px-4"
    aria-live="polite"
>
    <template x-for="t in toasts" :key="t.id">
        <div class="pointer-events-auto flex max-w-md items-center gap-3 rounded-lg bg-fg px-4 py-2.5 text-[13.5px] text-bg shadow-lg">
            <span x-text="t.message"></span>
            <button type="button" x-show="t.undo" @click="undo(t)" class="ml-2 shrink-0 font-medium whitespace-nowrap text-accent-soft hover:underline">{{ __('Undo') }}</button>
        </div>
    </template>
</div>
