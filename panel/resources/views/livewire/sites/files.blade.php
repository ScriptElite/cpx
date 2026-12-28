@php
    use App\Services\Files\FileManager;
    use App\Support\Bytes;
    $field = 'h-9 w-full rounded-md border bg-surface px-3 text-[13px] outline-none focus:border-accent';
    $btn = 'flex h-9 items-center gap-2 rounded-md border border-line bg-surface px-3.5 text-[13.5px] hover:bg-surface-2 disabled:cursor-not-allowed disabled:opacity-40';
    $none = $selected === [];
    $crumbs = $path === '' ? [] : explode('/', $path);
    $dirs = collect($entries)->filter(fn ($e) => $e['type'] === 'dir')->count();
    $icon = function (array $e): string {
        if ($e['type'] === 'dir' || ($e['type'] === 'link' && ($e['target_dir'] ?? null) !== null)) {
            return 'folder';
        }
        if ($e['type'] === 'link') {
            return 'link';
        }
        return match (true) {
            FileManager::isArchive($e['name']) => 'file-archive',
            (bool) preg_match('/\.(png|jpe?g|gif|webp|svg|ico|avif)$/i', $e['name']) => 'file-image',
            (bool) preg_match('/\.(php|js|ts|css|scss|html?|json|xml|vue|sh|py)$/i', $e['name']) => 'file-code',
            FileManager::editable($e['name']) => 'file-text',
            default => 'file',
        };
    };
    $download = fn (string $p) => route('sites.files.download', ['site' => $site->id, 'path' => $p]);
@endphp
<div class="space-y-6"
     x-data="{
        base: @js(url('/sites/'.$site->id.'/files')),
        csrf: @js(csrf_token()),
        chunk: {{ FileManager::CHUNK }},
        maxUpload: {{ FileManager::MAX_UPLOAD }},
        dragging: false,
        uploads: [],
        asking: null,
        askAll: false,
        conflictRule: null,
        search: { open: false, query: '' },
        editor: { open: false, path: '', content: '', mtime: 0, busy: false, error: '', dirty: false },
        toast(message) { this.$dispatch('toast', { message }); },
        ask(name) { this.askAll = false; return new Promise(resolve => { this.asking = { name, resolve }; }); },
        answer(yes) {
            const a = this.asking;
            if (this.askAll) this.conflictRule = yes ? 'overwrite' : 'skip';
            this.asking = null; this.askAll = false; a?.resolve(yes);
        },
        id() { return 'up-' + Array.from(crypto.getRandomValues(new Uint8Array(10)), b => (b % 36).toString(36)).join(''); },
        async walk(entry, prefix, out) {
            if (entry.isFile) {
                const file = await new Promise((done, fail) => entry.file(done, fail));
                out.push({ file, rel: prefix + file.name });
                return;
            }
            if (! entry.isDirectory) return;
            const dir = prefix + entry.name + '/';
            const reader = entry.createReader();
            let batch;
            do {
                batch = await new Promise((done, fail) => reader.readEntries(done, fail));
                for (const child of batch) await this.walk(child, dir, out);
            } while (batch.length);
        },
        async uploadDrop(e) {
            const dt = e.dataTransfer;
            if (! dt) return;
            const entries = Array.from(dt.items || [])
                .filter(i => i.kind === 'file' && typeof i.webkitGetAsEntry === 'function')
                .map(i => i.webkitGetAsEntry())
                .filter(Boolean);
            if (! entries.length) { await this.upload(Array.from(dt.files || [])); return; }
            // 文件夹按其内部文件上传，每个文件保留各自的路径。
            const out = [];
            for (const entry of entries) await this.walk(entry, '', out);
            if (out.length) await this.upload(out);
        },
        async ensureFolder(rel) {
            if (! rel || this.made[rel]) return true;
            const r = await fetch(this.base + '/mkdir?' + new URLSearchParams({ path: rel }), { method: 'POST', headers: { 'X-CSRF-TOKEN': this.csrf, 'Accept': 'application/json' } });
            if (! r.ok) {
                const j = await r.json().catch(() => ({}));
                this.toast(j.error || @js(__('The folder could not be created')));
                return false;
            }
            this.made[rel] = true;
            return true;
        },
        async upload(list) {
            const items = Array.from(list || []);
            if (! items.length) return;
            // 拖入的文件夹以 {file, rel} 形式到达；文件选择器则直接给出文件。
            const files = items.map(i => i && i.file ? i : { file: i, rel: i.name });
            const folder = $wire.path, paths = [], replaced = [];
            this.made = {}; this.conflictRule = null;
            for (const entry of files) {
                const file = entry.file, rel = entry.rel;
                const cut = rel.lastIndexOf('/');
                const dir = cut === -1 ? '' : rel.slice(0, cut);
                const target = dir === '' ? folder : (folder === '' ? dir : folder + '/' + dir);
                this.uploads.push({ name: folder === '' ? rel : folder + '/' + rel, size: file.size, sent: 0, state: 'uploading', error: '' });
                // 响应式副本，以便进度条随之更新。
                const item = this.uploads[this.uploads.length - 1];
                if (file.size > this.maxUpload) { item.state = 'failed'; item.error = @js(__('Upload files over 2 GB with SFTP.')); continue; }
                if (dir !== '' && ! await this.ensureFolder(target)) { item.state = 'failed'; item.error = @js(__('The folder could not be created')); continue; }
                const id = this.id();
                let offset = 0, overwrite = this.conflictRule === 'overwrite';
                while (true) {
                    const part = file.slice(offset, offset + this.chunk);
                    const last = offset + part.size >= file.size;
                    const q = new URLSearchParams({ path: target, name: file.name, upload: id, offset, final: last ? 1 : 0, overwrite: overwrite ? 1 : 0 });
                    let r, j = {};
                    try {
                        r = await fetch(this.base + '/upload?' + q, { method: 'POST', body: part, headers: { 'X-CSRF-TOKEN': this.csrf, 'Content-Type': 'application/octet-stream', 'Accept': 'application/json' } });
                        j = await r.json().catch(() => ({}));
                    } catch (e) { r = { ok: false }; }
                    if (! r.ok) {
                        if (j.code === 'exists' && offset === 0 && ! overwrite) {
                            if (this.conflictRule === 'skip') { item.state = 'skipped'; break; }
                            if (await this.ask(rel)) { overwrite = true; continue; }
                            item.state = 'skipped';
                            break;
                        }
                        item.state = 'failed';
                        item.error = j.error || @js(__('The upload stopped; check the connection.'));
                        break;
                    }
                    offset = j.size; item.sent = offset;
                    if (last) {
                        item.state = 'done';
                        paths.push(j.path);
                        if (j.trash) replaced.push(j.trash);
                        break;
                    }
                }
            }
            if (paths.length) await $wire.uploaded(paths, replaced);
            if (this.uploads.every(u => u.state === 'done')) setTimeout(() => { if (this.uploads.every(u => u.state === 'done')) this.uploads = []; }, 2500);
        },
        async edit(path) {
            const r = await fetch(this.base + '/text?' + new URLSearchParams({ path }), { headers: { 'Accept': 'application/json' } });
            const j = await r.json().catch(() => ({}));
            if (! r.ok) { this.toast(j.error || @js(__('The file could not be opened.'))); return; }
            this.editor = { open: true, path, content: j.content, mtime: j.mtime, busy: false, error: '', dirty: false };
            this.search = { open: false, query: '' };
            this.$nextTick(() => this.$refs.text?.focus());
        },
        async save() {
            if (this.editor.busy) return;
            this.editor.busy = true; this.editor.error = '';
            const r = await fetch(this.base + '/save', { method: 'POST', body: JSON.stringify({ path: this.editor.path, content: this.editor.content, mtime: this.editor.mtime }), headers: { 'X-CSRF-TOKEN': this.csrf, 'Content-Type': 'application/json', 'Accept': 'application/json' } });
            const j = await r.json().catch(() => ({}));
            this.editor.busy = false;
            if (! r.ok) { this.editor.error = j.error || @js(__('Could not save.')); return; }
            this.editor.mtime = j.mtime; this.editor.dirty = false;
            $wire.saved(this.editor.path, j.trash || '');
        },
        close() {
            if (this.editor.dirty && ! window.confirm(@js(__('Unsaved changes will be lost. Close?')))) return;
            this.editor.open = false; this.search.open = false;
        },
        tab(e) {
            const t = e.target, s = t.selectionStart;
            t.setRangeText('    ', s, t.selectionEnd, 'end');
            this.editor.content = t.value; this.editor.dirty = true;
        },
        esc(s) {
            const amp = String.fromCharCode(38);
            return s.replaceAll(amp, amp + 'amp;')
                .replaceAll('<', amp + 'lt;')
                .replaceAll('>', amp + 'gt;')
                .replaceAll(String.fromCharCode(34), amp + 'quot;')
                .replaceAll(String.fromCharCode(39), amp + '#39;');
        },
        lineNumbers() { return Array.from({ length: this.editor.content.split('\n').length }, (_, i) => i + 1).join('\n'); },
        highlight() {
            try {
                return this.paint(this.editor.content, this.editor.path);
            } catch (e) {
                return this.esc(this.editor.content) + '\n';
            }
        },
        paint(text, path) {
            const ext = path.split('.').pop().toLowerCase();
            const words = {
                php: 'abstract array as break case catch class clone const continue declare default die do echo else elseif empty enddeclare endfor endforeach endif endswitch endwhile enum extends final finally fn for foreach function global if implements include include_once instanceof interface isset list match namespace new or print private protected public readonly require require_once return static switch throw trait try unset use var while xor yield true false null',
                js: 'async await break case catch class const continue debugger default delete do else export extends finally for from function if import in instanceof let new of return static super switch this throw try typeof var void while with yield true false null undefined',
                ts: 'async await break case catch class const continue declare default delete do else enum export extends finally for from function if implements import in instanceof interface let namespace new of private protected public readonly return static super switch this throw try type typeof var void while with yield true false null undefined',
                py: 'and as assert async await break class continue def del elif else except finally for from global if import in is lambda nonlocal not or pass raise return try while with yield True False None',
                sh: 'case do done elif else esac fi for function if in select then time until while local export readonly return',
                css: 'important inherit initial unset auto none block flex grid absolute relative fixed sticky hidden',
                json: 'true false null',
                yaml: 'true false null yes no on off',
            };
            const keys = words[ext] || (['blade', 'html', 'htm', 'xml', 'vue'].includes(ext) ? '' : words.sh);
            const comments = ['css'].includes(ext) ? ['\\/\\*[\\s\\S]*?\\*\\/'] : (['blade', 'html', 'htm', 'xml', 'vue'].includes(ext) ? ['<!--[\\s\\S]*?-->'] : ['\\/\\*[\\s\\S]*?\\*\\/', '\\/\\/[^\\n]*', '#[^\\n]*']);
            const strings = ['\\x22(?:\\\\[\\s\\S]|[^\\x22\\\\])*\\x22', '\\x27(?:\\\\[\\s\\S]|[^\\x27\\\\])*\\x27', '`(?:\\\\[\\s\\S]|[^`\\\\])*`'];
            const tags = ['blade', 'html', 'htm', 'xml', 'vue'].includes(ext) ? ['<\\/?[A-Za-z][^>\\n]*>?'] : [];
            const parts = [...comments, ...strings, ...tags];
            if (keys) parts.push('\\b(?:' + keys.split(' ').join('|') + ')\\b');
            parts.push('\\b\\d+(?:\\.\\d+)?\\b');
            const re = new RegExp('(' + parts.join('|') + ')', 'gi');
            let out = '', last = 0, m;
            while ((m = re.exec(text)) !== null) {
                const token = m[0];
                const kind = /^(?:\/\/|\/\*|#|<!--)/.test(token) ? 'text-muted' : (/^[\x22\x27`]/.test(token) ? 'text-warn' : (/^\d/.test(token) ? 'text-crit' : 'text-accent'));
                out += this.esc(text.slice(last, m.index)) + '<span class=\x22' + kind + '\x22>' + this.esc(token) + '</span>';
                last = m.index + token.length;
                if (! token.length) re.lastIndex++;
            }
            return out + this.esc(text.slice(last)) + '\n';
        },
        syncEditorScroll(e) {
            const t = e.target;
            if (this.$refs.highlight) { this.$refs.highlight.scrollTop = t.scrollTop; this.$refs.highlight.scrollLeft = t.scrollLeft; }
            if (this.$refs.numbers) this.$refs.numbers.scrollTop = t.scrollTop;
        },
        openFind() {
            this.search.open = true;
            this.$nextTick(() => { this.$refs.find?.focus(); this.$refs.find?.select(); });
        },
        findMatches() {
            if (! this.search.query) return [];
            const text = this.editor.content.toLowerCase(), q = this.search.query.toLowerCase(), found = [];
            let at = 0;
            while ((at = text.indexOf(q, at)) !== -1) { found.push(at); at += q.length; }
            return found;
        },
        findNext(back = false) {
            const q = this.search.query.toLowerCase(), t = this.$refs.text;
            if (! q || ! t) return;
            const text = this.editor.content.toLowerCase();
            let at = back ? text.lastIndexOf(q, Math.max(0, t.selectionStart - 1)) : text.indexOf(q, t.selectionEnd);
            if (at < 0) at = back ? text.lastIndexOf(q) : text.indexOf(q);
            if (at < 0) return;
            t.focus(); t.setSelectionRange(at, at + q.length);
            const line = this.editor.content.slice(0, at).split('\n').length - 1;
            const height = parseFloat(getComputedStyle(t).lineHeight) || 20;
            t.scrollTop = Math.max(0, line * height - t.clientHeight / 2);
            this.syncEditorScroll({ target: t });
        },
        escapeEditor() { if (this.search.open) { this.search.open = false; this.$refs.text?.focus(); } else this.close(); },
     }">
    {{-- 标题 --}}
    <div>
        <x-site-header :site="$site" active="files" :tool="__('File Manager')" />
        <div class="mt-6 flex flex-wrap items-center justify-between gap-x-4 gap-y-3">
            <h1 class="text-[18px] font-semibold tracking-tight">{{ __('File Manager') }}</h1>
            <div class="flex flex-wrap items-center gap-2">
                <a href="{{ route('sites.ftp', $site) }}" wire:navigate class="{{ $btn }}"><x-icon name="hard-drive-upload" />{{ __('FTP accounts:ftp_count', ['ftp_count' => $ftpCount ? ' ('.$ftpCount.')' : '']) }}</a>
            </div>
        </div>
        <p class="mt-1 text-[13px] text-muted">
            <x-t text="Upload and edit the files of :domain and change their permissions. Deleted items stay in the trash for :trash_days days." :with="['trash_days' => FileManager::TRASH_DAYS]"><x-slot:domain><span class="font-mono">{{ $site->domain }}</span></x-slot:domain></x-t>
            @if ($disk)
                {{ __('Disk:') }} <span class="num">{{ $disk['text'] }}</span>
            @endif
        </p>
    </div>

    @if ($flagged)
        <div class="flex items-start gap-3 rounded-xl border border-line bg-crit-soft px-5 py-3 text-[13.5px]" role="alert">
            <x-icon name="shield-alert" class="mt-0.5 shrink-0 text-crit" />
            <p class="flex-1">
                <x-t text="Uploaded :flagged were found to be malicious or suspicious in the security scan: :part." :with="['flagged' => count($flagged) === 1 ? 'file' : __(':flagged file|:flagged files', ['flagged' => count($flagged)])]"><x-slot:part><span class="font-mono">{{ implode(', ', array_slice($flagged, 0, 3)) }}{{ count($flagged) > 3 ? '…' : '' }}</span></x-slot:part></x-t>
                @if (auth()->user()->allows('security'))
                    <a href="{{ route('sites.scan', $site) }}" wire:navigate class="font-medium text-accent hover:underline">{{ __('See the findings and quarantine') }}</a>
                @endif
            </p>
            <button type="button" wire:click="$set('flagged', null)" class="text-muted hover:text-fg" aria-label="{{ __('Turn off') }}"><x-icon name="x" /></button>
        </div>
    @endif

    <section class="relative min-w-0 rounded-xl border border-line bg-surface"
             @dragover.prevent="dragging = true" @dragleave.self="dragging = false" @drop.prevent="dragging = false; uploadDrop($event)">
        <div x-show="dragging" x-cloak class="pointer-events-none absolute inset-0 z-10 grid place-items-center rounded-xl border-2 border-dashed border-accent bg-accent/5 text-[14px] font-medium text-accent">
            <x-t text="Drop to upload into the :path folder"><x-slot:path><span class="mx-1 font-mono">/{!! e($path) !!}</span></x-slot:path></x-t>
        </div>

        {{-- 工具栏 --}}
        <div class="flex flex-wrap items-center gap-2 border-b border-line px-5 py-3">
            <button type="button" @click="$refs.picker.click()" class="flex h-9 items-center gap-2 rounded-md bg-accent px-3.5 text-[13.5px] font-medium text-accent-fg hover:brightness-110"><x-icon name="upload" />{{ __('Upload') }}</button>
            <input x-ref="picker" type="file" multiple hidden @change="upload($event.target.files); $event.target.value = ''">
            <button type="button" wire:click="openNew('file')" class="{{ $btn }}"><x-icon name="file-plus" /><span class="hidden sm:inline">{{ __('New file') }}</span><span class="sm:hidden">{{ __('File') }}</span></button>
            <button type="button" wire:click="openNew('folder')" class="{{ $btn }}"><x-icon name="folder-plus" /><span class="hidden sm:inline">{{ __('New folder') }}</span><span class="sm:hidden">{{ __('Folder') }}</span></button>
            <button type="button" wire:click="confirmDelete" @disabled($none) class="{{ $btn }}">{{ __('Delete') }}</button>
            <button type="button" wire:click="openPermissions" @disabled($none) class="{{ $btn }}">{{ __('Permissions') }}</button>
            <div class="relative" x-data="{ open: false }">
                <button type="button" @click="open = !open" @disabled($none) class="{{ $btn }}">{{ __('More') }}<x-icon name="chevron-down" class="size-3.5" /></button>
                <div x-show="open" x-cloak @click.outside="open = false" @click="open = false" class="absolute top-full left-0 z-20 mt-1 w-44 rounded-lg border border-line bg-surface py-1 text-[13.5px] shadow-lg">
                    <button type="button" wire:click="openTransfer('move')" class="w-full px-3 py-2 text-left hover:bg-surface-2">{{ __('Move') }}</button>
                    <button type="button" wire:click="openTransfer('copy')" class="w-full px-3 py-2 text-left hover:bg-surface-2">{{ __('Copy') }}</button>
                    <button type="button" wire:click="openCompress" class="w-full px-3 py-2 text-left hover:bg-surface-2">{{ __('Compress (zip)') }}</button>
                </div>
            </div>
            <div class="ml-auto flex w-full items-center gap-2 sm:w-auto">
                <label class="relative min-w-0 flex-1 sm:w-56">
                    <span class="sr-only">{{ __('Search') }}</span>
                    <x-icon name="search" class="absolute top-1/2 left-3 -translate-y-1/2 text-muted" />
                    <input type="search" wire:model.live.debounce.250ms="search" wire:keydown.enter="searchAll" placeholder="{{ __('Search (Enter: subfolders)') }}"
                           class="h-9 w-full rounded-md border border-transparent bg-surface-2 pr-3 pl-9 text-[13.5px] outline-none focus:border-accent focus:bg-surface">
                </label>
                <button type="button" wire:click="$set('trashOpen', true)" class="grid size-9 shrink-0 place-items-center rounded-md border border-line hover:bg-surface-2" aria-label="{{ __('Trash') }}" title="{{ __('Trash') }}"><x-icon name="trash-2" /></button>
            </div>
        </div>

        {{-- 文件夹路径 --}}
        <nav class="flex min-w-0 flex-wrap items-center gap-x-1 border-b border-line px-5 py-2.5 font-mono text-[12.5px] text-muted" aria-label="{{ __('Folder path') }}">
            <span class="hidden sm:inline">{!! e(dirname($root)) !!}/</span>
            <button type="button" wire:click="open('')" @class(['hover:text-accent', 'text-fg' => $crumbs === []])>{!! e($site->domain) !!}</button>
            @foreach ($crumbs as $i => $part)
                <span>/</span>
                @if ($i === count($crumbs) - 1)
                    <span class="text-fg">{!! e($part) !!}</span>
                @else
                    <button type="button" wire:click="open(@js(implode('/', array_slice($crumbs, 0, $i + 1))))" class="hover:text-accent">{!! e($part) !!}</button>
                @endif
            @endforeach
            @if ($searching)
                <span class="ml-2 font-sans text-[12.5px]">{{ __('· search results in subfolders for ":search"', ['search' => $search]) }}</span>
                <button type="button" wire:click="$set('search', '')" class="ml-1 font-sans text-[12.5px] text-accent hover:underline">{{ __('Clear') }}</button>
            @endif
        </nav>

        {{-- 上传 --}}
        <div x-show="uploads.length" x-cloak class="space-y-2 border-b border-line px-5 py-3" wire:ignore>
            <template x-for="(u, i) in uploads" :key="i">
                <div class="flex items-center gap-3 text-[13px]">
                    <span class="w-48 min-w-0 truncate font-mono sm:w-72" x-text="u.name"></span>
                    <div class="h-1.5 min-w-0 flex-1 overflow-hidden rounded-full bg-surface-2">
                        <div class="h-full" :class="u.state === 'failed' ? 'bg-crit' : 'bg-accent'" :style="`width: ${u.size ? Math.round(u.sent / u.size * 100) : (u.state === 'done' ? 100 : 0)}%`"></div>
                    </div>
                    <span class="num w-40 shrink-0 truncate text-right text-2xs" :class="u.state === 'failed' ? 'text-crit' : 'text-muted'"
                          :title="u.error"
                          x-text="u.state === 'failed' ? u.error : (u.state === 'skipped' ? @js(__('Skipped')) : (u.state === 'done' ? @js(__('Uploaded')) : `${(u.sent / 1048576).toFixed(1)} / ${(u.size / 1048576).toFixed(1)} MB`))"></span>
                </div>
            </template>
            <button type="button" x-show="uploads.every(u => u.state !== 'uploading')" @click="uploads = []" class="text-[12.5px] text-accent hover:underline">{{ __('Clear the list') }}</button>
        </div>

        @if ($error)
            <div class="px-5 py-12 text-center">
                <p class="font-medium">{{ __('The folder could not be opened') }}</p>
                <p class="mt-1 text-[13px] text-muted">{{ $error }}</p>
                <button type="button" wire:click="open('')" class="mt-3 text-[13px] text-accent hover:underline">{{ __('Back to the site folder') }}</button>
            </div>
        @else
            <div class="relative overflow-x-auto">
                <table class="w-full text-[13.5px] sm:min-w-[680px]">
                    <thead>
                        <tr class="border-b border-line text-left text-2xs tracking-[.06em] text-muted uppercase">
                            <th class="w-10 py-2.5 pl-5"><input type="checkbox" aria-label="{{ __('Select all') }}" class="size-4 accent-accent"
                                   @checked($entries !== [] && count($selected) === count($entries))
                                   wire:click="$set('selected', {{ $entries !== [] && count($selected) === count($entries) ? '[]' : \Illuminate\Support\Js::from(array_column($entries, 'path')) }})"></th>
                            <th class="w-full px-3 py-2.5 font-medium">{{ __('Name') }}</th>
                            <th class="hidden px-3 py-2.5 text-right font-medium whitespace-nowrap sm:table-cell">{{ __('Size') }}</th>
                            <th class="hidden px-3 py-2.5 font-medium whitespace-nowrap md:table-cell">{{ __('Modified') }}</th>
                            <th class="px-3 py-2.5 font-medium whitespace-nowrap">{{ __('Permissions') }}</th>
                            <th class="w-10 py-2.5 pr-5"></th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-line">
                        @if ($path !== '' && ! $searching)
                            <tr class="hover:bg-surface-2/60">
                                <td class="py-2.5 pl-5"></td>
                                <td class="px-3 py-2.5" colspan="5">
                                    <button type="button" wire:click="open(@js(dirname($path) === '.' ? '' : dirname($path)))" class="flex items-center gap-2.5 text-muted hover:text-accent"><x-icon name="corner-left-up" />{{ __('Parent folder') }}</button>
                                </td>
                            </tr>
                        @endif
                        @forelse ($entries as $e)
                            @php
                                $folderLike = $e['type'] === 'dir' || ($e['type'] === 'link' && isset($e['target_dir']));
                                $target = $e['type'] === 'link' && isset($e['target_dir']) ? $e['target_dir'] : $e['path'];
                                $editable = ! $folderLike && $e['size'] <= FileManager::MAX_EDIT && FileManager::editable($e['name']);
                                $archive = ! $folderLike && FileManager::isArchive($e['name']);
                            @endphp
                            <tr wire:key="f-{{ md5($e['path']) }}" @class(['hover:bg-surface-2/60', 'bg-accent/5' => in_array($e['path'], $selected, true)])>
                                <td class="py-2.5 pl-5"><input type="checkbox" wire:model.live="selected" value="{{ $e['path'] }}" aria-label="{{ __('Select :name', ['name' => $e['name']]) }}" class="size-4 accent-accent"></td>
                                <td class="max-w-0 px-3 py-2.5">
                                    <div class="flex min-w-0 items-center gap-2.5">
                                        <x-icon :name="$icon($e)" @class(['shrink-0', 'text-accent' => $folderLike, 'text-muted' => ! $folderLike]) />
                                        @if ($folderLike)
                                            <button type="button" wire:click="open(@js($target))" class="truncate font-mono text-[13px] hover:text-accent">{!! e($e['name']) !!}</button>
                                        @elseif ($editable)
                                            <button type="button" @click="edit(@js($e['path']))" class="truncate font-mono text-[13px] hover:text-accent" title="{{ __('Edit') }}">{!! e($e['name']) !!}</button>
                                        @else
                                            <a href="{{ $download($e['path']) }}" class="truncate font-mono text-[13px] hover:text-accent" title="{{ __('Download') }}">{!! e($e['name']) !!}</a>
                                        @endif
                                        @if ($e['type'] === 'link')
                                            <span class="hidden truncate font-mono text-[12px] text-muted sm:inline">→ {!! e($e['target'] ?? '') !!}</span>
                                        @endif
                                    </div>
                                    @if ($searching)
                                        <span class="mt-0.5 block truncate pl-7 font-mono text-[12px] text-muted">/{!! e(dirname($e['path']) === '.' ? '' : dirname($e['path'])) !!}</span>
                                    @endif
                                </td>
                                <td class="num hidden px-3 py-2.5 text-right whitespace-nowrap text-muted sm:table-cell">{{ $e['type'] === 'file' ? Bytes::format($e['size']) : '—' }}</td>
                                <td class="num hidden px-3 py-2.5 whitespace-nowrap text-muted md:table-cell">{{ $date($e['mtime']) }}</td>
                                <td class="px-3 py-2.5 font-mono text-[12.5px] whitespace-nowrap">
                                    @if ($e['type'] === 'link')
                                        <span class="text-muted">{{ __('connection') }}</span>
                                    @else
                                        <button type="button" wire:click="openPermissions(@js($e['path']), @js($e['mode']))" class="hover:text-accent" title="{{ __('Change permissions') }}">{{ $e['mode'] }}</button>
                                    @endif
                                    @unless ($e['owned'])
                                        <x-icon name="lock" class="ml-1 inline size-3.5 text-warn" :title="__('Not owned by the site user; may not be changeable')" />
                                    @endunless
                                </td>
                                <td class="py-2.5 pr-5 text-right">
                                    <div class="relative inline-block text-left" x-data="{
                                            open: false,
                                            top: 0,
                                            left: 0,
                                            toggle(e) {
                                                if (this.open) { this.open = false; return; }
                                                const r = e.currentTarget.getBoundingClientRect();
                                                const h = 236, w = 192;
                                                this.top = (window.innerHeight - r.bottom < h && r.top > h) ? r.top - h - 4 : Math.min(r.bottom + 4, window.innerHeight - h - 8);
                                                this.left = Math.max(8, Math.min(window.innerWidth - w - 8, r.right - w));
                                                this.open = true;
                                            },
                                        }" @scroll.window="open = false" @resize.window="open = false">
                                        <button type="button" @click="toggle($event)" class="grid size-8 place-items-center rounded-md text-muted hover:bg-surface-2 hover:text-fg" aria-label="{{ __(':name actions', ['name' => $e['name']]) }}"><x-icon name="ellipsis-vertical" /></button>
                                        <div x-show="open" x-cloak @click.outside="open = false" @click="open = false" :style="`position: fixed; top: ${top}px; left: ${left}px;`" class="z-50 w-48 rounded-lg border border-line bg-surface py-1 text-[13.5px] shadow-lg">
                                            @if ($folderLike)
                                                <button type="button" wire:click="open(@js($target))" class="w-full px-3 py-2 text-left hover:bg-surface-2">{{ __('Open') }}</button>
                                            @else
                                                <a href="{{ $download($e['path']) }}" class="block px-3 py-2 hover:bg-surface-2">{{ __('Download') }}</a>
                                                @if ($editable)
                                                    <button type="button" @click="edit(@js($e['path']))" class="w-full px-3 py-2 text-left hover:bg-surface-2">{{ __('Edit') }}</button>
                                                @endif
                                            @endif
                                            @if ($archive)
                                                <button type="button" wire:click="openExtract(@js($e['path']))" class="w-full px-3 py-2 text-left hover:bg-surface-2">{{ __('Extract') }}</button>
                                            @endif
                                            <button type="button" wire:click="openRename(@js($e['path']))" class="w-full px-3 py-2 text-left hover:bg-surface-2">{{ __('Rename') }}</button>
                                            <button type="button" wire:click="confirmDelete(@js($e['path']))" class="w-full px-3 py-2 text-left text-crit hover:bg-surface-2">{{ __('Delete') }}</button>
                                        </div>
                                    </div>
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="6" class="px-5 py-12 text-center">
                                    @if ($search !== '')
                                        <p class="text-muted">{{ __('No files match ":search".', ['search' => $search]) }}@unless ($searching) <button type="button" wire:click="searchAll" class="text-accent hover:underline">{{ __('Search in subfolders') }}</button>@endunless</p>
                                    @else
                                        <p class="font-medium">{{ __('This folder is empty') }}</p>
                                        <p class="mt-1 text-[13px] text-muted">{{ __('Drag and drop files here or click "Upload".') }}</p>
                                    @endif
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            <p class="num flex flex-wrap gap-x-3 border-t border-line px-5 py-3 text-2xs text-muted">
                <span>{{ __(':dirs folders, :dirs2 files:selected', ['dirs' => $dirs, 'dirs2' => count($entries) - $dirs, 'selected' => $selected ? __(' · :selected selected', ['selected' => count($selected)]) : '']) }}</span>
                @if ($truncated)
                    <span class="text-warn">{{ $searching ? __('The first 500 results are shown; narrow the search.') : __('The first 5,000 items are shown; connect over SFTP to see all of them.') }}</span>
                @endif
                <span class="sm:ml-auto">{{ __('Upload: 2 GB per file at most') }}</span>
            </p>
        @endif
    </section>

    {{-- 新建文件 / 文件夹 --}}
    <div x-show="$wire.newKind !== ''" x-cloak class="fixed inset-0 z-50 grid place-items-center bg-black/40 p-4" @keydown.escape.window="$wire.newKind = ''">
        <form wire:submit="create" class="w-full max-w-md rounded-xl border border-line bg-surface shadow-xl" role="dialog" aria-modal="true" aria-label="{{ __('New item') }}">
            <h2 class="flex h-12 items-center border-b border-line px-5 text-[14.5px] font-semibold">{{ $newKind === 'folder' ? __('New folder') : __('New file') }}</h2>
            <div class="p-5 text-[13.5px]">
                <label for="new-name" class="mb-1.5 block">{{ __('Name') }}</label>
                <input id="new-name" wire:model="newName" required autocomplete="off" spellcheck="false" placeholder="{{ $newKind === 'folder' ? __('images') : 'index.html' }}" class="{{ $field }} font-mono {{ $errors->has('newName') ? 'border-crit' : 'border-line' }}">
                @error('newName') <p class="mt-1.5 text-[13px] text-crit">{{ $message }}</p> @enderror
                <p class="mt-2 text-2xs text-muted"><x-t text="Location: :path"><x-slot:path><span class="font-mono">/{{ $path }}</span></x-slot:path></x-t></p>
            </div>
            <div class="flex justify-end gap-2 border-t border-line px-5 py-3">
                <button type="button" wire:click="$set('newKind', '')" class="h-9 rounded-md border border-line px-3.5 text-[13.5px] hover:bg-surface-2">{{ __('Cancel') }}</button>
                <button type="submit" class="h-9 rounded-md bg-accent px-3.5 text-[13.5px] font-medium text-accent-fg hover:brightness-110">{{ __('Create') }}</button>
            </div>
        </form>
    </div>

    {{-- 重命名 --}}
    <div x-show="$wire.renamePath !== null" x-cloak class="fixed inset-0 z-50 grid place-items-center bg-black/40 p-4" @keydown.escape.window="$wire.renamePath = null">
        <form wire:submit="rename" class="w-full max-w-md rounded-xl border border-line bg-surface shadow-xl" role="dialog" aria-modal="true" aria-label="{{ __('Rename') }}">
            <h2 class="flex h-12 items-center border-b border-line px-5 text-[14.5px] font-semibold">{{ __('Rename') }}</h2>
            <div class="p-5 text-[13.5px]">
                <label for="rename" class="mb-1.5 block">{{ __('New name') }}</label>
                <input id="rename" wire:model="renameName" required autocomplete="off" spellcheck="false" class="{{ $field }} font-mono {{ $errors->has('renameName') ? 'border-crit' : 'border-line' }}">
                @error('renameName') <p class="mt-1.5 text-[13px] text-crit">{{ $message }}</p> @enderror
            </div>
            <div class="flex justify-end gap-2 border-t border-line px-5 py-3">
                <button type="button" wire:click="$set('renamePath', null)" class="h-9 rounded-md border border-line px-3.5 text-[13.5px] hover:bg-surface-2">{{ __('Cancel') }}</button>
                <button type="submit" class="h-9 rounded-md bg-accent px-3.5 text-[13.5px] font-medium text-accent-fg hover:brightness-110">{{ __('Save') }}</button>
            </div>
        </form>
    </div>

    {{-- 权限 --}}
    <x-modal :title="__('Change permissions')" show="permOpen" size="max-w-md">
        <form wire:submit="chmod">
            <h2 class="flex h-12 items-center border-b border-line px-5 text-[14.5px] font-semibold">{{ __('Change permissions') }}</h2>
            <div class="space-y-4 p-5 text-[13.5px]">
                <p class="truncate font-mono text-[13px] text-muted">{{ count($targets) === 1 ? basename($targets[0] ?? '') : __(':targets item|:targets items', ['targets' => count($targets)]) }}</p>
                <div class="grid items-center gap-x-4 gap-y-3 sm:grid-cols-[8rem_minmax(0,1fr)]">
                    <label for="perm">{{ __('Permission') }}</label>
                    <div>
                        <input id="perm" wire:model="permMode" maxlength="3" inputmode="numeric" class="{{ $field }} w-28 font-mono {{ $errors->has('permMode') ? 'border-crit' : 'border-line' }}">
                        @error('permMode') <p class="mt-1.5 text-[13px] text-crit">{{ $message }}</p> @enderror
                    </div>
                    <span></span>
                    <label class="flex items-center gap-2">
                        <input type="checkbox" wire:model.live="recursive" class="size-4 accent-accent">
                        <span>{{ __('Also apply to what is inside folders') }}</span>
                    </label>
                    @if ($recursive)
                        <label for="perm-dir">{{ __('Subfolders') }}</label>
                        <input id="perm-dir" wire:model="dirMode" maxlength="3" class="{{ $field }} w-28 font-mono {{ $errors->has('dirMode') ? 'border-crit' : 'border-line' }}">
                        <label for="perm-file">{{ __('Files') }}</label>
                        <input id="perm-file" wire:model="fileMode" maxlength="3" class="{{ $field }} w-28 font-mono {{ $errors->has('fileMode') ? 'border-crit' : 'border-line' }}">
                    @endif
                </div>
                <p class="text-2xs text-muted">{{ __('Usually 644 for files and 755 for folders. :recursive', ['recursive' => $recursive ? __('A change applied to the contents cannot be undone.') : '']) }}</p>
            </div>
            <div class="flex justify-end gap-2 border-t border-line px-5 py-3">
                <button type="button" wire:click="$set('permOpen', false)" class="h-9 rounded-md border border-line px-3.5 text-[13.5px] hover:bg-surface-2">{{ __('Cancel') }}</button>
                <button type="submit" class="h-9 rounded-md bg-accent px-3.5 text-[13.5px] font-medium text-accent-fg hover:brightness-110">{{ __('Apply') }}</button>
            </div>
        </form>
    </x-modal>

    {{-- 移动 / 复制 --}}
    <div x-show="$wire.transfer !== ''" x-cloak class="fixed inset-0 z-50 grid place-items-center bg-black/40 p-4" @keydown.escape.window="$wire.transfer = ''">
        <form wire:submit="transferSelected" class="w-full max-w-md rounded-xl border border-line bg-surface shadow-xl" role="dialog" aria-modal="true" aria-label="{{ __('Move or copy') }}">
            <h2 class="flex h-12 items-center border-b border-line px-5 text-[14.5px] font-semibold">{{ __(':transfer: :selected items', ['transfer' => $transfer === 'copy' ? __('Copy') : __('Move'), 'selected' => count($selected)]) }}</h2>
            <div class="p-5 text-[13.5px]">
                <label for="transfer-to" class="mb-1.5 block">{{ __('Target folder') }}</label>
                <div class="flex overflow-hidden rounded-md border border-line focus-within:border-accent">
                    <span class="grid place-items-center border-r border-line bg-surface-2 px-3 font-mono text-[12.5px] text-muted">{{ $site->domain }}/</span>
                    <input id="transfer-to" wire:model="transferTo" autocomplete="off" spellcheck="false" placeholder="{{ __('public_html/old') }}" class="h-9 min-w-0 flex-1 bg-surface px-3 font-mono text-[13px] outline-none">
                </div>
                <p class="mt-2 text-2xs text-muted">{{ __('The folder must exist. If a name already exists there, you choose whether to overwrite it or skip it.') }}</p>
                @if ($conflicts !== [])
                    <div class="mt-3 rounded-md border border-warn/30 bg-warn-soft px-3 py-2.5">
                        <p class="font-medium">{{ __(':count item already exists in the target folder:|:count items already exist in the target folder:', ['count' => count($conflicts)]) }}</p>
                        <ul class="mt-1 max-h-32 space-y-0.5 overflow-y-auto font-mono text-[12.5px]">
                            @foreach ($conflicts as $conflict)
                                <li class="truncate" title="{{ $conflict }}">{{ basename($conflict) }}</li>
                            @endforeach
                        </ul>
                        <p class="mt-1.5 text-2xs text-muted">{{ __('Overwrite replaces them; the old files go to the trash and can be restored. Skip keeps the files that are already there.') }}</p>
                    </div>
                @endif
            </div>
            <div class="flex justify-end gap-2 border-t border-line px-5 py-3">
                <button type="button" wire:click="$set('transfer', '')" class="h-9 rounded-md border border-line px-3.5 text-[13.5px] hover:bg-surface-2">{{ __('Cancel') }}</button>
                @if ($conflicts !== [])
                    <button type="button" wire:click="confirmTransfer('skip')" wire:loading.attr="disabled" class="h-9 rounded-md border border-line px-3.5 text-[13.5px] hover:bg-surface-2 disabled:opacity-50">{{ __('Skip existing') }}</button>
                    <button type="button" wire:click="confirmTransfer('overwrite')" wire:loading.attr="disabled" class="h-9 rounded-md bg-accent px-3.5 text-[13.5px] font-medium text-accent-fg hover:brightness-110 disabled:opacity-50">{{ __('Overwrite') }}</button>
                @else
                    <button type="submit" wire:loading.attr="disabled" class="h-9 rounded-md bg-accent px-3.5 text-[13.5px] font-medium text-accent-fg hover:brightness-110 disabled:opacity-50">{{ $transfer === 'copy' ? __('Copy') : __('Move') }}</button>
                @endif
            </div>
        </form>
    </div>

    {{-- 压缩 --}}
    <x-modal :title="__('Compress')" show="compressOpen" size="max-w-md">
        <form wire:submit="compress">
            <h2 class="flex h-12 items-center border-b border-line px-5 text-[14.5px] font-semibold">{{ __('Compress: :selected items', ['selected' => count($selected)]) }}</h2>
            <div class="grid items-center gap-x-4 gap-y-3 p-5 text-[13.5px] sm:grid-cols-[6rem_minmax(0,1fr)]">
                <label for="arch-name">{{ __('Archive name') }}</label>
                <div>
                    <input id="arch-name" wire:model="archiveName" required autocomplete="off" spellcheck="false" class="{{ $field }} font-mono {{ $errors->has('archiveName') ? 'border-crit' : 'border-line' }}">
                    @error('archiveName') <p class="mt-1.5 text-[13px] text-crit">{{ $message }}</p> @enderror
                </div>
                <label for="arch-format">{{ __('Format') }}</label>
                <select id="arch-format" wire:model="archiveFormat" class="{{ $field }} w-40 border-line">
                    <option value="zip">.zip</option>
                    <option value="tar.gz">.tar.gz</option>
                </select>
            </div>
            <div class="flex justify-end gap-2 border-t border-line px-5 py-3">
                <button type="button" wire:click="$set('compressOpen', false)" class="h-9 rounded-md border border-line px-3.5 text-[13.5px] hover:bg-surface-2">{{ __('Cancel') }}</button>
                <button type="submit" wire:loading.attr="disabled" class="h-9 rounded-md bg-accent px-3.5 text-[13.5px] font-medium text-accent-fg hover:brightness-110 disabled:opacity-50">
                    <span wire:loading.remove wire:target="compress">{{ __('Compress') }}</span><span wire:loading wire:target="compress">{{ __('Compressing…') }}</span>
                </button>
            </div>
        </form>
    </x-modal>

    {{-- 解压 --}}
    <div x-show="$wire.extractPath !== null" x-cloak class="fixed inset-0 z-50 grid place-items-center bg-black/40 p-4" @keydown.escape.window="$wire.extractPath = null">
        <form wire:submit="extract" class="w-full max-w-md rounded-xl border border-line bg-surface shadow-xl" role="dialog" aria-modal="true" aria-label="{{ __('Extract') }}">
            <h2 class="flex h-12 items-center truncate border-b border-line px-5 text-[14.5px] font-semibold"><x-t text="Extract archive: :extract_path"><x-slot:extract_path><span class="ml-1 truncate font-mono">{{ $extractPath ? basename($extractPath) : '' }}</span></x-slot:extract_path></x-t></h2>
            <div class="space-y-3 p-5 text-[13.5px]">
                <div>
                    <label for="extract-to" class="mb-1.5 block">{{ __('Target folder') }}</label>
                    <div class="flex overflow-hidden rounded-md border border-line focus-within:border-accent">
                        <span class="grid place-items-center border-r border-line bg-surface-2 px-3 font-mono text-[12.5px] text-muted">{{ $site->domain }}/</span>
                        <input id="extract-to" wire:model="extractTo" autocomplete="off" spellcheck="false" class="h-9 min-w-0 flex-1 bg-surface px-3 font-mono text-[13px] outline-none">
                    </div>
                </div>
                <label class="flex items-start gap-2">
                    <input type="checkbox" wire:model="extractOverwrite" class="mt-0.5 size-4 accent-accent">
                    <span>{{ __('Overwrite existing files') }} <span class="block text-2xs text-muted">{{ __('Old files stay in the trash for :days days. If not chosen, nothing is extracted when there is a conflict.', ['days' => FileManager::TRASH_DAYS]) }}</span></span>
                </label>
            </div>
            <div class="flex justify-end gap-2 border-t border-line px-5 py-3">
                <button type="button" wire:click="$set('extractPath', null)" class="h-9 rounded-md border border-line px-3.5 text-[13.5px] hover:bg-surface-2">{{ __('Cancel') }}</button>
                <button type="submit" wire:loading.attr="disabled" class="h-9 rounded-md bg-accent px-3.5 text-[13.5px] font-medium text-accent-fg hover:brightness-110 disabled:opacity-50">
                    <span wire:loading.remove wire:target="extract">{{ __('Remove') }}</span><span wire:loading wire:target="extract">{{ __('Extracting…') }}</span>
                </button>
            </div>
        </form>
    </div>

    {{-- 删除确认 --}}
    <x-modal :title="__('Delete')" show="deleteOpen" size="max-w-md">
        <div class="p-5 text-[13.5px]">
            <p class="font-semibold">
                @if (count($targets) === 1)
                    <x-t text="Delete :targets?"><x-slot:targets><span class="font-mono">{{ basename($targets[0]) }}</span></x-slot:targets></x-t>
                @else
                    {{ __('Delete :targets item?|Delete :targets items?', ['targets' => count($targets)]) }}
                @endif
            </p>
            @if (count($targets) > 1)
                <ul class="mt-2 space-y-0.5 font-mono text-[12.5px]">
                    @foreach (array_slice($targets, 0, 5) as $t)
                        <li class="truncate">{{ basename($t) }}</li>
                    @endforeach
                    @if (count($targets) > 5)
                        <li class="font-sans text-muted">{{ __('and :targets more item|and :targets more items', ['targets' => count($targets) - 5]) }}</li>
                    @endif
                </ul>
            @endif
            <p class="mt-1 text-[13px] text-muted">{{ __('Deleted items stay in the trash for :trash_days days; you can bring them back from there or right away with "Undo".', ['trash_days' => FileManager::TRASH_DAYS]) }}</p>
            <div class="mt-4 flex justify-end gap-2">
                <button type="button" wire:click="$set('deleteOpen', false)" class="h-9 rounded-md border border-line px-3.5 text-[13.5px] hover:bg-surface-2">{{ __('Cancel') }}</button>
                <button type="button" wire:click="delete" class="h-9 rounded-md bg-crit px-3.5 text-[13.5px] font-medium text-on-crit">{{ __('Delete') }}</button>
            </div>
        </div>
    </x-modal>

    {{-- 回收站 --}}
    <x-modal :title="__('Trash')" show="trashOpen" size="max-w-2xl">
        <h2 class="flex h-12 items-center border-b border-line px-5 text-[14.5px] font-semibold">{{ __('Trash') }}</h2>
        <div class="max-h-[60vh] overflow-y-auto">
            <table class="w-full text-[13.5px]">
                <tbody class="divide-y divide-line">
                    @forelse ($trash as $item)
                        <tr wire:key="t-{{ $item['id'] }}">
                            <td class="w-full max-w-0 py-2.5 pr-3 pl-5">
                                <span class="block truncate font-mono text-[13px]" title="{{ $item['path'] }}">{{ $item['path'] }}</span>
                                <span class="num block text-2xs text-muted">
                                    {{ ['deleted' => __('Deleted'), 'version' => __('Version before editing'), 'replaced' => __('Overwritten file'), 'quarantined' => __('Quarantine (security scan)')][$item['kind']] ?? $item['kind'] }}
                                    · {{ $date($item['deleted_at']) }} · {{ Bytes::format($item['size']) }}
                                </span>
                            </td>
                            <td class="py-2.5 pr-5 pl-3 text-right whitespace-nowrap">
                                <button type="button" wire:click="restoreTrash(['{{ $item['id'] }}'])" class="text-[13px] text-accent hover:underline">{{ __('Restore') }}</button>
                                <button type="button" wire:click="deleteFromTrash('{{ $item['id'] }}')" wire:confirm="{{ __('Delete permanently? This cannot be undone.') }}" class="ml-3 text-[13px] text-crit hover:underline">{{ __('Delete permanently') }}</button>
                            </td>
                        </tr>
                    @empty
                        <tr><td class="px-5 py-10 text-center text-muted">{{ __('The trash is empty.') }}</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="flex items-center gap-2 border-t border-line px-5 py-3">
            <p class="text-2xs text-muted">{{ __('Items are deleted by themselves after :trash_days days and count toward the disk quota until then.', ['trash_days' => FileManager::TRASH_DAYS]) }}</p>
            @if ($trash !== [])
                <button type="button" wire:click="emptyTrash" wire:confirm="{{ __('Permanently delete everything in the trash? This cannot be undone.') }}" class="ml-auto h-9 shrink-0 rounded-md border border-line px-3.5 text-[13.5px] text-crit hover:bg-surface-2">{{ __('Empty') }}</button>
            @endif
            <button type="button" wire:click="$set('trashOpen', false)" class="{{ $trash === [] ? 'ml-auto' : '' }} h-9 shrink-0 rounded-md border border-line px-3.5 text-[13.5px] hover:bg-surface-2">{{ __('Turn off') }}</button>
        </div>
    </x-modal>

    {{-- 覆盖？（上传） --}}
    <div x-show="asking" x-cloak class="fixed inset-0 z-[55] grid place-items-center bg-black/40 p-4" wire:ignore>
        <div class="w-full max-w-md rounded-xl border border-line bg-surface p-5 text-[13.5px] shadow-xl" role="dialog" aria-modal="true" aria-label="{{ __('Overwrite') }}">
            <p class="font-semibold"><x-t text=":part already exists. Overwrite it?"><x-slot:part><span class="font-mono" x-text="asking?.name"></span></x-slot:part></x-t></p>
            <p class="mt-1 text-[13px] text-muted">{{ __('The old file is moved to the trash; it comes back with "Undo".') }}</p>
            <label class="mt-4 flex cursor-pointer items-center gap-2 text-[13px]">
                <input type="checkbox" x-model="askAll" class="size-4 accent-accent">
                <span>{{ __('Use this choice for the remaining conflicts') }}</span>
            </label>
            <div class="mt-4 flex justify-end gap-2">
                <button type="button" @click="answer(false)" class="h-9 rounded-md border border-line px-3.5 text-[13.5px] hover:bg-surface-2">{{ __('Skip') }}</button>
                <button type="button" @click="answer(true)" class="h-9 rounded-md bg-accent px-3.5 text-[13.5px] font-medium text-accent-fg hover:brightness-110">{{ __('Overwrite') }}</button>
            </div>
        </div>
    </div>

    {{-- 编辑器 --}}
    <div x-show="editor.open" x-cloak class="fixed inset-0 z-50 grid place-items-center bg-black/40 p-4" wire:ignore @keydown.escape.window="editor.open && escapeEditor()">
        <form @submit.prevent="save()" @keydown.ctrl.s.prevent="save()" @keydown.meta.s.prevent="save()" @keydown.ctrl.f.prevent="openFind()" @keydown.meta.f.prevent="openFind()"
              class="flex max-h-[calc(100vh-2rem)] min-h-[320px] w-full min-w-[280px] max-w-[calc(100vw-2rem)] resize flex-col overflow-hidden rounded-xl border border-line bg-surface shadow-xl"
              style="width: min(1100px, calc(100vw - 2rem)); height: min(780px, calc(100vh - 2rem));" role="dialog" aria-modal="true" aria-label="{{ __('File editor') }}">
            <div class="flex h-12 shrink-0 items-center gap-3 border-b border-line px-5">
                <h2 class="truncate font-mono text-[14px] font-semibold" x-text="editor.path"></h2>
                <span x-show="editor.dirty" class="shrink-0 text-2xs text-warn">{{ __('Not saved') }}</span>
                <span class="ml-auto hidden shrink-0 text-2xs text-muted sm:inline">{{ __('UTF-8 · Ctrl+S saves · Ctrl+F searches · drag the corner to resize') }}</span>
            </div>
            <div x-show="search.open" x-cloak class="flex shrink-0 items-center gap-2 border-b border-line bg-surface-2/40 px-4 py-2">
                <x-icon name="search" class="shrink-0 text-muted" />
                <input x-ref="find" x-model="search.query" @keydown.enter.prevent="findNext($event.shiftKey)" @keydown.escape.prevent="escapeEditor()" placeholder="{{ __('Search in file') }}" class="h-8 min-w-0 flex-1 rounded-md border border-line bg-surface px-3 text-[13px] outline-none focus:border-accent">
                <span class="w-16 shrink-0 text-right text-2xs text-muted" x-text="search.query ? findMatches().length + ' ' + @js(__('matches')) : ''"></span>
                <button type="button" @click="findNext(true)" class="grid size-8 place-items-center rounded-md border border-line hover:bg-surface-2" title="{{ __('Previous') }}"><x-icon name="arrow-up" /></button>
                <button type="button" @click="findNext()" class="grid size-8 place-items-center rounded-md border border-line hover:bg-surface-2" title="{{ __('Next') }}"><x-icon name="arrow-down" /></button>
            </div>
            <div class="relative min-h-0 flex-1 overflow-hidden bg-surface-2/50 font-mono text-[12.5px] leading-5">
                <pre x-ref="numbers" aria-hidden="true" class="pointer-events-none absolute inset-y-0 left-0 z-[2] w-12 overflow-hidden border-r border-line/60 py-4 pr-2 text-right leading-5 text-muted"><code x-text="lineNumbers()"></code></pre>
                <pre x-ref="highlight" aria-hidden="true" class="pointer-events-none absolute inset-0 overflow-hidden py-4 pr-4 pl-16 leading-5 whitespace-pre"><code x-html="highlight()"></code></pre>
                <label for="editor-text" class="sr-only">{{ __('File contents') }}</label>
                <textarea id="editor-text" x-ref="text" wrap="off" x-model="editor.content" @input="editor.dirty = true" @scroll="syncEditorScroll($event)" @keydown.tab.prevent="tab($event)" spellcheck="false" autocomplete="off" autocapitalize="off"
                          class="absolute inset-0 z-[3] block h-full w-full resize-none overflow-auto bg-transparent py-4 pr-4 pl-16 font-mono text-[12.5px] leading-5 whitespace-pre text-transparent caret-accent outline-none selection:bg-accent/20 selection:text-transparent" style="tab-size: 4"></textarea>
            </div>
            <div class="flex shrink-0 items-center gap-2 border-t border-line px-5 py-3">
                <p x-show="editor.error" x-text="editor.error" class="min-w-0 truncate text-[13px] text-crit"></p>
                <button type="button" @click="close()" class="ml-auto h-9 rounded-md border border-line px-3.5 text-[13.5px] hover:bg-surface-2">{{ __('Turn off') }}</button>
                <button type="submit" :disabled="editor.busy" class="h-9 rounded-md bg-accent px-3.5 text-[13.5px] font-medium text-accent-fg hover:brightness-110 disabled:opacity-50" x-text="editor.busy ? @js(__('Saving…')) : @js(__('Save'))"></button>
            </div>
        </form>
    </div>
</div>
