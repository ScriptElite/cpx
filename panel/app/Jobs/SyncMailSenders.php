<?php

namespace App\Jobs;

use App\Services\Agent\AgentException;
use App\Services\Mail\MailSenders;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

/**
 * 在站点、站点名称或邮件域名变更后，发送每个站点的系统用户可用于发信的域名
 * （见 MailSenders）。它在运行时读取这些信息，因此快速编辑会合并为一次调用。
 * cpx:mail-senders 每小时重复执行一次，以防某次调用失败。
 */
class SyncMailSenders implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $backoff = 30;

    /**
     * 从未运行过任务（更新期间清空的队列）的锁会在十分钟后停止阻止新的同步，
     * 而不是一天。
     */
    public int $uniqueFor = 600;

    public function handle(MailSenders $senders): void
    {
        try {
            $senders->sync();
        } catch (AgentException $e) {
            // 每小时的运行会再次尝试。
            Log::warning('Mail sender limits not applied: '.$e->getMessage());
        }
    }
}
