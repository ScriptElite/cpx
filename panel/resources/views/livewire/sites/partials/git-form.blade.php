{{-- Git 部署的仓库字段，用于连接和设置。$hasToken：已保存访问令牌。$picker（仅连接时）：从已连接账户的列表中选择仓库；$hosts：已配置的 Git 主机。 --}}
@php
    $field = 'h-9 w-full rounded-md border bg-surface px-3 text-[13px] outline-none focus:border-accent';
    $hasToken = $hasToken ?? false;
    $picker = $picker ?? null;
    $hosts = $hosts ?? [];
    $chip = 'flex h-8 cursor-pointer items-center gap-2 rounded-md border border-line px-3 text-[13px] has-[:checked]:border-accent has-[:checked]:bg-accent-soft/40';
    $check = 'size-4 accent-[rgb(var(--accent))]';
@endphp
<div class="grid items-start gap-x-4 gap-y-1.5 sm:grid-cols-[11rem_minmax(0,1fr)]">
    @if ($hosts)
        <span class="sm:pt-1.5">{{ __('Repository') }}</span>
        <div class="mb-1 flex flex-wrap gap-2">
            @foreach ($hosts as $key => $label)
                <label class="{{ $chip }}"><input type="radio" wire:model.live="gitSource" value="{{ $key }}" class="{{ $check }}">{{ $label }}</label>
            @endforeach
            <label class="{{ $chip }}"><input type="radio" wire:model.live="gitSource" value="" class="{{ $check }}">{{ __('By address') }}</label>
        </div>
    @endif

    @if ($picker)
        <span class="hidden sm:block"></span>
        <div class="mb-1">@include('livewire.partials.git-picker')</div>
    @else
    <label for="git-repository" class="sm:pt-2">{{ __('Repository address') }}</label>
    <div>
        <input id="git-repository" wire:model.live.debounce.400ms="repository" required spellcheck="false" autocomplete="off" placeholder="https://github.com/user/site.git"
               class="{{ $field }} font-mono {{ $errors->has('repository') ? 'border-crit' : 'border-line' }}">
        @error('repository')
            <p class="mt-1.5 text-[13px] text-crit">{{ $message }}</p>
        @else
            <p class="mt-1.5 text-2xs text-muted"><x-t text="A public :part address or one opened with an access token, or for a private repository an SSH address like :part2 (Cpx makes a deploy key)."><x-slot:part><span class="font-mono">https://</span></x-slot:part><x-slot:part2><span class="font-mono">git@github.com:user/site.git</span></x-slot:part2></x-t></p>
        @enderror
    </div>

    @if (str_starts_with($repository, 'https://'))
        <label for="git-token" class="mt-2.5 sm:mt-0 sm:pt-2">{{ __('Access key') }}</label>
        <div>
            <input id="git-token" type="password" wire:model="token" spellcheck="false" autocomplete="new-password"
                   placeholder="{{ $hasToken ? __('saved · type a new one to change it') : __('optional, for private repositories') }}"
                   class="{{ $field }} font-mono {{ $errors->has('token') ? 'border-crit' : 'border-line' }}">
            @error('token')
                <p class="mt-1.5 text-[13px] text-crit">{{ $message }}</p>
            @else
                <p class="mt-1.5 text-2xs text-muted">{{ __('A read-only access token from GitHub, GitLab or Bitbucket. It is stored encrypted and only used while fetching the code.') }}</p>
            @enderror
            @if ($hasToken)
                <label class="mt-1.5 flex items-center gap-2 text-[13px]"><input type="checkbox" wire:model="clearToken" class="size-4 accent-[rgb(var(--accent))]">{{ __('Delete the saved token (the repository is public)') }}</label>
            @endif
        </div>
    @endif

    <label for="git-branch" class="mt-2.5 sm:mt-0 sm:pt-2">{{ __('Branch') }}</label>
    <div>
        <input id="git-branch" wire:model="branch" required spellcheck="false" autocomplete="off" placeholder="main" class="{{ $field }} font-mono sm:w-56 {{ $errors->has('branch') ? 'border-crit' : 'border-line' }}">
        @error('branch') <p class="mt-1.5 text-[13px] text-crit">{{ $message }}</p> @enderror
    </div>
    @endif

    <label for="git-path" class="mt-2.5 sm:mt-0 sm:pt-2">{{ __('Target folder') }}</label>
    <div>
        <input id="git-path" wire:model="path" required spellcheck="false" autocomplete="off" placeholder="public_html" class="{{ $field }} font-mono sm:w-56 {{ $errors->has('path') ? 'border-crit' : 'border-line' }}">
        @error('path')
            <p class="mt-1.5 text-[13px] text-crit">{{ $message }}</p>
        @else
            <p class="mt-1.5 text-2xs text-muted">{{ __('Relative to the site folder. The repository\'s files are written here; your files that are not in the repository (uploads, settings files) are not deleted.') }}</p>
        @enderror
    </div>

    <label for="git-commands" class="mt-2.5 sm:mt-0 sm:pt-2">{{ __('Post-deploy commands') }}</label>
    <div>
        <textarea id="git-commands" wire:model="commands" rows="3" spellcheck="false" placeholder="{{ __('optional, for example composer install --no-dev') }}"
                  class="w-full rounded-md border bg-surface-2 p-3 font-mono text-[12.5px] outline-none focus:border-accent {{ $errors->has('commands') ? 'border-crit' : 'border-line' }}"></textarea>
        @error('commands')
            <p class="mt-1.5 text-[13px] text-crit">{{ $message }}</p>
        @else
            <p class="mt-1.5 text-2xs text-muted"><x-t text="Run after every deploy in the target folder, as the site's user (:name) with the site's PHP version; if one fails, the files stay live."><x-slot:name><span class="font-mono">{{ $site->systemUser->name }}</span></x-slot:name></x-t></p>
        @enderror
    </div>
</div>
