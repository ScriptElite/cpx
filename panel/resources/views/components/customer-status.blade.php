@props(['customer'])
{{-- 启用、已暂停、磁盘已满、邀请待处理，或已删除客户的彻底移除时间。 --}}
@php
    [$tone, $label] = match (true) {
        $customer->trashed() => ['crit', __('Will be deleted around :time', ['time' => \App\Support\When::time($customer->deleted_at->addSeconds(\App\Services\Customers\Customers::UNDO_SECONDS))])],
        $customer->suspended_at !== null => ['warn', __('Suspended')],
        $customer->disk_full_at !== null => ['crit', __('Disk full')],
        (bool) $customer->user?->isInvited() => ['info', __('Invitation pending')],
        default => ['ok', __('Active')],
    };
@endphp
<span {{ $attributes->class(['inline-flex items-center gap-1.5 whitespace-nowrap rounded-full px-2 py-0.5 text-2xs font-medium', [
    'ok' => 'bg-ok-soft text-ok', 'warn' => 'bg-warn-soft text-warn', 'crit' => 'bg-crit-soft text-crit', 'info' => 'bg-info-soft text-info',
][$tone]]) }} @if ($customer->suspend_reason) title="{{ $customer->suspend_reason }}" @endif>
    <i class="size-1.5 rounded-full {{ ['ok' => 'bg-ok', 'warn' => 'bg-warn', 'crit' => 'bg-crit', 'info' => 'bg-info'][$tone] }}"></i>{{ $label }}
</span>
