<?php

namespace App\Jobs;

use App\Enums\CertificateStatus;
use App\Models\Certificate;
use App\Models\Setting;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Services\Ssl\Certificates;
use App\Services\Ssl\DnsCheck;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Carbon;

/**
 * 获取（或续期）面板自身地址的 Let's Encrypt 证书。agent 会将它与
 * 客户证书分开保存，并交给面板自己的 Web 服务器使用。
 */
class IssuePanelCertificate implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 360;

    public function __construct(public Certificate $certificate) {}

    public function uniqueId(): string
    {
        return 'panel';
    }

    public function handle(AgentClient $agent, DnsCheck $dns): void
    {
        $certificate = Certificate::find($this->certificate->id);
        if ($certificate === null) {
            return;
        }
        // 当前设置的地址，自上次续期以来可能已经变更。
        $hostname = Setting::get('panel.hostname') ?: ($certificate->domains[0] ?? null);
        if ($hostname === null) {
            return;
        }
        $check = $dns->check($hostname);
        if (! $check['ok']) {
            $where = $check['found'] === [] ? __('to no address') : __('to :found', ['found' => implode(', ', $check['found'])]);
            $this->markFailed($certificate, CertificateStatus::WaitingDns, __('DNS does not point to this server yet: :hostname currently resolves :where. Point the A record to this server; Cpx retries every hour.', ['hostname' => $hostname, 'where' => $where]));

            return;
        }

        try {
            $result = $agent->call('ssl.panel.issue', array_filter([
                'hostname' => $hostname,
                'email' => Certificates::email(),
            ]), config('cpx.agent.ssl_timeout'));
        } catch (AgentException $e) {
            [$reason, $retryAt] = Certificates::failure($e);
            $this->markFailed($certificate, CertificateStatus::Failed, $reason, $retryAt);

            return;
        }
        $certificate->recordInstalled($result);
    }

    private function markFailed(Certificate $certificate, CertificateStatus $status, string $message, ?Carbon $retryAt = null): void
    {
        if ($certificate->isInstalled() && ! $certificate->isExpired()) {
            $certificate->update(['status' => CertificateStatus::Active, 'renew_error' => $message, 'attempted_at' => now()]);

            return;
        }
        $certificate->update(['status' => $status, 'last_error' => $message, 'attempted_at' => now(), 'retry_at' => $retryAt]);
    }
}
