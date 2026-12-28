<?php

namespace App\Jobs;

use App\Enums\CertificateStatus;
use App\Models\Certificate;
use App\Models\DnsZone;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Services\Ssl\Certificates;
use App\Services\Ssl\DnsCheck;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Carbon;

/**
 * 通过 agent 获取（或续期）Let's Encrypt 证书，并将站点切换为使用它。
 *
 * 对于 HTTP 验证，每个名称都会先在公共 DNS 中查询。尚未指向本服务器的
 * 名称（www、别名）会被排除；若域名本身未指向本服务器，则不会向
 * Let's Encrypt 发送任何请求，证书会等待 DNS，并由 cpx:ssl-renew 重试。
 * 这样可以避免 DNS 托管在别处的域名耗尽 Let's Encrypt 对验证失败的
 * 限制。位于 Cloudflare 代理后面的名称视为指向此处（DnsCheck）。
 */
class IssueCertificate implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 360;

    /**
     * @param  bool  $auto  由 Cpx 自身发起（新站点、重试、续期）
     * @param  string|null  $zone  本服务器上的 DNS 区域，用于 dns-01
     */
    public function __construct(public Certificate $certificate, public bool $auto = false, public ?string $zone = null) {}

    public function uniqueId(): string
    {
        return (string) $this->certificate->id;
    }

    public function handle(AgentClient $agent, DnsCheck $dns, Certificates $certificates): void
    {
        $certificate = Certificate::with('site')->find($this->certificate->id);
        if ($certificate === null || $certificate->site === null) {
            return;
        }
        $site = $certificate->site;
        $names = $certificate->domains;

        if ($certificate->challenge !== 'dns-01') {
            // 自动运行会覆盖站点当前应答的所有名称，因此之后才开始
            // 指向此处的 www 会在续期时被纳入。
            if ($this->auto) {
                $names = $site->hostnames();
            }
            $pointing = [];
            $missing = [];
            foreach ($names as $name) {
                $result = $dns->check($name);
                if ($result['ok']) {
                    $pointing[] = $name;
                } else {
                    $missing[$name] = $result['found'];
                }
            }
            if (! in_array($site->domain, $pointing, true)) {
                $this->markFailed($certificate, CertificateStatus::WaitingDns, $this->dnsMessage($site->domain, $missing[$site->domain] ?? [], $dns));

                return;
            }
            $names = $pointing;
        }

        // 在 Cloudflare 进行 DNS 验证：使用该区域的令牌在那里写入应答。
        // 在注册商将域名指向 Cloudflare 的名称服务器之前，Let's Encrypt
        // 找不到这些应答。
        $cloudflare = null;
        $dnsZone = $certificate->challenge === 'dns-01' && $this->zone !== null ? DnsZone::with('cloudflareAccount')->where('name', $this->zone)->first() : null;
        if ($dnsZone?->atCloudflare()) {
            if ($dnsZone->cloudflareStatus() === 'pending') {
                $this->markFailed($certificate, CertificateStatus::WaitingDns, __('Cloudflare is waiting for this domain: set its name servers at the registrar to :ns. Cpx tries again every hour.', ['ns' => implode(', ', $dnsZone->publicNameservers())]));

                return;
            }
            $cloudflare = [
                'zone_id' => $dnsZone->cloudflare_zone_id,
                'token' => $dnsZone->cloudflareAccount->token,
                'nameservers' => $dnsZone->publicNameservers(),
            ];
        }

        try {
            $result = $agent->call('ssl.issue', array_filter([
                'name' => $certificate->name,
                'names' => $names,
                'challenge' => $certificate->challenge ?? 'http-01',
                'dns_zone' => $this->zone,
                'cloudflare' => $cloudflare,
                'email' => Certificates::email(),
            ]), config('cpx.agent.ssl_timeout'));
        } catch (AgentException $e) {
            [$reason, $retryAt] = Certificates::failure($e);
            $this->markFailed($certificate, CertificateStatus::Failed, $reason, $retryAt);

            return;
        }

        $certificate->recordInstalled($result);
        if ($site->fresh()->certificate_id !== $certificate->id) {
            $certificates->use($site, $certificate);
        }
        // Cloudflare 的 SSL 模式现在可以设为 Full (strict)。
        $cfZone = $dnsZone ?? app(Certificates::class)->cloudflareZoneFor($site, $certificate->domains ?? []);
        if ($cfZone?->atCloudflare()) {
            SyncDnsZone::dispatch($cfZone);
        }
    }

    /**
     * 记录一次失败。已安装的证书仍可继续工作，因此续期失败与从未成功
     * 过的申请会被区分对待。
     */
    private function markFailed(Certificate $certificate, CertificateStatus $status, string $message, ?Carbon $retryAt = null): void
    {
        if ($certificate->isInstalled() && ! $certificate->isExpired()) {
            $certificate->update(['status' => CertificateStatus::Active, 'renew_error' => $message, 'attempted_at' => now()]);

            return;
        }
        $certificate->update(['status' => $status, 'last_error' => $message, 'attempted_at' => now(), 'retry_at' => $retryAt]);
    }

    /**
     * @param  list<string>  $found
     */
    private function dnsMessage(string $domain, array $found, DnsCheck $dns): string
    {
        $here = implode(', ', $dns->serverAddresses()) ?: 'unknown';
        $there = $found === [] ? __('to no address') : __('to :found', ['found' => implode(', ', $found)]);

        return __('DNS does not point to this server yet: :domain currently resolves :there (this server: :here). Point the domain\'s A record to this server; Cpx retries every hour.', ['domain' => $domain, 'there' => $there, 'here' => $here]);
    }
}
