<?php

namespace App\Services\Mail;

use App\Enums\CertificateStatus;
use App\Models\Certificate;
use App\Models\Setting;
use App\Services\Agent\AgentClient;
use App\Support\Hostnames;

/**
 * 服务器范围的邮件设置以及邮件服务器的状态。
 */
class MailSettings
{
    /** 证书存储中邮件服务器证书的名称。 */
    public const CERTIFICATE = 'mail';

    /** 服务器可以提供的 webmail 应用。 */
    public const WEBMAIL_APPS = ['roundcube' => 'Roundcube', 'snappymail' => 'SnappyMail'];

    /** 新邮箱的配额选项，单位为 MB；0 表示不限。 */
    public const QUOTAS = [1024 => '1 GB', 2048 => '2 GB', 5120 => '5 GB', 10240 => '10 GB', 25600 => '25 GB', 0 => 'Unlimited'];

    /**
     * 邮件服务器的名称：SMTP 问候语中、邮件客户端和
     * webmail 使用的地址。管理员设置之前为 null。
     */
    public function hostname(): ?string
    {
        return Setting::get('mail.hostname') ?: null;
    }

    /**
     * 未设置时提供的名称：当机器自身名称是完整域名时，
     * 使用该名称。
     */
    public function suggestedHostname(): string
    {
        $host = Hostnames::normalize((string) gethostname());

        return Hostnames::isValidDomain($host) ? $host : '';
    }

    public function defaultQuotaMb(): int
    {
        return (int) Setting::get('mail.default_quota_mb', 1024);
    }

    /**
     * 邮箱每小时可发送的邮件数；0 表示不限。
     */
    public function hourlyLimit(): int
    {
        return (int) Setting::get('mail.hourly_limit', 500);
    }

    public function webmail(): bool
    {
        return (bool) Setting::get('mail.webmail', true);
    }

    /**
     * 所选的 webmail 应用：roundcube（默认）或
     * snappymail。webmail 关闭时仍会保留。
     */
    public function webmailApp(): string
    {
        $app = Setting::get('mail.webmail_app', 'roundcube');

        return array_key_exists($app, self::WEBMAIL_APPS) ? $app : 'roundcube';
    }

    /**
     * 邮件服务器当前提供的 webmail 应用，按最近一次搭建的结果；
     * webmail 关闭或未搭建时为 null。
     */
    public function servedWebmailApp(): ?string
    {
        if ($this->webmailUrl() === null) {
            return null;
        }

        return $this->server()['webmail_app'] ?? 'roundcube';
    }

    /**
     * 当邮件服务器已搭建时，为新站点开启邮件。
     */
    public function autoEnable(): bool
    {
        return (bool) Setting::get('mail.auto', true);
    }

    /**
     * mail.setup 的进度：state 为 installing、ready 或 failed，以及
     * 错误、服务器所用的证书和 webmail 地址。
     *
     * @return array<string, mixed>
     */
    public function server(): array
    {
        return Setting::get('mail.server', []);
    }

    /**
     * mail.setup 至少成功过一次后为 true。
     */
    public function isSetUp(): bool
    {
        return ($this->server()['setup_at'] ?? null) !== null;
    }

    public function webmailUrl(): ?string
    {
        $url = $this->server()['webmail_url'] ?? null;

        return $this->webmail() && $url ? $url : null;
    }

    /**
     * 询问 agent 是否提供比当前所提供版本更新的 SnappyMail
     * （Cpx 更新可能带来）；Software 随后会提供它。
     */
    public function checkWebmailUpdate(AgentClient $agent): void
    {
        if ($this->servedWebmailApp() !== 'snappymail' || ($this->server()['state'] ?? null) === 'installing') {
            return;
        }
        $status = $agent->call('mail.status');
        Setting::put('mail.server', [...$this->server(), 'webmail_latest' => $status['webmail_latest'] ?? null]);
    }

    /**
     * @param  array<string, mixed>  $state
     */
    public function saveServer(array $state): void
    {
        Setting::put('mail.server', [...$this->server(), ...$state, 'at' => now()->toIso8601String()]);
    }

    /**
     * @param  array{hostname?: ?string, default_quota_mb?: int, hourly_limit?: int, webmail?: bool, webmail_app?: string, auto?: bool}  $values
     */
    public function save(array $values): void
    {
        foreach ($values as $key => $value) {
            Setting::put('mail.'.$key, $value);
        }
    }

    /**
     * 邮件服务器的证书记录（若已申请过）。
     */
    public function certificate(): ?Certificate
    {
        return Certificate::where('kind', 'mail')->first();
    }

    /**
     * mail.setup 应使用的证书：当所存储的证书涵盖当前名称且未过期时
     * 使用它，否则为 ""（自签名）。
     */
    public function certificateName(): string
    {
        $certificate = $this->certificate();
        $hostname = $this->hostname();

        return $certificate !== null && $hostname !== null && $certificate->isInstalled() && ! $certificate->isExpired()
            && in_array($hostname, $certificate->domains, true) ? self::CERTIFICATE : '';
    }

    /**
     * 当服务器的名称没有可用证书且也未为其申请证书时为
     * true。
     */
    public function needsCertificate(): bool
    {
        $certificate = $this->certificate();
        if ($certificate === null) {
            return true;
        }
        if ($certificate->status === CertificateStatus::Issuing) {
            return false;
        }

        return $certificate->domains !== [$this->hostname()];
    }
}
