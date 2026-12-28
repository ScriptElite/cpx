{{-- 在升级确认中：从哪个版本到哪个版本、客户会注意到什么以及哪些内容会被保留。 --}}
@php($upgrade = $confirm['upgrade'] ?? null)
@if ($upgrade !== null)
    <dl class="mt-3 grid grid-cols-[auto_1fr] gap-x-4 gap-y-1.5 rounded-lg border border-line bg-surface-2/60 px-3 py-2.5 text-[13px]">
        <dt class="text-muted">{{ __('Current version') }}</dt>
        <dd class="min-w-0">{{ $upgrade['from'] }}</dd>
        <dt class="text-muted">{{ __('New version') }}</dt>
        <dd class="min-w-0 font-medium">{{ $upgrade['to'] }}</dd>
        <dt class="text-muted">{{ __('Databases') }}</dt>
        <dd class="min-w-0">{{ $upgrade['databases'] ? __(':n databases will be backed up and checked', ['n' => $upgrade['databases']]) : __('No databases yet') }}</dd>
        <dt class="text-muted">{{ __('Downtime') }}</dt>
        <dd class="min-w-0">{{ $upgrade['downtime'] }}</dd>
        <dt class="text-muted">{{ __('Old version') }}</dt>
        <dd class="min-w-0">{{ $upgrade['kept'] }}</dd>
    </dl>
    <p class="mt-3 text-2xs text-muted">{{ __('Customers see on their database pages that an upgrade is running. Start it at an hour with little site traffic.') }}</p>
@endif
