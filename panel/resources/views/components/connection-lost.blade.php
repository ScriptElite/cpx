{{--
    当 Livewire 请求无法到达面板时显示（例如网络中断，或浏览器因证书
    问题拒绝了连接），以避免按钮一直等待。一旦请求再次成功，它会自行
    消失。当会话的安全令牌过期且自动重新加载未能修复时，同一横幅也会
    告知访客，使页面保持可用并可由其手动刷新。
--}}
<div
    x-data="{ lost: false, expired: false }"
    @cpx-connection.window="lost = ! $event.detail.ok"
    @cpx-session-expired.window="expired = true"
    x-show="lost || expired"
    x-cloak
    role="alert"
    class="fixed inset-x-0 top-0 z-[70] flex flex-wrap items-center justify-center gap-x-4 gap-y-1 border-b border-crit/30 bg-crit-soft px-4 py-2.5 text-[13.5px]"
>
    <template x-if="expired">
        <span class="flex items-center gap-2"><x-icon name="triangle-alert" class="size-4 shrink-0 text-crit" />{{ __('The session expired. Save your work, then reload the page and try again.') }}</span>
    </template>
    <template x-if="lost && !expired">
        <span class="flex items-center gap-2"><x-icon name="triangle-alert" class="size-4 shrink-0 text-crit" />{{ __('The panel could not be reached; your last action may not have been sent. Reload the page and try again.') }}</span>
    </template>
    <button type="button" @click="location.reload()" class="font-medium text-accent hover:underline">{{ __('Reload the page') }}</button>
</div>
