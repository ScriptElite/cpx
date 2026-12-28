@php
    use App\Models\User;
    use App\Support\When;
    $field = 'h-9 w-full rounded-md border bg-surface px-3 text-[13px] outline-none focus:border-accent';
    $me = auth()->id();
@endphp
<x-settings-page current="settings.admins" :title="__('Administrators')" :description="__('Who manages the server, with which role. Customer sign-ins are under Customers & Plans.')">
    <section class="min-w-0 rounded-xl border border-line bg-surface">
        <div class="flex flex-wrap items-center gap-2 border-b border-line px-5 py-3">
            <button type="button" wire:click="openInvite" class="flex h-9 items-center gap-2 rounded-md bg-accent px-3.5 text-[13.5px] font-medium text-accent-fg hover:brightness-110">
                <x-icon name="user-plus" />{{ __('Add administrator') }}
            </button>
        </div>
        <div class="overflow-x-auto">
            <table class="w-full text-[13.5px] sm:min-w-[640px]">
                <thead>
                    <tr class="border-b border-line text-left text-2xs tracking-[.06em] text-muted uppercase">
                        <th class="py-2.5 pr-3 pl-5 font-medium">{{ __('Name') }}</th>
                        <th class="px-3 py-2.5 font-medium">{{ __('Role') }}</th>
                        <th class="hidden px-3 py-2.5 font-medium md:table-cell">{{ __('Two-step verification') }}</th>
                        <th class="hidden px-3 py-2.5 font-medium sm:table-cell">{{ __('Last sign-in') }}</th>
                        <th class="py-2.5 pr-5 pl-3"></th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-line">
                    @foreach ($admins as $admin)
                        <tr wire:key="admin-{{ $admin->id }}" class="hover:bg-surface-2/60">
                            <td class="py-3 pr-3 pl-5">
                                <span class="font-medium">{{ $admin->name }}</span>
                                @if ($admin->id === $me)
                                    <span class="ml-1.5 rounded bg-accent-soft px-1.5 py-0.5 text-2xs text-accent">{{ __('You') }}</span>
                                @endif
                                <span class="block font-mono text-[12.5px] text-muted">{{ $admin->email }}</span>
                            </td>
                            <td class="px-3 py-3 whitespace-nowrap">{{ User::ROLES[$admin->adminRole()][0] }}</td>
                            <td class="hidden px-3 py-3 md:table-cell">
                                <x-status-badge :status="$admin->hasTwoFactor() ? new \App\Support\Badge(__('On'), 'ok') : new \App\Support\Badge(__('Off'), 'muted')" />
                            </td>
                            <td class="num hidden px-3 py-3 whitespace-nowrap text-muted sm:table-cell">
                                @if ($admin->isInvited())
                                    <span class="text-info">{{ __('Invitation pending') }}</span>
                                @else
                                    {{ When::withTime($admin->last_login_at) }}
                                @endif
                            </td>
                            <td class="py-3 pr-5 pl-3 text-right whitespace-nowrap">
                                @if ($admin->id !== $me)
                                    @if ($admin->isInvited())
                                        <button type="button" wire:click="reinvite({{ $admin->id }})" class="text-[13px] text-accent hover:underline">{{ __('New link') }}</button>
                                    @endif
                                    @if ($admin->hasTwoFactor())
                                        <button type="button" wire:click="resetTwoFactor({{ $admin->id }})" wire:confirm="{{ __('Turn off two-step verification for :name? If they lost their phone, they set it up again at their next sign-in.', ['name' => $admin->name]) }}" class="ml-3 text-[13px] text-accent hover:underline">{{ __('Reset 2FA') }}</button>
                                    @endif
                                    <button type="button" wire:click="openEdit({{ $admin->id }})" class="ml-3 text-[13px] text-accent hover:underline">{{ __('Change role') }}</button>
                                    <button type="button" wire:click="confirmRemove({{ $admin->id }})" class="ml-3 text-[13px] text-crit hover:underline">{{ __('Remove') }}</button>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        <div class="space-y-1 border-t border-line px-5 py-3 text-2xs text-muted">
            @foreach (User::ROLES as [$label, $help])
                <p><span class="font-medium text-fg">{{ $label }}:</span> {{ $help }}</p>
            @endforeach
        </div>
    </section>

    {{-- 添加管理员 --}}
    <x-modal :title="__('Add administrator')" show="inviting">
        <form wire:submit="invite">
            <h2 class="flex h-12 items-center border-b border-line px-5 text-[14.5px] font-semibold">{{ __('Add administrator') }}</h2>
            <div class="space-y-4 p-5 text-[13.5px]">
                <div class="grid items-start gap-x-4 gap-y-1.5 sm:grid-cols-[7rem_minmax(0,1fr)]">
                    <label for="admin-email" class="sm:pt-2">{{ __('Email') }}</label>
                    <div>
                        <input id="admin-email" type="email" wire:model="email" required autocomplete="off" spellcheck="false" placeholder="{{ __('alex@example.com') }}" class="{{ $field }} font-mono {{ $errors->has('email') ? 'border-crit' : 'border-line' }}">
                        @error('email') <p class="mt-1.5 text-[13px] text-crit">{{ $message }}</p> @enderror
                    </div>

                    <label for="admin-name" class="mt-2.5 sm:mt-0 sm:pt-2">{{ __('Name') }}</label>
                    <div>
                        <input id="admin-name" wire:model="name" maxlength="100" placeholder="{{ __('optional; they can enter it themselves') }}" class="{{ $field }} {{ $errors->has('name') ? 'border-crit' : 'border-line' }}">
                        @error('name') <p class="mt-1.5 text-[13px] text-crit">{{ $message }}</p> @enderror
                    </div>

                    <span class="mt-2.5 sm:mt-0 sm:pt-1">{{ __('Role') }}</span>
                    <div class="space-y-2">
                        @foreach (User::ROLES as $key => [$label, $help])
                            <label class="flex items-start gap-2.5">
                                <input type="radio" wire:model="role" value="{!! e($key) !!}" class="mt-0.5 size-4 accent-accent">
                                <span>{{ $label }}<span class="block text-2xs text-muted">{{ $help }}</span></span>
                            </label>
                        @endforeach
                        @error('role') <p class="text-[13px] text-crit">{{ $message }}</p> @enderror
                    </div>
                </div>
                <p class="text-2xs text-muted">{{ __('An invitation link is created (valid for :days days). The person sets their own password. If the panel\'s email sending is set up, the link is also emailed.', ['days' => \App\Http\Controllers\Auth\InvitationController::DAYS]) }}</p>
            </div>
            <div class="flex justify-end gap-2 border-t border-line px-5 py-3">
                <button type="button" wire:click="$set('inviting', false)" class="h-9 rounded-md border border-line px-3.5 text-[13.5px] hover:bg-surface-2">{{ __('Cancel') }}</button>
                <button type="submit" class="h-9 rounded-md bg-accent px-3.5 text-[13.5px] font-medium text-accent-fg hover:brightness-110">{{ __('Invite') }}</button>
            </div>
        </form>
    </x-modal>

    {{-- 修改角色 --}}
    @php $editing = $editId ? $admins->firstWhere('id', $editId) : null; @endphp
    <div x-data x-show="$wire.editId !== null" x-cloak class="fixed inset-0 z-50 grid place-items-center bg-black/40 p-4" @keydown.escape.window="$wire.editId = null">
        <form wire:submit="saveRole" class="w-full max-w-md rounded-xl border border-line bg-surface shadow-xl" role="dialog" aria-modal="true" aria-label="{{ __('Change role') }}">
            <h2 class="flex h-12 items-center border-b border-line px-5 text-[14.5px] font-semibold">{{ __(':name · role', ['name' => $editing?->name]) }}</h2>
            <div class="space-y-2 p-5 text-[13.5px]">
                @foreach (User::ROLES as $key => [$label, $help])
                    <label class="flex items-start gap-2.5">
                        <input type="radio" wire:model="editRole" value="{!! e($key) !!}" class="mt-0.5 size-4 accent-accent">
                        <span>{{ $label }}<span class="block text-2xs text-muted">{{ $help }}</span></span>
                    </label>
                @endforeach
                @error('editRole') <p class="text-[13px] text-crit">{{ $message }}</p> @enderror
            </div>
            <div class="flex justify-end gap-2 border-t border-line px-5 py-3">
                <button type="button" wire:click="$set('editId', null)" class="h-9 rounded-md border border-line px-3.5 text-[13.5px] hover:bg-surface-2">{{ __('Cancel') }}</button>
                <button type="submit" class="h-9 rounded-md bg-accent px-3.5 text-[13.5px] font-medium text-accent-fg hover:brightness-110">{{ __('Save') }}</button>
            </div>
        </form>
    </div>

    {{-- 移除 --}}
    @php $removing = $removingId ? $admins->firstWhere('id', $removingId) : null; @endphp
    <div x-data x-show="$wire.removingId !== null" x-cloak class="fixed inset-0 z-50 grid place-items-center bg-black/40 p-4" @keydown.escape.window="$wire.removingId = null">
        <div class="w-full max-w-md rounded-xl border border-line bg-surface p-5 text-[13.5px] shadow-xl" role="dialog" aria-modal="true" aria-label="{{ __('Remove administrator') }}">
            <p class="font-semibold">{{ __('Uninstall :name?', ['name' => $removing?->name]) }}</p>
            <p class="mt-1 text-[13px] text-muted">{{ __('Their open sessions are signed out at once and they cannot sign in again. What they did stays in the Activity log. You can undo it within :undo_minutes minutes.', ['undo_minutes' => \App\Services\Settings\Administrators::UNDO_MINUTES]) }}</p>
            <div class="mt-4 flex justify-end gap-2">
                <button type="button" wire:click="$set('removingId', null)" class="h-9 rounded-md border border-line px-3.5 text-[13.5px] hover:bg-surface-2">{{ __('Cancel') }}</button>
                <button type="button" wire:click="remove" class="h-9 rounded-md bg-crit px-3.5 text-[13.5px] font-medium text-on-crit">{{ __('Remove') }}</button>
            </div>
        </div>
    </div>

    {{-- 邀请链接仅显示一次 --}}
    @if ($invitation)
        <div x-data class="fixed inset-0 z-50 grid place-items-center bg-black/40 p-4" @keydown.escape.window="$wire.set('invitation', null)">
            <div class="w-full max-w-lg rounded-xl border border-line bg-surface shadow-xl" role="dialog" aria-modal="true" aria-label="{{ __('Invitation link') }}">
                <h2 class="flex h-12 items-center border-b border-line px-5 text-[14.5px] font-semibold">{{ __('Invitation link') }}</h2>
                <div class="space-y-3 p-5 text-[13.5px]">
                    <p>{{ $invitation['mailed'] ? __('The link was sent to :email. If it does not arrive, pass on this link yourself:', ['email' => $invitation['email']]) : __('Pass this link to the owner of :email:', ['email' => $invitation['email']]) }}</p>
                    <div class="flex items-center gap-2 rounded-lg border border-line px-3 py-2">
                        <span class="min-w-0 flex-1 truncate font-mono text-[12.5px]">{{ $invitation['link'] }}</span>
                        <button type="button" x-data="{ done: false }" @click="navigator.clipboard.writeText(@js($invitation['link'])); done = true; setTimeout(() => done = false, 1500)" class="shrink-0 text-[12.5px] text-accent hover:underline">
                            <span x-show="!done">{{ __('Copy') }}</span><span x-show="done" x-cloak>{{ __('Copied') }}</span>
                        </button>
                    </div>
                    <p class="text-2xs text-muted">{{ __('The link is shown only now and is valid for :days days. If needed, create a new one from the list.', ['days' => \App\Http\Controllers\Auth\InvitationController::DAYS]) }}</p>
                </div>
                <div class="flex justify-end border-t border-line px-5 py-3">
                    <button type="button" wire:click="$set('invitation', null)" class="h-9 rounded-md bg-accent px-3.5 text-[13.5px] font-medium text-accent-fg hover:brightness-110">{{ __('OK') }}</button>
                </div>
            </div>
        </div>
    @endif
</x-settings-page>
