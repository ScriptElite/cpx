{{-- 暂存副本的 WordPress：电子邮件与 WP-Cron。$live 在变更时保存（副本），否则属于创建表单的一部分。 --}}
<div class="{{ $row }}">
    <div>
        <p class="font-medium">WordPress</p>
        <p class="mt-0.5 text-2xs text-muted">{{ __('Keeps the copy away from the live site\'s customers') }}</p>
    </div>
    <div class="space-y-2.5">
        <label class="flex items-start gap-2.5">
            <input type="checkbox" wire:model="blockMail" @if ($live) wire:change="saveStaging" @endif class="mt-0.5 size-4 accent-accent">
            <span>{{ __('Don\'t send e-mail') }}
                <span class="block text-[12.5px] text-muted">{{ __('Order, password reset and newsletter e-mails don\'t leave the copy; WordPress counts them as sent.') }}</span>
            </span>
        </label>
        <label class="flex items-start gap-2.5">
            <input type="checkbox" wire:model="blockCron" @if ($live) wire:change="saveStaging" @endif class="mt-0.5 size-4 accent-accent">
            <span>{{ __('Don\'t run scheduled tasks (WP-Cron)') }}
                <span class="block text-[12.5px] text-muted">{{ __('Subscription renewals, imports and backup plugins do not run on the copy.') }}</span>
            </span>
        </label>
        <p class="text-2xs text-muted">{{ __('Cpx puts a small plugin (cpx-staging.php) on the copy and removes it when publishing to the live site.') }}</p>
    </div>
</div>
