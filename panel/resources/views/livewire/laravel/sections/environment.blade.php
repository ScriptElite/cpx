@php
    use App\Services\Laravel\EnvFile;
    $btn = 'flex h-9 items-center gap-2 rounded-md border border-line bg-surface px-3.5 text-[13.5px] hover:bg-surface-2';
    $input = 'h-8 w-full rounded-md border bg-surface px-2.5 text-[13px] outline-none focus:border-accent';
@endphp
<form wire:submit="save" x-data="{ q: '' }">
    @if ($agentError)
        <p class="border-b border-line bg-crit-soft/40 px-5 py-2.5 text-[13px] text-crit">{{ $agentError }}</p>
    @endif
    @if ($original === null)
        <p class="px-5 py-6 text-[13.5px] text-muted">{{ __('.env could not be read.') }}</p>
    @else
        @if ($mailProblems)
            <div class="flex flex-wrap items-start gap-3 border-b border-line bg-warn-soft/40 px-5 py-3 text-[13px]">
                <x-icon name="mail" class="mt-0.5 shrink-0 text-warn" />
                <div class="min-w-56 flex-1">
                    <p class="font-medium">{{ __('The application cannot send mail from this server') }}</p>
                    <ul class="mt-0.5 list-disc pl-4 text-muted">
                        @foreach ($mailProblems as $problem)
                            <li>{{ $problem }}</li>
                        @endforeach
                    </ul>
                    <p class="mt-1 text-2xs text-muted"><x-t text="On this server, mail is sent only by logging in with a mailbox: server :host, port :port (STARTTLS), the mailbox's address as username."><x-slot:host><span class="font-mono">{{ $mailHost }}</span></x-slot:host><x-slot:port><span class="font-mono">587</span></x-slot:port></x-t></p>
                </div>
                <button type="button" wire:click="openMail" class="h-8 shrink-0 rounded-md bg-accent px-3 text-[13px] font-medium text-accent-fg hover:brightness-110">{{ __('Connect a mailbox') }}</button>
            </div>
        @endif
        <div class="flex flex-wrap items-center gap-2 border-b border-line px-5 py-3">
            @if ($mode === 'rows')
                <button type="button" wire:click="addRow" class="{{ $btn }}"><x-icon name="plus" />{{ __('Add variable') }}</button>
            @endif
            @if ($example !== null)
                <button type="button" wire:click="$toggle('comparing')" class="{{ $btn }}"><x-icon name="git-compare" />{{ __('Compare with .env.example') }}
                    @if (count($diff['missing']))<span class="rounded-full bg-warn-soft px-1.5 text-2xs font-medium text-warn">{{ count($diff['missing']) }}</span>@endif
                </button>
            @endif
            <button type="button" wire:click="$set('showingHistory', true)" class="{{ $btn }}"><x-icon name="history" />{{ __('History') }}</button>
            {{-- Redis: 由站点级实例驱动。状态：未开站点 Redis / 已写入 .env / 站点已开但 .env 未同步 / .env 连的外部 Redis --}}
            @if ($redisStatus['site_enabled'])
                @if ($redisStatus['external'])
                    <span class="inline-flex h-9 items-center gap-1.5 text-[13px] text-muted" title="{{ __('This .env points to an external Redis server. The site also has its own local instance on :port.', ['port' => $redisStatus['site_port']]) }}"><x-icon name="external-link" class="size-3.5" />{{ __('External Redis') }} <span class="font-mono">{{ $redisStatus['env_host'] }}</span></span>
                @elseif ($redisStatus['env_matched'])
                    <span class="inline-flex h-9 items-center gap-1.5 text-[13px] text-muted"><x-icon name="zap" class="size-3.5" />{{ __('Redis') }} <span class="font-mono">127.0.0.1:{{ $redisStatus['site_port'] }}</span></span>
                @else
                    <span class="inline-flex h-9 items-center gap-1.5 text-[13px] text-warn"><x-icon name="info" class="size-3.5" />{{ __('Site Redis not in .env yet') }}</span>
                @endif
                @if ($redisStatus['can_write'])
                    <button type="button" wire:click="writeSiteRedisToEnv" wire:loading.attr="disabled" wire:target="writeSiteRedisToEnv" class="{{ $btn }}"><x-icon name="refresh-cw" />{{ $redisStatus['external'] ? __('Switch to site Redis') : __('Copy site Redis to .env') }}</button>
                @endif
            @elseif ($redisStatus['can_write'])
                <a href="{{ route('sites.redis', $app->site_id) }}" class="{{ $btn }}"><x-icon name="zap" />{{ __('Open site Redis') }}</a>
            @endif
            @if ($canCreateDatabase)
                <button type="button" wire:click="createDatabase" wire:loading.attr="disabled" wire:target="createDatabase" class="{{ $btn }}"><x-icon name="database" />{{ __('Create and connect a database') }}</button>
            @endif
            <div class="inline-flex rounded-md border border-line p-0.5 text-[13px]" role="tablist" aria-label="{{ __('View') }}">
                @foreach (['rows' => __('Table'), 'text' => __('Text')] as $key => $label)
                    <button type="button" role="tab" wire:click="$set('mode', '{!! $key !!}')" aria-selected="{{ $mode === $key ? 'true' : 'false' }}"
                            class="h-7 rounded px-2.5 {{ $mode === $key ? 'bg-accent-soft font-medium text-accent' : 'text-muted hover:text-fg' }}">{{ $label }}</button>
                @endforeach
            </div>
            @if ($mode === 'rows')
                <label class="relative ml-auto w-full sm:w-56">
                    <span class="sr-only">{{ __('Search variables') }}</span>
                    <x-icon name="search" class="absolute top-1/2 left-3 -translate-y-1/2 text-muted" />
                    <input type="search" x-model="q" placeholder="{{ __('Search') }}" class="h-9 w-full rounded-md border border-transparent bg-surface-2 pr-3 pl-9 text-[13.5px] outline-none focus:border-accent focus:bg-surface">
                </label>
            @endif
        </div>

        @if ($missing)
            <p class="border-b border-line bg-warn-soft/40 px-5 py-2.5 text-[13px]"><x-t text="The application has no :part file. It is created when you save."><x-slot:part><span class="font-mono">.env</span></x-slot:part></x-t></p>
        @endif

        @if ($comparing && $example !== null)
            <div class="space-y-1 border-b border-line bg-warn-soft/40 px-5 py-3 text-[13px]">
                @if ($diff['missing'] === [] && $diff['extra'] === [])
                    <p>{{ __('.env and .env.example contain the same variables.') }}</p>
                @endif
                @if ($diff['missing'])
                    <p><span class="font-medium">{{ __('Missing in .env:') }}</span> <span class="font-mono">{{ implode(', ', $diff['missing']) }}</span>
                        @if ($mode === 'rows')<button type="button" wire:click="addMissing" class="ml-1 text-accent hover:underline">{{ __('Add with the .env.example values') }}</button>@endif</p>
                @endif
                @if ($diff['extra'])
                    <p class="text-muted"><x-t text=":part :extra (remember to add it to the .env.example file)"><x-slot:part><span class="font-medium text-fg">{{ __('Only in .env:') }}</span></x-slot:part><x-slot:extra><span class="font-mono">{{ implode(', ', $diff['extra']) }}</span></x-slot:extra></x-t></p>
                @endif
            </div>
        @endif

        @if ($mode === 'rows')
            <div class="relative overflow-x-auto">
                <table class="w-full min-w-[560px] text-[13px]">
                    <thead>
                        <tr class="border-b border-line text-left text-2xs tracking-[.06em] text-muted uppercase">
                            <th class="w-[38%] py-2.5 pr-3 pl-5 font-medium">{{ __('Key') }}</th>
                            <th class="px-3 py-2.5 font-medium">{{ __('Value') }}</th>
                            <th class="px-3"></th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-line font-mono">
                        @forelse ($rows as $i => $row)
                            @php $secret = EnvFile::isSecret($row['key']); @endphp
                            <tr wire:key="env-{{ $i }}" x-show="! q || @js(strtolower($row['key'])).includes(q.toLowerCase())">
                                <td class="py-2 pr-3 pl-5">
                                    <input wire:model="rows.{{ $i }}.key" aria-label="{{ __('Key') }}" placeholder="{{ __('NEW_KEY') }}" spellcheck="false" class="{{ $input }} uppercase {{ $errors->has('rows.'.$i.'.key') ? 'border-crit' : 'border-line' }}">
                                    @error('rows.'.$i.'.key')<p class="mt-1 font-sans text-2xs text-crit">{{ $message }}</p>@enderror
                                </td>
                                <td class="px-3 py-2">
                                    <div class="flex items-center gap-2" x-data="{ shown: false }">
                                        <input wire:model="rows.{{ $i }}.value" @if ($secret) :type="shown ? 'text' : 'password'" type="password" autocomplete="off" @endif aria-label="{{ __(':key value', ['key' => $row['key']]) }}" spellcheck="false" class="{{ $input }} min-w-0 border-line">
                                        @if ($secret)
                                            <button type="button" @click="shown = ! shown" :aria-label="shown ? @js(__('Hide')) : @js(__('Show'))" class="text-muted hover:text-fg"><x-icon name="eye" x-show="! shown" /><x-icon name="eye-off" x-show="shown" x-cloak /></button>
                                        @endif
                                    </div>
                                </td>
                                <td class="px-3 py-2 text-right font-sans"><button type="button" wire:click="removeRow({{ $i }})" class="text-[13px] text-muted hover:text-crit">{{ __('Delete') }}</button></td>
                            </tr>
                        @empty
                            <tr><td colspan="3" class="px-5 py-8 text-center font-sans text-muted">{{ __('No variables.') }}</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        @else
            <div class="p-5">
                <textarea wire:model="text" rows="22" spellcheck="false" aria-label=".env"
                          class="w-full rounded-md border border-line bg-surface-2 p-3 font-mono text-[12.5px] outline-none focus:border-accent"></textarea>
                @error('text')<p class="mt-1 text-[13px] text-crit">{{ $message }}</p>@enderror
            </div>
        @endif

        <div class="flex flex-wrap items-center gap-2 border-t border-line px-5 py-3">
            <button type="submit" wire:loading.attr="disabled" wire:target="save" class="h-9 rounded-md bg-accent px-3.5 text-[13.5px] font-medium text-accent-fg hover:brightness-110 disabled:opacity-40">{{ __('Save') }}</button>
            <button type="button" wire:click="load" class="h-9 rounded-md border border-line px-3.5 text-[13.5px] hover:bg-surface-2">{{ __('Cancel') }}</button>
            <span class="text-2xs text-muted"><x-t text="Secret values are masked. When you save, the previous state is written to the history; if the application caches its configuration, :command is refreshed and the queue workers restart."><x-slot:command><span class="font-mono">config:cache</span></x-slot:command></x-t></span>
        </div>
    @endif

    {{-- 连接邮箱 --}}
    <x-modal :title="__('Connect a mailbox')" show="settingMail">
        <h2 class="flex h-12 items-center border-b border-line px-5 text-[14.5px] font-semibold">{{ __('Connect a mailbox') }}</h2>
        @if ($mailboxes === [])
            <div class="space-y-2 px-5 py-4 text-[13.5px]">
                <p><x-t text=":domain has no mailbox yet. Open one first (for example :address), then come back here."><x-slot:domain><span class="font-mono">{{ $app->site->domain }}</span></x-slot:domain><x-slot:address><span class="font-mono">{{ 'noreply@'.$app->site->domain }}</span></x-slot:address></x-t></p>
                <a href="{{ $app->site->mailDomain ? route('mail.show', $app->site->mailDomain) : route('mail.index') }}" wire:navigate class="inline-flex items-center gap-1.5 text-accent hover:underline"><x-icon name="mail" class="size-3.5" />{{ __('Open a mailbox') }}</a>
            </div>
            <div class="flex justify-end border-t border-line px-5 py-3">
                <button type="button" wire:click="$set('settingMail', false)" class="h-9 rounded-md border border-line px-3.5 text-[13.5px] hover:bg-surface-2">{{ __('Turn off') }}</button>
            </div>
        @else
            {{-- 位于页面表单内部，因此不单独建表单。 --}}
            <div>
                <div class="space-y-4 px-5 py-4 text-[13.5px]">
                    <label class="block">
                        <span class="mb-1 block font-medium">{{ __('Mailbox') }}</span>
                        <select wire:model="mailboxId" class="h-9 w-full rounded-md border border-line bg-surface px-2.5 font-mono text-[13px] outline-none focus:border-accent">
                            @foreach ($mailboxes as $box)
                                <option value="{{ $box->id }}">{{ $box->address() }}</option>
                            @endforeach
                        </select>
                        @error('mailboxId')<span class="mt-1 block text-[13px] text-crit">{{ $message }}</span>@enderror
                    </label>
                    <label class="block">
                        <span class="mb-1 block font-medium">{{ __('Its password') }}</span>
                        <input type="password" wire:model="mailPassword" wire:keydown.enter.prevent="saveMail" autocomplete="off" class="h-9 w-full rounded-md border bg-surface px-2.5 text-[13px] outline-none focus:border-accent {{ $errors->has('mailPassword') ? 'border-crit' : 'border-line' }}">
                        @error('mailPassword')<span class="mt-1 block text-[13px] text-crit">{{ $message }}</span>@enderror
                    </label>
                    <p class="text-2xs text-muted"><x-t text="This writes :values to .env; the sender becomes the mailbox's address. The previous version stays in the history."><x-slot:values><span class="font-mono">MAIL_MAILER=smtp, MAIL_HOST={{ $mailHost }}, MAIL_PORT=587, MAIL_USERNAME, MAIL_PASSWORD</span></x-slot:values></x-t></p>
                </div>
                <div class="flex justify-end gap-2 border-t border-line px-5 py-3">
                    <button type="button" wire:click="$set('settingMail', false)" class="h-9 rounded-md border border-line px-3.5 text-[13.5px] hover:bg-surface-2">{{ __('Cancel') }}</button>
                    <button type="button" wire:click="saveMail" wire:loading.attr="disabled" wire:target="saveMail" class="h-9 rounded-md bg-accent px-3.5 text-[13.5px] font-medium text-accent-fg hover:brightness-110 disabled:opacity-40">{{ __('Write to .env') }}</button>
                </div>
            </div>
        @endif
    </x-modal>

    {{-- 历史 --}}
    <x-modal :title="__('.env history')" show="showingHistory">
        <h2 class="flex h-12 items-center border-b border-line px-5 text-[14.5px] font-semibold">{{ __('.env history') }}</h2>
        <ul class="scroll-thin max-h-96 divide-y divide-line overflow-y-auto px-5 text-[13.5px]">
            @forelse ($history as $v)
                <li wire:key="envv-{{ $v->id }}" class="flex items-center gap-3 py-3">
                    <div class="min-w-0">
                        <p class="truncate">{{ $v->summary }}</p>
                        <p class="text-2xs text-muted">{{ \App\Support\When::withTime($v->created_at) }}@if ($v->user_name) · {{ $v->user_name }}@endif</p>
                    </div>
                    <button type="button" wire:click="restore({{ $v->id }})" wire:confirm="{{ __('Restore the .env from before this change?') }}" class="ml-auto shrink-0 text-[13px] text-accent hover:underline">{{ __('Return to before') }}</button>
                </li>
            @empty
                <li class="py-6 text-center text-muted">{{ __('Nothing has been saved from the panel yet.') }}</li>
            @endforelse
        </ul>
        <div class="flex justify-end border-t border-line px-5 py-3">
            <button type="button" wire:click="$set('showingHistory', false)" class="h-9 rounded-md border border-line px-3.5 text-[13.5px] hover:bg-surface-2">{{ __('Turn off') }}</button>
        </div>
    </x-modal>
</form>
