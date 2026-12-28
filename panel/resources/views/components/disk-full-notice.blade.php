@props(['customer', 'admin' => true])
{{-- 当客户磁盘已满且限制被强制执行（DiskQuotas）时显示。 --}}
@if ($customer->disk_full_at !== null && $customer->suspended_at === null)
    <div {{ $attributes->class('relative flex flex-wrap items-center gap-3 overflow-hidden rounded-xl border border-line bg-surface py-3 pr-4 pl-5 text-[13.5px]') }} role="alert">
        <span class="absolute inset-y-0 left-0 w-1 bg-crit"></span>
        <x-icon name="hard-drive" class="text-crit" />
        <div class="min-w-0 flex-1 basis-64">
            <p class="font-medium">{{ $admin ? __('This customer\'s disk quota filled up on :at', ['at' => \App\Support\When::dateTime($customer->disk_full_at)]) : __('Your disk space filled up on :at', ['at' => \App\Support\When::dateTime($customer->disk_full_at)]) }}</p>
            <p class="mt-0.5 text-[13px] text-muted">
                {{ __('Files cannot be written: uploads through the file manager or FTP and file writes by the sites are refused. Incoming e-mail is held back; sending servers retry for several days, and it is delivered once space is freed.') }}
                {{ $admin ? __('It clears within 5 minutes once the customer frees up space or the disk limit is raised.') : __('Free up space, or write to your hosting provider to upgrade your plan; it clears within 5 minutes.') }}
            </p>
        </div>
        {{ $slot }}
    </div>
@endif
