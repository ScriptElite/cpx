<?php

namespace App\Jobs;

use App\Models\Mailbox;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * 在“撤销”过期后删除已移除邮箱中存储的邮件，然后删除邮箱本身。
 */
class PurgeMailbox implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $backoff = 60;

    public function __construct(public Mailbox $mailbox) {}

    public function handle(AgentClient $agent): void
    {
        $mailbox = Mailbox::onlyTrashed()->with('domain')->find($this->mailbox->id);
        if ($mailbox === null) {
            return;
        }

        try {
            $agent->call('mail.mailbox.purge', ['domain' => $mailbox->domain->name, 'name' => $mailbox->name], config('cpx.agent.job_timeout'));
        } catch (AgentException $e) {
            if ($e->getCode() !== SyncMailDomain::NOT_SET_UP) {
                throw $e;
            }
        }
        $mailbox->forceDelete();
    }

    /**
     * 最后一次尝试之后，邮箱无论如何都会被删除，以便其名称可以再次
     * 使用；残留的邮件会留在磁盘上，只有 root 可读。
     */
    public function failed(?Throwable $e): void
    {
        Mailbox::onlyTrashed()->whereKey($this->mailbox->id)->forceDelete();
    }
}
