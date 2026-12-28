{{-- 在安装确认中：将要安装的版本及其来源；对于数据库服务器，则为 Cpx 提供选择的版本。 --}}
@php($candidate = $confirm['candidate'] ?? null)
@if ($candidate !== null && ($candidate['choices'] ?? []) !== [])
    <fieldset class="mt-3">
        <legend class="mb-2 text-[13px] font-medium">{{ __('Version to install') }}</legend>
        <div class="grid gap-2">
            @foreach ($candidate['choices'] as $c)
                <label class="flex cursor-pointer gap-3 rounded-lg border p-3 {{ $installVersion === $c['major'] ? 'border-accent bg-accent-soft' : 'border-line hover:bg-surface-2' }}">
                    <input type="radio" wire:model.live="installVersion" value="{{ $c['major'] }}" class="mt-0.5 size-4 accent-accent">
                    <span class="min-w-0">
                        <span class="block font-medium">{{ $c['name'] }}@if ($c['default'])<span class="ml-1.5 rounded bg-surface-2 px-1.5 py-0.5 text-2xs font-normal text-muted">{{ __('default') }}</span>@endif</span>
                        <span class="mt-0.5 block text-[12.5px] text-muted">
                            @if ($c['version'])
                                <span class="font-mono break-words">{{ $c['version'] }}</span>
                            @else
                                {{ __('Package version not known yet; "Check for updates" finds out.') }}
                            @endif
                            @if ($c['source'])
                                · {{ $c['source'] }}
                            @endif
                        </span>
                    </span>
                </label>
            @endforeach
        </div>
    </fieldset>
@elseif ($candidate !== null)
    <dl class="mt-3 grid grid-cols-[auto_1fr] gap-x-4 gap-y-1 rounded-lg border border-line bg-surface-2/60 px-3 py-2.5 text-[13px]">
        <dt class="text-muted">{{ __('Version to install') }}</dt>
        @if ($candidate['version'])
            <dd class="min-w-0 font-mono break-words">{{ $candidate['version'] }}</dd>
        @else
            <dd class="min-w-0 text-muted">{{ __('Not known yet; "Check for updates" finds out.') }}</dd>
        @endif
        @if ($candidate['source'])
            <dt class="text-muted">{{ __('Source') }}</dt>
            <dd class="min-w-0 break-words">{{ $candidate['source'] }}</dd>
        @endif
    </dl>
@endif
