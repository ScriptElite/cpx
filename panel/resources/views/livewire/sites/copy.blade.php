@php
    use App\Models\SiteCopy;
    use App\Support\Badge;
    $btn = 'flex h-9 items-center gap-2 rounded-md border border-line bg-surface px-3.5 text-[13.5px] font-medium hover:bg-surface-2 disabled:opacity-40';
    $primary = 'flex h-9 items-center gap-2 rounded-md bg-accent px-3.5 text-[13.5px] font-medium text-accent-fg hover:brightness-110 disabled:opacity-40';
    $state = fn (SiteCopy $r) => match ($r->status) {
        'queued' => new Badge(__('Queued'), 'info', true),
        'running' => new Badge(__('Running'), 'info', true),
        'succeeded' => new Badge(__('Finished'), 'ok'),
        'undone' => $r->restore?->isRunning() ? new Badge(__('Undoing'), 'info', true) : new Badge(__('Undone'), 'muted'),
        default => new Badge(__('Failed'), 'crit'),
    };
    $note = fn (array $n) => match ($n['code'] ?? '') {
        'db_not_in_config' => __('The name of the :subject database was not found in any settings file; enter the copy\'s database in the application\'s settings yourself.', ['subject' => $n['subject']]),
        'config_cache' => __('Laravel\'s cached configuration was removed (:subject); the application reads its settings from .env.', ['subject' => $n['subject'] === '.' ? __('site folder') : $n['subject']]),
        'links' => __(':subject symbolic links were pointed at the new site.', ['subject' => $n['subject']]),
        'changed_while_reading' => __('Some files changed while they were being copied; copy again if needed.'),
        default => $n['code'] ?? '',
    };
    $row = 'grid items-start gap-2 py-4 sm:grid-cols-[220px_1fr] sm:gap-6';
@endphp
<div class="space-y-6">
    @if ($busy)
        <div wire:poll.3s hidden></div>
    @endif
    <div>
        <x-site-header :site="$site" active="files" :tool="__('Copy site')" />
        <h1 class="mt-6 text-[18px] font-semibold tracking-tight">{{ __('Copy site') }}</h1>
        <p class="mt-1 max-w-3xl text-[13px] text-muted">
            @if ($isCopy)
                <x-t text="This site is a copy of :source. Try your changes here; publish them to the live site when they are ready."><x-slot:source><a href="{{ route('sites.show', $source) }}" wire:navigate class="font-mono text-fg hover:text-accent">{{ $source->domain }}</a></x-slot:source></x-t>
            @else
                {{ __('Copy the site\'s files and databases to an address of their own. Try plugins, updates and design changes there, and publish them to the live site when they are ready.') }}
            @endif
        </p>
    </div>

    <section class="min-w-0 rounded-xl border border-line bg-surface">
        @if ($isCopy)
            <div class="divide-y divide-line px-5 text-[13.5px]">
                <div class="{{ $row }}">
                    <div>
                        <p class="font-medium">{{ __('Refresh from source') }}</p>
                        <p class="mt-0.5 text-2xs text-muted">{{ __('From the live site to this copy') }}</p>
                    </div>
                    <div class="space-y-2">
                        <p class="text-[13px] text-muted"><x-t text="This copy's files and databases are replaced with :source as it is now. Changes you made on the copy are lost."><x-slot:source><span class="font-mono text-fg">{{ $source->domain }}</span></x-slot:source></x-t></p>
                        @if ($refreshRefusal)
                            <p class="text-[13px] text-warn">{{ $refreshRefusal }}</p>
                        @endif
                        <button type="button" wire:click="openRun('refresh')" @disabled($refreshRefusal) class="{{ $btn }}"><x-icon name="refresh-cw" />{{ __('Refresh from source') }}</button>
                    </div>
                </div>
                <div class="{{ $row }}">
                    <div>
                        <p class="font-medium">{{ __('Publish to the live site') }}</p>
                        <p class="mt-0.5 text-2xs text-muted">{{ __('From this copy to the live site') }}</p>
                    </div>
                    <div class="space-y-2">
                        <p class="text-[13px] text-muted"><x-t text="The files and databases of :source are replaced with this copy. The live site is backed up first; you can undo it with one click within :days days."><x-slot:source><span class="font-mono text-fg">{{ $source->domain }}</span></x-slot:source><x-slot:days>{{ $safetyDays }}</x-slot:days></x-t></p>
                        @if ($publishRefusal)
                            <p class="text-[13px] text-warn">{{ $publishRefusal }}</p>
                        @endif
                        <button type="button" wire:click="openRun('publish')" @disabled($publishRefusal) class="{{ $btn }}"><x-icon name="upload" />{{ __('Publish to the live site') }}</button>
                    </div>
                </div>
                <div class="{{ $row }}">
                    <div>
                        <p class="font-medium">{{ __('Search engines') }}</p>
                        <p class="mt-0.5 text-2xs text-muted">{{ __('Keeps the copy out of Google') }}</p>
                    </div>
                    <label class="flex items-start gap-2.5">
                        <input type="checkbox" wire:model="noindex" wire:change="saveNoindex" class="mt-0.5 size-4 accent-accent">
                        <span>{{ __('Hide from search engines') }}
                            <span class="block text-[12.5px] text-muted">{{ __('Every response gets X-Robots-Tag: noindex, and WordPress\'s "Discourage search engines" setting is turned on. Publishing to the live site keeps the live site\'s own setting.') }}</span>
                        </span>
                    </label>
                </div>
                @if ($hasWordPress)
                    @include('livewire.sites.partials.copy-staging', ['row' => $row, 'live' => true])
                @endif
            </div>
        @else
            <form wire:submit="create" class="divide-y divide-line px-5 text-[13.5px]">
                <div class="{{ $row }}">
                    <label for="copy-domain">
                        <span class="block font-medium">{{ __('Address of the copy') }}</span>
                        <span class="mt-0.5 block text-2xs text-muted">{{ __('Opens as a site of its own') }}</span>
                    </label>
                    <div>
                        <input id="copy-domain" wire:model="domain" autocomplete="off" spellcheck="false" class="h-9 w-full max-w-md rounded-md border bg-surface px-3 font-mono text-[13px] outline-none focus:border-accent {{ $errors->has('domain') ? 'border-crit' : 'border-line' }}">
                        @error('domain')
                            <p class="mt-1.5 text-[13px] text-crit">{{ $message }}</p>
                        @else
                            <p class="mt-1.5 text-2xs text-muted">
                                @if ($ip)
                                    <x-t text="If the domain's DNS is on this server the record is added for you. If it is elsewhere, add an A record for this name pointing to :ip; the SSL certificate is issued once the record has spread."><x-slot:ip><span class="font-mono">{{ $ip }}</span></x-slot:ip></x-t>
                                @else
                                    {{ __('If the domain\'s DNS is on this server the record is added for you; if it is elsewhere, add an A record for this name pointing to the server.') }}
                                @endif
                            </p>
                        @enderror
                    </div>
                </div>
                <div class="{{ $row }}">
                    <div>
                        <p class="font-medium">{{ __('What is copied') }}</p>
                        <p class="mt-0.5 text-2xs text-muted">{{ __('Same system user and PHP version') }}</p>
                    </div>
                    <div class="space-y-2.5">
                        <label class="flex items-start gap-2.5 opacity-80">
                            <input type="checkbox" checked disabled class="mt-0.5 size-4 accent-accent">
                            <span>{{ __('Files') }}<span class="block text-[12.5px] text-muted">{{ __('The whole site folder except logs. Addresses and database names in settings files are adjusted to the copy.') }}</span></span>
                        </label>
                        <label @class(['flex items-start gap-2.5', 'opacity-50' => $databases->isEmpty()])>
                            <input type="checkbox" wire:model="withDatabases" @disabled($databases->isEmpty()) class="mt-0.5 size-4 accent-accent">
                            <span>{{ __('Databases') }}
                                <span class="block text-[12.5px] text-muted">
                                    @if ($databases->isEmpty())
                                        {{ __('This site has no databases.') }}
                                    @else
                                        {{ __('Each is copied into a new database with a _copy suffix; the same database users get the same access:') }}
                                        <span class="font-mono text-fg">{{ $databases->pluck('name')->map(fn ($n) => $n.' → '.$n.'_copy')->join(', ') }}</span>
                                    @endif
                                </span>
                            </span>
                        </label>
                        <p class="text-2xs text-muted">{{ __('Mail, scheduled tasks, FTP accounts and queue workers are not copied.') }}</p>
                    </div>
                </div>
                @if ($hasWordPress)
                    @include('livewire.sites.partials.copy-staging', ['row' => $row, 'live' => false])
                @endif
                <div class="{{ $row }}">
                    <div>
                        <p class="font-medium">{{ __('Search engines') }}</p>
                        <p class="mt-0.5 text-2xs text-muted">{{ __('Keeps the copy out of Google') }}</p>
                    </div>
                    <label class="flex items-start gap-2.5">
                        <input type="checkbox" wire:model="noindex" class="mt-0.5 size-4 accent-accent">
                        <span>{{ __('Hide from search engines') }}<span class="block text-[12.5px] text-muted">{{ __('Recommended: the copy has the same content as the live site.') }}</span></span>
                    </label>
                </div>
                <div class="flex flex-wrap items-center gap-3 py-4 sm:pl-[244px]">
                    <button type="submit" wire:loading.attr="disabled" @disabled($createRefusal) class="{{ $primary }}">
                        <x-icon name="copy" />
                        <span wire:loading.remove wire:target="create">{{ __('Create the copy') }}</span>
                        <span wire:loading wire:target="create">{{ __('Preparing…') }}</span>
                    </button>
                    @if ($createRefusal)
                        <p class="text-[13px] text-warn">{{ $createRefusal }}</p>
                    @endif
                </div>
            </form>
        @endif

        @if (! $isCopy && $copies->isNotEmpty())
            <div class="border-t border-line">
                <p class="px-5 pt-3 text-2xs font-medium tracking-[.06em] text-muted uppercase">{{ __('Copies') }}</p>
                <ul class="divide-y divide-line px-5 pb-2 text-[13px]">
                    @foreach ($copies as $c)
                        <li wire:key="copy-{{ $c->id }}" class="flex items-center gap-3 py-2">
                            <a href="{{ route('sites.copy', $c) }}" wire:navigate class="min-w-0 truncate font-mono hover:text-accent">{{ $c->domain }}</a>
                            <x-status-badge :status="$c->status" class="shrink-0" />
                            <span class="ml-auto shrink-0 text-2xs text-muted">{{ __('Created: :when', ['when' => \App\Support\When::withTime($c->created_at)]) }}</span>
                            <a href="{{ route('sites.copy', $c) }}" wire:navigate class="shrink-0 text-accent hover:underline">{{ __('Refresh or publish') }}</a>
                        </li>
                    @endforeach
                </ul>
            </div>
        @endif

        @if ($shown)
            <div class="space-y-3 border-t border-line p-5 text-[13.5px]">
                <div class="flex flex-wrap items-center gap-2 text-[13px]">
                    <span class="font-medium">{{ $shown->label() }}</span>
                    <span class="font-mono text-muted">{{ $shown->domain }}</span>
                    <x-status-badge :status="$state($shown)" />
                </div>
                @if ($shown->error)
                    <p class="rounded-lg bg-crit-soft px-3 py-2 text-[13px] text-crit">{{ $shown->error }}</p>
                @endif
                @foreach ($shown->notes ?? [] as $n)
                    <p class="flex gap-2 text-[13px] text-warn"><x-icon name="info" class="mt-0.5 shrink-0" />{{ $note($n) }}</p>
                @endforeach
                <x-run-log :run="$shown->run" class="h-64" />
            </div>
        @endif

        @if ($runs->isNotEmpty())
            <div class="border-t border-line">
                <p class="px-5 pt-3 text-2xs font-medium tracking-[.06em] text-muted uppercase">{{ __('Recent operations') }}</p>
                <ul class="divide-y divide-line px-5 pb-2 text-[13px]">
                    @foreach ($runs as $r)
                        <li wire:key="run-{{ $r->id }}" class="flex flex-wrap items-center gap-x-3 gap-y-1 py-2">
                            <button type="button" wire:click="show({{ $r->id }})" class="min-w-0 truncate text-left {{ $shown?->id === $r->id ? 'text-accent' : 'hover:text-accent' }}">{{ $r->label() }} <span class="font-mono text-muted">{{ $r->domain }}</span></button>
                            <span class="ml-auto shrink-0 text-2xs text-muted">{{ \App\Support\When::withTime($r->created_at) }}</span>
                            @if ($undoable($r))
                                <button type="button" wire:click="undo({{ $r->id }})" wire:confirm="{{ __('Restore the live site from the backup taken before this publish?') }}" class="shrink-0 text-accent hover:underline">{{ __('Undo') }}</button>
                            @endif
                            <x-status-badge :status="$state($r)" class="shrink-0" />
                        </li>
                    @endforeach
                </ul>
            </div>
        @endif
    </section>

    @if ($isCopy)
        <x-modal :title="$confirming === 'publish' ? __('Publish to the live site') : __('Refresh from source')" show="confirming" close="$wire.confirming = null">
            <form wire:submit="start">
                <h2 class="flex h-12 items-center border-b border-line px-5 text-[14.5px] font-semibold">{{ $confirming === 'publish' ? __('Publish to the live site') : __('Refresh from source') }}</h2>
                <div class="space-y-4 p-5 text-[13.5px]">
                    <p>
                        @if ($confirming === 'publish')
                            <x-t text="The content of :from is written onto :to."><x-slot:from><span class="font-mono">{{ $site->domain }}</span></x-slot:from><x-slot:to><span class="font-mono font-semibold">{{ $source->domain }}</span></x-slot:to></x-t>
                        @else
                            <x-t text="The content of :from is written onto this copy (:to)."><x-slot:from><span class="font-mono">{{ $source->domain }}</span></x-slot:from><x-slot:to><span class="font-mono font-semibold">{{ $site->domain }}</span></x-slot:to></x-t>
                        @endif
                    </p>
                    <div class="space-y-2.5">
                        <label class="flex items-start gap-2.5">
                            <input type="checkbox" wire:model="parts" value="files" class="mt-0.5 size-4 accent-accent">
                            <span>{{ __('Files') }}<span class="block text-[12.5px] text-muted">{{ __('The whole folder is replaced; logs stay.') }}</span></span>
                        </label>
                        <label class="flex items-start gap-2.5">
                            <input type="checkbox" wire:model="parts" value="databases" class="mt-0.5 size-4 accent-accent">
                            <span>{{ __('Databases') }}<span class="block text-[12.5px] text-muted">{{ $confirming === 'publish' ? __('The live databases are replaced with the copy\'s; orders and comments that came in meanwhile are lost.') : __('The copy\'s databases are replaced with the live site\'s.') }}</span></span>
                        </label>
                        @error('parts')<p class="text-[13px] text-crit">{{ $message }}</p>@enderror
                    </div>
                    @if ($confirming === 'publish')
                        <p class="flex gap-2 rounded-lg bg-warn-soft p-3 text-[13px]">
                            <x-icon name="archive-restore" class="mt-0.5 shrink-0 text-warn" />
                            <span>{{ __('The live site is backed up first. If something goes wrong it is put back by itself; if you change your mind later, Undo takes it back within :days days.', ['days' => $safetyDays]) }}</span>
                        </p>
                    @endif
                </div>
                <div class="flex justify-end gap-2 border-t border-line px-5 py-3">
                    <button type="button" wire:click="$set('confirming', null)" class="h-9 rounded-md border border-line px-3.5 text-[13.5px] hover:bg-surface-2">{{ __('Cancel') }}</button>
                    <button type="submit" wire:loading.attr="disabled" class="{{ $primary }}">{{ $confirming === 'publish' ? __('Publish to the live site') : __('Refresh from source') }}</button>
                </div>
            </form>
        </x-modal>
    @endif
</div>
