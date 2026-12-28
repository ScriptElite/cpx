{{-- 在 Ubuntu 软件包升级或重启确认中：软件包数量、安全更新数量以及之后会检查哪些 Cpx 组件。 --}}
@php($packages = $confirm['packages'] ?? null)
@if ($packages !== null && isset($packages['count']))
    <dl class="mt-3 grid grid-cols-[auto_1fr] gap-x-4 gap-y-1.5 rounded-lg border border-line bg-surface-2/60 px-3 py-2.5 text-[13px]">
        <dt class="text-muted">{{ __('To update') }}</dt>
        <dd>
            {{ trans_choice(':count package|:count packages', $packages['count']) }}@if ($packages['security']) · <span class="text-warn">{{ trans_choice(':count security update|:count security updates', $packages['security']) }}</span>@endif
            @if ($packages['new']) · {{ trans_choice(':count new package comes along|:count new packages come along', $packages['new']) }}@endif
        </dd>
        @if ($packages['list'] !== [] && count($packages['list']) <= 12)
            <dt class="text-muted">{{ __('Selected') }}</dt>
            <dd class="font-mono text-[12.5px] break-words">{{ implode(', ', $packages['list']) }}</dd>
        @endif
        @if ($packages['components'] !== [])
            <dt class="text-muted">{{ __('Checked afterwards') }}</dt>
            <dd>{{ implode(', ', $packages['components']) }}</dd>
        @endif
    </dl>
@elseif ($packages !== null && ($packages['reboot'] ?? []) !== [])
    <p class="mt-3 rounded-lg border border-line bg-surface-2/60 px-3 py-2.5 text-[13px]">
        <span class="text-muted">{{ __('Packages that asked for the restart:') }}</span>
        <span class="font-mono text-[12.5px] break-words">{{ implode(', ', $packages['reboot']) }}</span>
    </p>
@endif
