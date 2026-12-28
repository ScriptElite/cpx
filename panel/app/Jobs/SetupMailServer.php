<?php

namespace App\Jobs;

use App\Enums\MailDomainStatus;
use App\Models\MailDomain;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Services\Mail\MailServerDns;
use App\Services\Mail\MailSettings;
use App\Services\Ssl\Certificates;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * 通过 agent 使用当前设置安装（或重新配置）邮件服务器，然后应用所有
 * 等待它的域名；若服务器名称尚无证书，则申请该证书。
 *
 * 进度保存在 "mail.server" 设置中：状态为 installing、ready 或 failed，
 * 并附带错误信息、webmail 地址和正在使用的证书。
 */
class SetupMailServer implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    /** 在较慢的镜像源上安装软件包可能耗时较久。 */
    public int $timeout = 900;

    public function handle(AgentClient $agent, MailSettings $settings, Certificates $certificates, MailServerDns $serverDns): void
    {
        $hostname = $settings->hostname();
        if ($hostname === null) {
            $settings->saveServer(['state' => 'failed', 'error' => __('First enter the mail server\'s name in Email settings.')]);

            return;
        }
        $settings->saveServer(['state' => 'installing', 'error' => null]);
        $certificate = $settings->certificateName();

        try {
            $result = $agent->call('mail.setup', [
                'hostname' => $hostname,
                'certificate' => $certificate,
                'hourly_limit' => $settings->hourlyLimit(),
                'webmail' => $settings->webmail(),
                'webmail_app' => $settings->webmailApp(),
            ], 840);
        } catch (AgentException $e) {
            $settings->saveServer(['state' => 'failed', 'error' => $e->reason]);

            return;
        }

        $settings->saveServer([
            'state' => 'ready',
            'error' => null,
            'hostname' => $result['hostname'] ?? $hostname,
            'certificate' => $certificate,
            'webmail_url' => $result['webmail_url'] ?? null,
            'webmail_app' => $result['webmail_app'] ?? null,
            'webmail_version' => $result['webmail_version'] ?? null,
            // 本次安装安装了 agent 所拥有的最新 SnappyMail。
            'webmail_latest' => null,
            'setup_at' => now()->toIso8601String(),
        ]);

        $serverDns->apply($hostname);
        SyncMailSenders::dispatch();
        // 若防火墙先于邮件服务启用，则开放邮件端口。
        ReapplyFirewall::dispatch();

        MailDomain::whereIn('status', [MailDomainStatus::Failed, MailDomainStatus::Syncing])->each(function (MailDomain $domain) {
            if ($domain->status === MailDomainStatus::Failed) {
                $domain->update(['status' => MailDomainStatus::Syncing, 'last_error' => null]);
            }
            SyncMailDomain::dispatch($domain);
        });
        // 每个域名的记录都会跟随新的服务器名称。
        MailDomain::where('status', MailDomainStatus::Active)->where('manage_dns', true)->each(fn (MailDomain $d) => SyncMailDomain::dispatch($d));

        if ($settings->needsCertificate()) {
            $certificates->issueMail($hostname);
        }
    }
}
