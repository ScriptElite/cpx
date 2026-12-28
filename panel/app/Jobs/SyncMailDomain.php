<?php

namespace App\Jobs;

use App\Enums\MailDomainStatus;
use App\Models\MailDomain;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Services\Mail\MailDns;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;

/**
 * 将邮件域名（邮箱、转发器、自动回复）发送给 agent，使邮件服务器精确提供
 * 它，然后写入该域名的 DNS 记录。
 *
 * 与 SyncDnsZone 类似，该任务在运行时读取域名，因此快速编辑会合并为一次
 * 调用并带上最新状态。
 */
class SyncMailDomain implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    /** 因该域名另有同步在运行而释放的次数计入尝试次数。 */
    public int $tries = 20;

    /** agent 错误码：邮件服务器尚未设置。 */
    public const NOT_SET_UP = -32002;

    public function __construct(public MailDomain $domain) {}

    public function uniqueId(): string
    {
        return (string) $this->domain->id;
    }

    /**
     * @return list<object>
     */
    public function middleware(): array
    {
        return [(new WithoutOverlapping('mail-domain-'.$this->domain->id))->releaseAfter(2)->expireAfter(300)];
    }

    public function handle(AgentClient $agent, MailDns $dns): void
    {
        $domain = MailDomain::with('mailboxes', 'forwarders')->find($this->domain->id);
        if ($domain === null || $domain->status === MailDomainStatus::Deleting) {
            return;
        }
        $updatedAt = $domain->updated_at;

        try {
            $result = $agent->call('mail.domain.apply', $domain->agentSpec(), config('cpx.agent.job_timeout'));
        } catch (AgentException $e) {
            $domain->update([
                'status' => MailDomainStatus::Failed,
                'last_error' => $e->getCode() === self::NOT_SET_UP
                    ? __('The mail server is not set up yet. Set it up on the Email page; the domain is applied automatically afterwards.')
                    : $e->reason,
            ]);

            return;
        }

        $dkim = ['dkim_name' => $result['dkim']['name'] ?? $domain->dkim_name, 'dkim_record' => $result['dkim']['record'] ?? $domain->dkim_record];
        $fresh = MailDomain::find($domain->id);
        if ($fresh === null || $fresh->status === MailDomainStatus::Deleting) {
            return;
        }
        // 有更新的更改已将其自身的同步排队；把状态交给它处理。
        if (! $fresh->updated_at->eq($updatedAt)) {
            $fresh->forceFill($dkim)->saveQuietly();
        } else {
            $fresh->update([...$dkim, 'status' => MailDomainStatus::Active, 'last_error' => null, 'synced_at' => now()]);
        }
        if ($fresh->manage_dns) {
            $dns->apply($fresh);
        }
    }
}
