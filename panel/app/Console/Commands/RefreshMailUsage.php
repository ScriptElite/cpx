<?php

namespace App\Console\Commands;

use App\Enums\MailDomainStatus;
use App\Models\MailDomain;
use App\Services\Mail\MailUsage;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * 由调度器运行：记录每个邮箱占用的磁盘空间。
 */
#[Signature('cpx:mail-usage')]
#[Description('Record the disk usage of every mailbox')]
class RefreshMailUsage extends Command
{
    public function handle(MailUsage $usage): int
    {
        $count = 0;
        MailDomain::where('status', MailDomainStatus::Active)->each(function (MailDomain $domain) use ($usage, &$count) {
            $count += (int) $usage->refresh($domain);
        });
        $this->info(__('Mail usage updated for :count domain.|Mail usage updated for :count domains.', ['count' => $count]));

        return self::SUCCESS;
    }
}
