<?php

namespace App\Jobs;

use App\Enums\MailDomainStatus;
use App\Models\MailDomain;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Services\Mail\MailDomains;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * 停止为一个域名提供邮件服务。第一次运行会保留已存储的邮件和
 * DKIM 密钥，并在“撤销”过期后入队第二次运行（清除）；除非其间
 * 邮件功能被重新开启，否则那次运行会删除邮件和该域名的记录。
 */
class DeleteMailDomain implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $backoff = 30;

    public function __construct(public MailDomain $domain, public bool $purge = false) {}

    public function handle(AgentClient $agent): void
    {
        $domain = MailDomain::find($this->domain->id);
        if ($domain === null || $domain->status !== MailDomainStatus::Deleting) {
            return;
        }

        try {
            $agent->call('mail.domain.delete', ['domain' => $domain->name, 'remove_files' => $this->purge], config('cpx.agent.job_timeout'));
        } catch (AgentException $e) {
            // 未配置邮件服务器时，没有需要停止或删除的东西。
            if ($e->getCode() !== SyncMailDomain::NOT_SET_UP) {
                $domain->update(['last_error' => $e->reason]);
                throw $e;
            }
        }

        if ($this->purge) {
            $domain->delete();

            return;
        }
        self::dispatch($domain, purge: true)->delay(now()->addSeconds(MailDomains::UNDO_SECONDS));
    }
}
