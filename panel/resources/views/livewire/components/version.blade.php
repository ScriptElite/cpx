{{-- 组件的版本单元格：已安装版本及其更新，或安装后将获得的版本（数据库服务器则为可选版本中的默认值）。 --}}
@php($others = array_values(array_filter($r['choices'] ?? [], fn ($c) => ! $c['default'])))
@if ($r['installed'])
    {{ $r['version'] ?: '—' }}
    @if ($r['latest'])
        <span class="block text-2xs text-warn">→ {{ $r['latest'] }}</span>
    @endif
    @if ($r['kept'] ?? null)
        <span class="block font-sans text-2xs">{{ $r['kept']['until'] ? __(':name kept until :date', ['name' => $r['kept']['name'], 'date' => \App\Support\When::date(\Illuminate\Support\Carbon::parse($r['kept']['until']))]) : __(':name kept', ['name' => $r['kept']['name']]) }}</span>
    @elseif ($r['upgrade'] ?? null)
        <span class="block font-sans text-2xs">{{ __('Can be upgraded to :name', ['name' => $r['upgrade']['name']]) }}</span>
    @endif
@elseif ($r['candidate'] ?? null)
    {{ $r['candidate'] }}
    <span class="block font-sans text-2xs">{{ $r['source'] ? __('to be installed · :source', ['source' => $r['source']]) : __('to be installed') }}</span>
    @if ($others !== [])
        <span class="block font-sans text-2xs">{{ __(':versions can be chosen when installing', ['versions' => implode(', ', array_column($others, 'major'))]) }}</span>
    @endif
@elseif (($r['choices'] ?? []) !== [])
    {{ implode(' · ', array_column($r['choices'], 'major')) }}
    <span class="block font-sans text-2xs">{{ __('versions offered') }}</span>
@else
    —
@endif
