<?php

namespace App\Jobs;

use App\Enums\CertificateStatus;
use App\Models\Certificate;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Services\Mail\MailSettings;
use App\Services\Ssl\Certificates;
use App\Services\Ssl\DnsCheck;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Carbon;

/**
 * 获取（或续期）邮件服务器名称的 Let's Encrypt 证书，供 SMTP、IMAP、
 * POP3 和 webmail 使用。首次获取时会重新配置邮件服务器以从其自签名
 * 证书切换过来；续期时由 agent 重新加载。
 */
class IssueMailCertificate implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 360;

    public function __construct(public Certificate $certificate) {}

    public function uniqueId(): string
    {
        return 'mail';
    }

    public function handle(AgentClient $agent, DnsCheck $dns, MailSettings $settings): void
    {
        $certificate = Certificate::find($this->certificate->id);
        $hostname = $settings->hostname();
        if ($certificate === null || $hostname === null) {
            return;
        }
        $check = $dns->check($hostname);
        if (! $check['ok']) {
            $where = $check['found'] === [] ? __('to no address') : __('to :found', ['found' => implode(', ', $check['found'])]);
            $this->markFailed($certificate, CertificateStatus::WaitingDns, __('DNS does not point to this server yet: :hostname currently resolves :where. Point the A record to this server; Cpx retries every hour.', ['hostname' => $hostname, 'where' => $where]));

            return;
        }

        try {
            $result = $agent->call('ssl.issue', array_filter([
                'name' => MailSettings::CERTIFICATE,
                'names' => [$hostname],
                'challenge' => 'http-01',
                'email' => Certificates::email(),
            ]), config('cpx.agent.ssl_timeout'));
        } catch (AgentException $e) {
            [$reason, $retryAt] = Certificates::failure($e);
            $this->markFailed($certificate, CertificateStatus::Failed, $reason, $retryAt);

            return;
        }
        $certificate->recordInstalled($result);

        if ($settings->isSetUp() && ($settings->server()['certificate'] ?? '') !== $settings->certificateName()) {
            SetupMailServer::dispatch();
        }
    }

    private function markFailed(Certificate $certificate, CertificateStatus $status, string $message, ?Carbon $retryAt = null): void
    {
        if ($certificate->isInstalled() && ! $certificate->isExpired() && $certificate->domains === [$this->hostname()]) {
            $certificate->update(['status' => CertificateStatus::Active, 'renew_error' => $message, 'attempted_at' => now()]);

            return;
        }
        $certificate->update(['status' => $status, 'last_error' => $message, 'attempted_at' => now(), 'retry_at' => $retryAt]);
    }

    private function hostname(): ?string
    {
        return app(MailSettings::class)->hostname();
    }
}
