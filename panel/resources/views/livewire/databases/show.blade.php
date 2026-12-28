@php
    use App\Models\DatabaseUser;
    use App\Services\Databases\Databases;
    use App\Support\Bytes;
    $field = 'h-9 w-full rounded-md border bg-surface px-3 text-[13px] outline-none focus:border-accent';
    $deleted = $database->trashed();
    $port = $database->server === 'postgresql' ? 5432 : 3306;
    $row = 'grid gap-1 px-5 py-3 sm:grid-cols-[11rem_minmax(0,1fr)] sm:gap-4';
@endphp
<div class="space-y-6">
    <div>
        <nav class="flex items-center gap-1.5 text-[13px] text-muted" aria-label="{{ __('Location') }}">
            <a href="{{ route('databases.index') }}" wire:navigate class="flex items-center gap-1 hover:text-accent"><x-icon name="arrow-left" class="size-3.5" />{{ __('Databases') }}</a>
            <x-icon name="chevron-right" class="size-3.5" />
            <span class="font-mono text-fg">{!! e($database->name) !!}</span>
        </nav>
        <div class="mt-2 flex flex-wrap items-center justify-between gap-x-4 gap-y-3">
            <div class="flex min-w-0 items-center gap-3">
                <h1 class="truncate font-mono text-[22px] font-semibold tracking-tight">{!! e($database->name) !!}</h1>
                <span class="rounded-md border border-line px-2 py-0.5 text-2xs text-muted">{{ $serverLabel }}</span>
            </div>
            @unless ($deleted)
                <div class="flex flex-wrap items-center gap-2">
                    @unless (auth()->user()->isReadOnly())
                        <a href="{{ route('databases.export', $database) }}" class="flex h-9 items-center gap-2 rounded-md border border-line bg-surface px-3.5 text-[13.5px] font-medium hover:bg-surface-2">
                            <x-icon name="download" />{{ __('Back up') }}
                        </a>
                        <button type="button" wire:click="openImport" class="flex h-9 items-center gap-2 rounded-md border border-line bg-surface px-3.5 text-[13.5px] font-medium hover:bg-surface-2">
                            <x-icon name="upload" />{{ __('Import') }}
                        </button>
                    @endunless
                    <a href="{{ route('databases.manager', $database) }}" target="_blank" rel="noopener" class="flex h-9 items-center gap-2 rounded-md border border-line bg-surface px-3.5 text-[13.5px] font-medium hover:bg-surface-2">
                        <x-icon name="external-link" />{{ $database->server === 'postgresql' ? __('Open in Adminer') : __('Open in phpMyAdmin') }}
                    </a>
                </div>
            @endunless
        </div>
    </div>

    @include('livewire.databases.server-state')

    @if ($deleted)
        <div class="relative flex flex-wrap items-center gap-3 overflow-hidden rounded-xl border border-line bg-surface py-3 pr-4 pl-5 text-[13.5px]">
            <span class="absolute inset-y-0 left-0 w-1 bg-info"></span>
            <x-icon name="loader-circle" class="animate-spin text-info" />
            <div class="min-w-0 flex-1">
                <p class="font-medium">{{ __('This database was deleted') }}</p>
                <p class="mt-0.5 text-[13px] text-muted">{{ $database->backup_on_delete
                    ? __('The users\' access was removed. The data is backed up and deleted from the server around :time.', ['time' => \App\Support\When::time($database->deleted_at->addSeconds(Databases::UNDO_SECONDS))])
                    : __('The users\' access was removed. The data is deleted from the server around :time.', ['time' => \App\Support\When::time($database->deleted_at->addSeconds(Databases::UNDO_SECONDS))]) }}</p>
            </div>
            <button type="button" wire:click="undoDelete" class="flex h-8 items-center gap-2 rounded-md border border-line bg-surface px-3 text-[13px] hover:bg-surface-2">
                <x-icon name="rotate-ccw" class="size-3.5" />{{ __('Undo') }}
            </button>
        </div>
    @endif

    <section class="rounded-xl border border-line bg-surface">
        <h2 class="flex h-12 items-center border-b border-line px-5 text-[14.5px] font-semibold">{{ __('General') }}</h2>
        <dl class="divide-y divide-line text-[13.5px]">
            <div class="{{ $row }}"><dt class="text-muted">{{ __('Server') }}</dt><dd>{{ $serverLabel }}</dd></div>
            <div class="{{ $row }}">
                <dt class="text-muted">{{ __('Site') }}</dt>
                <dd class="font-mono">
                    @if ($database->site)
                        <a href="{{ route('sites.show', $database->site) }}" wire:navigate class="hover:text-accent">{{ $database->site->domain }}</a>
                    @else
                        —
                    @endif
                </dd>
            </div>
            @if (auth()->user()->is_admin && $database->customer())
                <div class="{{ $row }}">
                    <dt class="text-muted">{{ __('Customer') }}</dt>
                    <dd><a href="{{ route('customers.show', $database->customer()) }}" wire:navigate class="hover:text-accent">{{ $database->customer()->displayName() }}</a></dd>
                </div>
            @endif
            <div class="{{ $row }}">
                <dt class="text-muted">{{ __('Size') }}</dt>
                <dd class="num">
                    @if ($database->measured_at)
                        {{ Bytes::format($database->size_bytes) }}@if ($database->tables !== null) {{ __('· :tables table|· :tables tables', ['tables' => $database->tables]) }} @endif
                        <span class="text-muted">{{ __('· measured :measured_at', ['measured_at' => $database->measured_at->diffForHumans()]) }}</span>
                    @else
                        <span class="text-muted">{{ __('Not measured yet (measured every half hour)') }}</span>
                    @endif
                </dd>
            </div>
            @if ($apps->isNotEmpty())
                <div class="{{ $row }}">
                    <dt class="text-muted">{{ __('Laravel application') }}</dt>
                    <dd class="font-mono">
                        @foreach ($apps as $app)
                            <a href="{{ route('laravel.show', $app) }}" wire:navigate class="mr-3 hover:text-accent">{{ $app->site?->domain }}</a>
                        @endforeach
                    </dd>
                </div>
            @endif
            <div class="{{ $row }}">
                <dt class="text-muted">{{ __('Link') }}</dt>
                <dd>
                    <span class="font-mono">127.0.0.1:{{ $port }}</span>
                    <span class="text-muted">· <x-t text="sites can also use :host"><x-slot:host><span class="font-mono">localhost</span></x-slot:host></x-t></span>
                </dd>
            </div>
        </dl>
    </section>

    @if ($database->server === 'postgresql' && ! $deleted)
        <section class="rounded-xl border border-line bg-surface">
            <h2 class="flex h-12 items-center border-b border-line px-5 text-[14.5px] font-semibold">{{ __('Extensions') }}</h2>
            @if ($extensions === null)
                <p class="px-5 py-4 text-[13px] text-muted">{{ $extensionsError ? __('The extensions could not be read: :reason', ['reason' => $extensionsError]) : __('The extensions appear here once the server is ready.') }}</p>
            @else
                <ul class="divide-y divide-line text-[13.5px]">
                    @foreach ($extensions as $x)
                        @php([$label, $about] = Databases::extensionInfo()[$x['name']] ?? [$x['name'], ''])
                        <li wire:key="x-{{ $x['name'] }}" class="flex flex-wrap items-center gap-x-4 gap-y-2 px-5 py-3">
                            <div class="min-w-0 flex-1">
                                <p class="flex flex-wrap items-center gap-2">
                                    <span class="font-mono font-medium">{{ $label }}</span>
                                    @if ($x['enabled'])
                                        <span class="inline-flex items-center gap-1.5 rounded-full bg-ok-soft px-2 py-0.5 text-2xs font-medium text-ok"><i class="size-1.5 rounded-full bg-ok"></i>{{ __('On') }}@if (! empty($x['version'])) · {{ $x['version'] }}@endif</span>
                                    @else
                                        <span class="inline-flex items-center gap-1.5 rounded-full bg-surface-2 px-2 py-0.5 text-2xs font-medium text-muted"><i class="size-1.5 rounded-full bg-muted"></i>{{ __('Off') }}</span>
                                    @endif
                                </p>
                                <p class="mt-0.5 text-[13px] text-muted">{{ $about }}</p>
                            </div>
                            @if ($x['enabled'])
                                <button type="button" wire:click="setExtension('{{ $x['name'] }}', false)" wire:loading.attr="disabled" wire:target="setExtension" class="h-8 rounded-md border border-line px-3 text-[13px] hover:bg-surface-2 disabled:opacity-40">{{ __('Turn off') }}</button>
                            @else
                                <button type="button" wire:click="setExtension('{{ $x['name'] }}', true)" wire:loading.attr="disabled" wire:target="setExtension" class="flex h-8 items-center gap-2 rounded-md border border-line px-3 text-[13px] font-medium hover:bg-surface-2 disabled:opacity-40">
                                    <x-icon name="loader-circle" class="size-3.5 animate-spin" wire:loading wire:target="setExtension" />{{ __('Turn on') }}
                                </button>
                            @endif
                        </li>
                    @endforeach
                </ul>
                <p class="border-t border-line px-5 py-3 text-[12.5px] text-muted">
                    <x-t text="With an extension on, the application need not run :sql; if it does, it is skipped because the extension is already there."><x-slot:sql><span class="font-mono">CREATE EXTENSION</span></x-slot:sql></x-t>
                </p>
            @endif
        </section>
    @endif

    <section class="min-w-0 rounded-xl border border-line bg-surface">
        <div class="flex flex-wrap items-center gap-2 border-b border-line px-5 py-3">
            <h2 class="mr-auto text-[14.5px] font-semibold">{{ __('Users') }}</h2>
            <button type="button" wire:click="openAdd" @disabled($deleted) class="flex h-9 items-center gap-2 rounded-md bg-accent px-3.5 text-[13.5px] font-medium text-accent-fg hover:brightness-110 disabled:opacity-40">
                <x-icon name="plus" />{{ __('Add user') }}
            </button>
        </div>
        <div class="relative overflow-x-auto">
            <table class="w-full min-w-[600px] text-[13.5px]">
                <thead>
                    <tr class="border-b border-line text-left text-2xs tracking-[.06em] text-muted uppercase">
                        <th class="py-2.5 pr-3 pl-5 font-medium">{{ __('User') }}</th>
                        <th class="px-3 py-2.5 font-medium">{{ __('Privileges') }}</th>
                        <th class="px-3 py-2.5 font-medium">{{ __('Link') }}</th>
                        <th class="py-2.5 pr-5 pl-3"></th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-line">
                    @forelse ($database->users as $u)
                        <tr wire:key="u-{{ $u->id }}">
                            <td class="py-3 pr-3 pl-5 font-mono text-[13px] font-medium">{{ $u->name }}</td>
                            <td class="px-3 py-2">
                                <select aria-label="{{ __(':name privileges', ['name' => $u->name]) }}" wire:change="setAccess({{ $u->id }}, $event.target.value)" @disabled($deleted) class="h-8 rounded-md border border-line bg-surface px-2 text-[13px] disabled:opacity-40">
                                    @foreach (DatabaseUser::ACCESS as $key => [$label])
                                        <option value="{{ $key }}" @selected($u->pivot->access === $key)>{{ $label }}</option>
                                    @endforeach
                                </select>
                            </td>
                            <td @class(['px-3 py-3 text-[12.5px]', 'font-mono' => $u->hosts !== [], 'text-muted' => $u->hosts === []])>{{ $u->hostsLabel() }}</td>
                            <td class="py-3 pr-5 pl-3 text-right whitespace-nowrap">
                                <button type="button" wire:click="openUser({{ $u->id }})" class="text-[13px] text-accent hover:underline">{{ __('Edit') }}</button>
                                <button type="button" wire:click="revoke({{ $u->id }})" @disabled($deleted) class="ml-3 text-[13px] text-muted hover:text-crit disabled:opacity-40">{{ __('Remove access') }}</button>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="4" class="px-5 py-10 text-center text-muted">{{ __('No user can connect to this database. Give it a user with "Add user".') }}</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>

    @unless ($deleted)
        <section class="flex flex-wrap items-center gap-3 rounded-xl border border-line bg-surface px-5 py-4 text-[13.5px]">
            <div class="min-w-0 flex-1">
                <p class="font-medium">{{ __('Delete database') }}</p>
                <p class="mt-0.5 text-[13px] text-muted">{{ __('Users lose access at once; the data is deleted after 10 minutes. You can undo it until then.') }}</p>
            </div>
            <button type="button" wire:click="openDelete" class="h-9 rounded-md border border-line px-3.5 text-[13.5px] font-medium text-crit hover:bg-crit-soft">{{ __('Delete') }}</button>
        </section>
    @endunless

    {{-- 添加用户 --}}
    <x-modal :title="__('Add user')" show="adding">
        <form wire:submit="add">
            <h2 class="flex h-12 items-center border-b border-line px-5 text-[14.5px] font-semibold">{{ __('Add user') }}</h2>
            <div class="space-y-4 p-5 text-[13.5px]">
                <div class="flex gap-4">
                    <label class="flex items-center gap-2"><input type="radio" wire:model.live="addMode" value="new" class="size-4 accent-accent">{{ __('New user') }}</label>
                    <label @class(['flex items-center gap-2', 'opacity-40' => $candidates->isEmpty()])><input type="radio" wire:model.live="addMode" value="existing" @disabled($candidates->isEmpty()) class="size-4 accent-accent">{{ __('Existing user') }}</label>
                </div>
                @if ($addMode === 'new')
                    <div>
                        <label for="a-name" class="mb-1.5 block">{{ __('Username') }}</label>
                        <div class="flex overflow-hidden rounded-md border focus-within:border-accent {{ $errors->has('newUserSuffix') ? 'border-crit' : 'border-line' }}">
                            <span class="grid place-items-center border-r border-line bg-surface-2 px-3 font-mono text-[13px] text-muted">{{ $prefix }}</span>
                            <input id="a-name" wire:model="newUserSuffix" required placeholder="{{ __('user') }}" autocomplete="off" spellcheck="false" class="h-9 min-w-0 flex-1 bg-surface px-3 font-mono text-[13px] outline-none">
                        </div>
                        @error('newUserSuffix') <p class="mt-1.5 text-[13px] text-crit">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <label for="a-pass" class="mb-1.5 block">{{ __('Password') }}</label>
                        <div class="flex gap-2">
                            <input id="a-pass" wire:model="newUserPassword" autocomplete="new-password" spellcheck="false" class="{{ $field }} min-w-0 flex-1 font-mono {{ $errors->has('newUserPassword') ? 'border-crit' : 'border-line' }}">
                            <button type="button" wire:click="newPassword('newUserPassword')" class="h-9 rounded-md border border-line px-3 text-[13px] hover:bg-surface-2">{{ __('Create new') }}</button>
                        </div>
                        @error('newUserPassword') <p class="mt-1.5 text-[13px] text-crit">{{ $message }}</p> @enderror
                    </div>
                @else
                    <div>
                        <label for="a-user" class="mb-1.5 block">{{ __('User') }}</label>
                        <select id="a-user" wire:model="existingUser" class="{{ $field }} border-line font-mono">
                            @foreach ($candidates as $c)
                                <option value="{{ $c->id }}">{{ $c->name }}</option>
                            @endforeach
                        </select>
                        @error('existingUser') <p class="mt-1.5 text-[13px] text-crit">{{ $message }}</p> @enderror
                    </div>
                @endif
                <div>
                    <label for="a-access" class="mb-1.5 block">{{ __('Privileges') }}</label>
                    <select id="a-access" wire:model="addAccess" class="{{ $field }} border-line">
                        @foreach (DatabaseUser::ACCESS as $key => [$label, $hint])
                            <option value="{{ $key }}">{{ $label }} — {{ $hint }}</option>
                        @endforeach
                    </select>
                </div>
            </div>
            <div class="flex justify-end gap-2 border-t border-line px-5 py-3">
                <button type="button" wire:click="$set('adding', false)" class="h-9 rounded-md border border-line px-3.5 text-[13.5px] hover:bg-surface-2">{{ __('Cancel') }}</button>
                <button type="submit" wire:loading.attr="disabled" wire:target="add" class="h-9 rounded-md bg-accent px-3.5 text-[13.5px] font-medium text-accent-fg hover:brightness-110 disabled:opacity-40">{{ __('Add') }}</button>
            </div>
        </form>
    </x-modal>

    {{-- 删除数据库 --}}
    <x-modal :title="__('Delete database')" show="deleting" size="max-w-md">
        <form wire:submit="delete" class="p-5 text-[13.5px]">
            <p class="font-semibold"><x-t text="Delete :name?"><x-slot:name><span class="font-mono">{!! e($database->name) !!}</span></x-slot:name></x-t></p>
            <p class="mt-1 text-[13px] text-muted">{{ __('All tables and data are deleted. The users stay but cannot reach this database. You can undo it within 10 minutes.') }}</p>
            <label class="mt-3 flex items-start gap-2 text-[13px]">
                <input type="checkbox" wire:model="backup" class="mt-0.5 size-4 accent-accent">
                <span>{{ __('Take a backup before deleting') }}<span class="block text-muted">{{ __('The compressed dump is kept on the server for 30 days.') }}</span></span>
            </label>
            <label for="confirmName" class="mt-4 block text-[13px]">{{ __('Type the database name to confirm') }}</label>
            <input id="confirmName" wire:model.live="confirmName" autocomplete="off" spellcheck="false" placeholder="{!! e($database->name) !!}"
                   class="mt-1.5 h-9 w-full rounded-md border border-line bg-surface px-3 font-mono text-[13px] outline-none focus:border-crit">
            @error('confirmName') <p class="mt-1.5 text-[13px] text-crit">{{ $message }}</p> @enderror
            <div class="mt-4 flex justify-end gap-2">
                <button type="button" wire:click="$set('deleting', false)" class="h-9 rounded-md border border-line px-3.5 text-[13.5px] hover:bg-surface-2">{{ __('Cancel') }}</button>
                <button type="submit" @disabled($confirmName !== $database->name) class="h-9 rounded-md bg-crit px-3.5 text-[13.5px] font-medium text-on-crit disabled:cursor-not-allowed disabled:opacity-40">{{ __('Delete database') }}</button>
            </div>
        </form>
    </x-modal>

    {{-- 导入转储 --}}
    <x-modal :title="__('Import a database dump')" show="importing" size="max-w-lg">
        <h2 class="flex h-12 items-center border-b border-line px-5 text-[14.5px] font-semibold">{{ __('Import a database dump') }}</h2>
        <div class="space-y-4 p-5 text-[13.5px]">
            <p class="text-[13px] text-muted">{{ __('The dump replaces the whole database: its tables and data are deleted and loaded from the file. Users keep their access.') }}</p>
            <div x-data="{
                    file: null, sent: 0, busy: false, error: '',
                    async send() {
                        if (! this.file) return;
                        this.busy = true; this.error = ''; this.sent = 0;
                        const id = await $wire.newUpload();
                        const size = {{ \App\Services\Backups\BackupImports::UPLOAD_CHUNK }};
                        while (this.sent < this.file.size || this.sent === 0) {
                            const part = this.file.slice(this.sent, this.sent + size);
                            const r = await fetch(@js(url('/databases/upload')) + '/' + id + '?offset=' + this.sent, { method: 'POST', body: part, headers: { 'X-CSRF-TOKEN': @js(csrf_token()), 'Content-Type': 'application/octet-stream' } });
                            const j = await r.json().catch(() => ({}));
                            if (! r.ok) { this.error = j.error || @js(__('The upload stopped.')); this.busy = false; return; }
                            this.sent = j.size;
                            if (this.file.size === 0) break;
                        }
                        await $wire.importDump(id);
                        this.busy = false;
                    },
                 }">
                <label for="d-import" class="mb-1.5 block">{{ __('Choose a .sql or .sql.gz file') }}</label>
                <input id="d-import" type="file" accept=".sql,.gz" @change="file = $event.target.files[0]" class="block w-full text-[13px] file:mr-3 file:h-9 file:rounded-md file:border file:border-line file:bg-surface file:px-3 file:text-[13px] hover:file:bg-surface-2">
                <div x-show="busy" x-cloak class="mt-3">
                    <div class="h-1.5 overflow-hidden rounded-full bg-surface-2"><div class="h-full bg-accent" :style="`width: ${file ? Math.round(sent / Math.max(file.size, 1) * 100) : 0}%`"></div></div>
                    <p class="num mt-1 text-2xs text-muted" x-text="`${Math.round(sent / 1048576)} / ${Math.round((file?.size ?? 0) / 1048576)} MB`"></p>
                </div>
                <p x-show="error" x-text="error" x-cloak class="mt-2 text-[13px] text-crit"></p>
                @error('importDump') <p class="mt-2 text-[13px] text-crit">{{ $message }}</p> @enderror
                <div class="mt-4 flex justify-end gap-2">
                    <button type="button" wire:click="$set('importing', false)" class="h-9 rounded-md border border-line px-3.5 text-[13.5px] hover:bg-surface-2">{{ __('Cancel') }}</button>
                    <button type="button" @click="send()" :disabled="! file || busy" class="h-9 rounded-md bg-accent px-3.5 text-[13.5px] font-medium text-accent-fg hover:brightness-110 disabled:opacity-40">{{ __('Upload and import') }}</button>
                </div>
            </div>
        </div>
    </x-modal>

    @include('livewire.databases.user-dialog')
    @include('livewire.databases.credentials')
</div>
