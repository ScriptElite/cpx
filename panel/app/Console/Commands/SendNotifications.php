<?php

namespace App\Console\Commands;

use App\Services\Settings\Notifications;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * 由调度器每五分钟运行：告知管理员新出现的问题以及已消失的问题
 * （通知）。
 */
#[Signature('cpx:notify')]
#[Description('E-mail and post new and resolved problems to the administrators')]
class SendNotifications extends Command
{
    public function handle(Notifications $notifications): int
    {
        $result = $notifications->check();
        $this->info("{$result['opened']} new, {$result['resolved']} resolved.");

        return self::SUCCESS;
    }
}
