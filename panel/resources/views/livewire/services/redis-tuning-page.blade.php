<div class="space-y-6">
    <div>
        <nav class="flex flex-wrap items-center gap-1.5 text-[13px] text-muted" aria-label="{{ __('Location') }}">
            <a href="{{ route('services.index') }}" wire:navigate class="hover:text-accent">{{ __('Services') }}</a>
            <x-icon name="chevron-right" class="size-3.5" />
            <a href="{{ route('services.index', ['tab' => 'optimization']) }}" wire:navigate class="hover:text-accent">{{ __('Optimization') }}</a>
            <x-icon name="chevron-right" class="size-3.5" />
            <span class="text-fg">{{ __('Redis (site caches)') }}</span>
        </nav>
        <h1 class="mt-2 text-[22px] font-semibold tracking-tight">{{ __('Redis (site caches)') }}</h1>
        <p class="mt-1 text-[13px] text-muted">{{ $apps->isEmpty() ? __('No Laravel application uses Redis.') : __('Laravel applications with their own Redis: :sites', ['sites' => $apps->map(fn ($a) => $a->site?->domain)->filter()->join(', ')]) }}</p>
    </div>

    <section class="min-w-0 rounded-xl border border-line bg-surface">
        <livewire:services.database-tuning :unit="$unit" key="tuning-redis-sites" />
    </section>
</div>
