<?php

namespace App\Console\Commands;

use App\Services\Agent\AgentException;
use App\Services\Mail\MailSenders;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * 由调度器每小时运行：下发每个站点的系统用户可用来发信的域名，以防某次
 * 变更自身的调用失败。
 */
#[Signature('cpx:mail-senders')]
#[Description('Limit the senders of mail from each site to its own domains')]
class LimitMailSenders extends Command
{
    public function handle(MailSenders $senders): int
    {
        try {
            $sent = $senders->sync();
        } catch (AgentException $e) {
            $this->warn($e->getMessage());

            return self::FAILURE;
        }
        $this->info($sent ? 'Mail sender limits applied.' : 'The mail server is not set up.');

        return self::SUCCESS;
    }
}
