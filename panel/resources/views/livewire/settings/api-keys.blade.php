@php
    use App\Livewire\Settings\ApiKeyIndex;
    use App\Models\ApiKey;
    use App\Support\When;
    $field = 'h-9 w-full rounded-md border bg-surface px-3 text-[13px] outline-none focus:border-accent';
@endphp
<x-settings-page current="settings.api" :title="__('API keys')" :description="__('Your billing system, scripts or monitoring tool use the panel with these keys. A key acts on behalf of the full administrator who created it.')">
    <section class="min-w-0 rounded-xl border border-line bg-surface">
        <div class="flex flex-wrap items-center gap-2 border-b border-line px-5 py-3">
            <button type="button" wire:click="openCreate" class="flex h-9 items-center gap-2 rounded-md bg-accent px-3.5 text-[13.5px] font-medium text-accent-fg hover:brightness-110">
                <x-icon name="plus" />{{ __('Create key') }}
            </button>
            <span class="ml-auto font-mono text-[12.5px] text-muted">{{ $baseUrl }}</span>
        </div>
        <div class="overflow-x-auto">
            <table class="w-full text-[13.5px] sm:min-w-[680px]">
                <thead>
                    <tr class="border-b border-line text-left text-2xs tracking-[.06em] text-muted uppercase">
                        <th class="py-2.5 pr-3 pl-5 font-medium">{{ __('Name') }}</th>
                        <th class="px-3 py-2.5 font-medium">{{ __('Privileges') }}</th>
                        <th class="hidden px-3 py-2.5 font-medium md:table-cell">{{ __('Last used') }}</th>
                        <th class="hidden px-3 py-2.5 font-medium sm:table-cell">{{ __('Valid until') }}</th>
                        <th class="py-2.5 pr-5 pl-3"></th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-line">
                    @forelse ($keys as $key)
                        <tr wire:key="key-{{ $key->id }}" @class(['hover:bg-surface-2/60', 'text-muted' => ! $key->isUsable()])>
                            <td class="py-3 pr-3 pl-5">
                                <span class="font-medium">{{ $key->name }}</span>
                                <span class="block font-mono text-[12.5px] text-muted">{{ $key->prefix }}…</span>
                                <span class="block text-2xs text-muted">{{ $key->user?->name ?? __('Removed administrator') }}@if ($key->allowed_ips) <x-t text="· only :allowed_ips"><x-slot:allowed_ips><span class="font-mono">{{ implode(', ', $key->allowed_ips) }}</span></x-slot:allowed_ips></x-t>@endif</span>
                            </td>
                            <td class="px-3 py-3 whitespace-nowrap">{{ $key->scopeName() }}</td>
                            <td class="num hidden px-3 py-3 whitespace-nowrap text-muted md:table-cell">
                                @if ($key->last_used_at)
                                    {{ When::withTime($key->last_used_at) }}
                                    <span class="block font-mono text-[12.5px]">{{ $key->last_used_ip }}</span>
                                @else
                                    {{ __('Never used') }}
                                @endif
                            </td>
                            <td class="hidden px-3 py-3 whitespace-nowrap sm:table-cell">
                                @if ($key->revoked_at)
                                    <x-status-badge :status="new \App\Support\Badge(__('Revoked'), 'muted')" />
                                @elseif ($key->expires_at?->isPast())
                                    <x-status-badge :status="new \App\Support\Badge(__('Expired'), 'warn')" />
                                @elseif ($key->expires_at)
                                    <span class="num text-muted">{{ __('Until :expires_at', ['expires_at' => When::short($key->expires_at)]) }}</span>
                                @else
                                    <span class="text-muted">{{ __('No expiry') }}</span>
                                @endif
                            </td>
                            <td class="py-3 pr-5 pl-3 text-right whitespace-nowrap">
                                @if (! $key->revoked_at)
                                    <button type="button" wire:click="confirmRevoke({{ $key->id }})" class="text-[13px] text-crit hover:underline">{{ __('Revoke') }}</button>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="5" class="px-5 py-10 text-center">
                                <p class="font-medium">{{ __('No API keys yet') }}</p>
                                <p class="mt-1 text-[13px] text-muted">{{ __('Create a key to manage sites, customers and DNS records from another system.') }}</p>
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="space-y-1 border-t border-line px-5 py-3 text-2xs text-muted">
            <p><x-t text="Requests are sent with the :part header. :per_minute requests a minute per key. Write requests show up in the Activity log as &quot;API&quot;." :with="['per_minute' => \App\Services\Settings\ApiKeys::PER_MINUTE]"><x-slot:part><span class="font-mono">{{ __('Authorization: Bearer <key>') }}</span></x-slot:part></x-t></p>
            <p><x-t text="Endpoints: :part"><x-slot:part><span class="font-mono">GET /server · GET|POST /sites · GET|DELETE /sites/{{ '{'.__('domain').'}' }} · GET|POST /customers · POST /customers/{id}/suspend · GET /packages · GET /dns/zones · POST /dns/zones/{{ '{'.__('domain').'}' }}/records</span></x-slot:part></x-t></p>
        </div>
        <div class="border-t border-line px-5 py-3 text-2xs text-muted">
            <x-t text="The command line needs no key: the cpx tool, installed with :install, signs in with :login, the sign-in is approved in the browser and works with the person's own rights. These sessions are listed on each person's Account security page."><x-slot:install><span class="font-mono break-all text-fg">curl -fsSL {{ $installUrl }} | sh</span></x-slot:install><x-slot:login><span class="font-mono text-fg">cpx login</span></x-slot:login></x-t>
        </div>
    </section>

    {{-- 创建密钥 --}}
    <x-modal :title="__('Create key')" show="creating">
        <form wire:submit="create">
            <h2 class="flex h-12 items-center border-b border-line px-5 text-[14.5px] font-semibold">{{ __('Create key') }}</h2>
            <div class="space-y-4 p-5 text-[13.5px]">
                <div class="grid items-start gap-x-4 gap-y-1.5 sm:grid-cols-[7rem_minmax(0,1fr)]">
                    <label for="key-name" class="sm:pt-2">{{ __('Name') }}</label>
                    <div>
                        <input id="key-name" wire:model="name" maxlength="80" required placeholder="{{ __('Billing system') }}" class="{{ $field }} {{ $errors->has('name') ? 'border-crit' : 'border-line' }}">
                        @error('name') <p class="mt-1.5 text-[13px] text-crit">{{ $message }}</p> @enderror
                    </div>

                    <span class="mt-2.5 sm:mt-0 sm:pt-1">{{ __('Privileges') }}</span>
                    <div class="space-y-2">
                        @foreach (ApiKey::SCOPES as $key => [$label, $help])
                            <label class="flex items-start gap-2.5">
                                <input type="radio" wire:model="scope" value="{{ $key }}" class="mt-0.5 size-4 accent-accent">
                                <span>{{ $label }}<span class="block text-2xs text-muted">{{ $help }}</span></span>
                            </label>
                        @endforeach
                    </div>

                    <label for="key-expires" class="mt-2.5 sm:mt-0 sm:pt-2">{{ __('Valid until') }}</label>
                    <select id="key-expires" wire:model="expires" class="{{ $field }} border-line sm:w-40">
                        @foreach (ApiKeyIndex::EXPIRY as $days => $label)
                            <option value="{{ $days }}">{{ $label }}</option>
                        @endforeach
                    </select>

                    <label for="key-ips" class="mt-2.5 sm:mt-0 sm:pt-2">{{ __('Allowed IPs') }}</label>
                    <div>
                        <input id="key-ips" wire:model="ips" spellcheck="false" autocomplete="off" placeholder="{{ __('empty: from anywhere') }}" class="{{ $field }} font-mono {{ $errors->has('ips') ? 'border-crit' : 'border-line' }}">
                        @error('ips')
                            <p class="mt-1.5 text-[13px] text-crit">{{ $message }}</p>
                        @else
                            <p class="mt-1.5 text-2xs text-muted">{{ __('Separate with commas; ranges work too, for example 203.0.113.0/24.') }}</p>
                        @enderror
                    </div>
                </div>
            </div>
            <div class="flex justify-end gap-2 border-t border-line px-5 py-3">
                <button type="button" wire:click="$set('creating', false)" class="h-9 rounded-md border border-line px-3.5 text-[13.5px] hover:bg-surface-2">{{ __('Cancel') }}</button>
                <button type="submit" class="h-9 rounded-md bg-accent px-3.5 text-[13.5px] font-medium text-accent-fg hover:brightness-110">{{ __('Create') }}</button>
            </div>
        </form>
    </x-modal>

    {{-- 吊销 --}}
    @php $revoking = $revokingId ? $keys->firstWhere('id', $revokingId) : null; @endphp
    <div x-data x-show="$wire.revokingId !== null" x-cloak class="fixed inset-0 z-50 grid place-items-center bg-black/40 p-4" @keydown.escape.window="$wire.revokingId = null">
        <div class="w-full max-w-md rounded-xl border border-line bg-surface p-5 text-[13.5px] shadow-xl" role="dialog" aria-modal="true" aria-label="{{ __('Revoke key') }}">
            <p class="font-semibold">{{ __('Revoke :name?', ['name' => $revoking?->name]) }}</p>
            <p class="mt-1 text-[13px] text-muted">{{ __('Systems using this key lose access at once. You can undo it within :undo_minutes minutes.', ['undo_minutes' => \App\Services\Settings\ApiKeys::UNDO_MINUTES]) }}</p>
            <div class="mt-4 flex justify-end gap-2">
                <button type="button" wire:click="$set('revokingId', null)" class="h-9 rounded-md border border-line px-3.5 text-[13.5px] hover:bg-surface-2">{{ __('Cancel') }}</button>
                <button type="button" wire:click="revoke" class="h-9 rounded-md bg-crit px-3.5 text-[13.5px] font-medium text-on-crit">{{ __('Revoke') }}</button>
            </div>
        </div>
    </div>

    {{-- 新密钥仅显示一次 --}}
    @if ($created)
        <div x-data class="fixed inset-0 z-50 grid place-items-center bg-black/40 p-4" @keydown.escape.window="$wire.set('created', null)">
            <div class="w-full max-w-lg rounded-xl border border-line bg-surface shadow-xl" role="dialog" aria-modal="true" aria-label="{{ __('New API key') }}">
                <h2 class="flex h-12 items-center border-b border-line px-5 text-[14.5px] font-semibold">{{ $created['name'] }}</h2>
                <div class="space-y-3 p-5 text-[13.5px]">
                    <p>{{ __('Copy the key now and keep it somewhere safe:') }}</p>
                    <div class="flex items-center gap-2 rounded-lg border border-line px-3 py-2">
                        <span class="min-w-0 flex-1 truncate font-mono text-[12.5px]">{{ $created['key'] }}</span>
                        <button type="button" x-data="{ done: false }" @click="navigator.clipboard.writeText(@js($created['key'])); done = true; setTimeout(() => done = false, 1500)" class="shrink-0 text-[12.5px] text-accent hover:underline">
                            <span x-show="!done">{{ __('Copy') }}</span><span x-show="done" x-cloak>{{ __('Copied') }}</span>
                        </button>
                    </div>
                    <p class="text-2xs text-muted">{{ __('It is not shown again; if you lose it, revoke it and create a new one.') }}</p>
                    <pre class="overflow-x-auto rounded-lg bg-surface-2 p-3 font-mono text-[12px]">{{ __('curl -H "Authorization: Bearer :key" :base_url/sites', ['key' => \Illuminate\Support\Str::limit($created['key'], 14, '…'), 'base_url' => $baseUrl]) }}</pre>
                </div>
                <div class="flex justify-end border-t border-line px-5 py-3">
                    <button type="button" wire:click="$set('created', null)" class="h-9 rounded-md bg-accent px-3.5 text-[13.5px] font-medium text-accent-fg hover:brightness-110">{{ __('OK') }}</button>
                </div>
            </div>
        </div>
    @endif
</x-settings-page>
