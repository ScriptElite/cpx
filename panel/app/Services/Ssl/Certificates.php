<?php

namespace App\Services\Ssl;

use App\Enums\CertificateStatus;
use App\Enums\SiteStatus;
use App\Enums\ZoneStatus;
use App\Jobs\DeleteCertificate;
use App\Jobs\IssueCertificate;
use App\Jobs\IssueMailCertificate;
use App\Jobs\IssuePanelCertificate;
use App\Jobs\ProvisionSite;
use App\Models\Certificate;
use App\Models\DnsZone;
use App\Models\Setting;
use App\Models\Site;
use App\Models\User;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Services\Dns\Zones;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * 申请、安装和更换站点证书，并排队后续的 agent 操作。
 */
class Certificates
{
    /** 被替换的证书保留多久，以便撤销这次更换。 */
    public const UNDO_SECONDS = 600;

    public function __construct(private readonly Zones $zones) {}

    /**
     * 向 Let's Encrypt 申请覆盖站点名称的证书（若 $wildcard 为真，则包含所有
     * 子域）。站点当前的 Let's Encrypt 证书会原地重签；否则会新增一个证书，
     * 签发完成后站点切换到它。
     */
    public function letsEncrypt(Site $site, bool $wildcard = false, bool $auto = false, bool $separate = false): Certificate
    {
        $names = $site->hostnames();
        $zone = null;
        if ($wildcard) {
            $zone = $this->zoneFor($site->domain)
                ?? throw new \InvalidArgumentException("{$site->domain} is not hosted on this server's DNS; wildcards need DNS validation.");
            $names = [$site->domain, '*.'.$site->domain];
        } elseif (($cf = $this->cloudflareZoneFor($site, $names)) !== null) {
            // 在 Cloudflare 上，DNS 验证在代理之后同样有效。
            $zone = $cf;
        }

        // 在新增证书之前，复用当前的 Let's Encrypt 证书或仍在等待的申请。
        $current = $site->certificate;
        // $separate：在当前证书旁新增申请，当前证书继续提供服务，
        // 直到被新证书替换。
        $certificate = match (true) {
            ! $separate && $current !== null && $current->isLetsEncrypt() => $current,
            default => $site->certificates()->whereNull('not_after')->where('source', Certificate::LETS_ENCRYPT)->latest('id')->first()
                ?? new Certificate([
                    'site_id' => $site->id,
                    'name' => $this->freeName($site->domain),
                    'source' => Certificate::LETS_ENCRYPT,
                ]),
        };
        $certificate->fill([
            'domains' => $names,
            'challenge' => $zone !== null ? 'dns-01' : 'http-01',
            'status' => CertificateStatus::Issuing,
            'last_error' => null,
        ])->save();

        IssueCertificate::dispatch($certificate, auto: $auto, zone: $zone?->name);

        return $certificate;
    }

    /**
     * 立即为 $names 获取 Let's Encrypt 证书（HTTP 验证，每个名称都需指向
     * 这里），作为 $site 尚未使用的证书。正在改名的站点会在切换前先获得其
     * 新名称的证书。
     *
     * @param  list<string>  $names
     *
     * @throws AgentException
     */
    public function issueNow(Site $site, string $domain, array $names): Certificate
    {
        $certificate = Certificate::create([
            'site_id' => $site->id,
            'name' => $this->freeName($domain),
            'source' => Certificate::LETS_ENCRYPT,
            'domains' => $names,
            'challenge' => 'http-01',
            'status' => CertificateStatus::Issuing,
        ]);
        try {
            $result = app(AgentClient::class)->call('ssl.issue', array_filter([
                'name' => $certificate->name,
                'names' => $names,
                'challenge' => 'http-01',
                'email' => self::email(),
            ]), config('cpx.agent.ssl_timeout'));
        } catch (AgentException $e) {
            $certificate->delete();

            throw $e;
        }
        $certificate->recordInstalled($result);

        return $certificate->fresh();
    }

    /**
     * 通过 agent 的申请失败的原因（供人阅读），以及提前重试的时间：
     * 从未到达 Let's Encrypt 的申请（本服务器的网络或 DNS 短暂中断）会在
     * 一小时内重试，而不是等到第二天。
     *
     * @return array{0: string, 1: Carbon|null}
     */
    public static function failure(AgentException $e): array
    {
        if ($e->getCode() !== AgentException::CA_UNREACHABLE) {
            return [$e->reason, null];
        }

        return [
            __("Let's Encrypt could not be reached: this server's network connection or DNS resolution was not working at that moment. Cpx will try again within the hour. Details: :reason", ['reason' => $e->reason]),
            now()->addMinutes(5),
        ];
    }

    /**
     * 使用现有名称重试或续期 Let's Encrypt 证书。
     */
    public function reissue(Certificate $certificate, bool $auto = false): void
    {
        $zone = $certificate->challenge === 'dns-01' ? $this->zoneFor($certificate->site->domain) : null;
        // DNS 迁到 Cloudflare 的站点改用 DNS 验证续期。
        if ($zone === null && ($cf = $this->cloudflareZoneFor($certificate->site, $certificate->domains ?? [])) !== null) {
            $zone = $cf;
            $certificate->challenge = 'dns-01';
        }
        $certificate->update(['status' => CertificateStatus::Issuing, 'last_error' => null]);
        IssueCertificate::dispatch($certificate, auto: $auto, zone: $zone?->name);
    }

    /**
     * 将上传的证书保存到服务器，并让站点切换到它。agent 会先检查；
     * 其拒绝会以带可读原因的 AgentException 返回。
     *
     * @throws AgentException
     */
    public function upload(Site $site, AgentClient $agent, string $certificate, string $key, string $chain): Certificate
    {
        $name = $this->freeName($site->domain);
        $info = $agent->call('ssl.install', [
            'name' => $name,
            'certificate' => $certificate,
            'private_key' => $key,
            'chain' => $chain,
            'domain' => $site->domain,
        ], config('cpx.agent.job_timeout'));

        $uploaded = Certificate::create([
            'site_id' => $site->id,
            'name' => $name,
            'source' => Certificate::CUSTOM,
            'challenge' => null,
            'auto_renew' => false,
            'status' => CertificateStatus::Active,
        ]);
        $uploaded->recordInstalled($info);
        $this->use($site, $uploaded);

        return $uploaded;
    }

    /**
     * 让站点使用 $certificate（为 null 时使用明文 HTTP），并排队修改 vhost。
     * 除非有站点重新取用，此前使用的证书会在 UNDO_SECONDS 后从服务器删除。
     */
    public function use(Site $site, ?Certificate $certificate): void
    {
        $previous = $site->certificate_id;
        if ($previous === $certificate?->id) {
            return;
        }
        $site->update(['certificate_id' => $certificate?->id, 'status' => SiteStatus::Provisioning, 'last_error' => null]);
        $site->unsetRelation('certificate');
        // 从未成功产出证书的申请已无意义。
        $site->certificates()->whereNull('not_after')
            ->whereIn('status', [CertificateStatus::WaitingDns, CertificateStatus::Failed])
            ->delete();
        ProvisionSite::dispatch($site);
        $old = $previous === null ? null : Certificate::find($previous);
        if ($old !== null) {
            DeleteCertificate::dispatch($old)->delay(now()->addSeconds(self::UNDO_SECONDS));
        }
    }

    /**
     * 开启或关闭 HTTP 到 HTTPS 的跳转。
     */
    public function setRedirect(Site $site, bool $redirect): void
    {
        $site->update(['https_redirect' => $redirect]);
        if ($site->hasHttps()) {
            $site->update(['status' => SiteStatus::Provisioning, 'last_error' => null]);
            ProvisionSite::dispatch($site);
        }
    }

    /**
     * 为刚创建的站点申请证书（前提是管理员启用了自动 SSL）。
     */
    public function autoIssue(Site $site): void
    {
        if (! Setting::get('ssl.auto', true) || $site->certificate_id !== null || $site->certificates()->exists()) {
            return;
        }
        $this->letsEncrypt($site, auto: true);
    }

    /**
     * 申请（或续期）面板自身地址的 Let's Encrypt 证书，与客户证书分开保存。
     */
    public function issuePanel(string $hostname): Certificate
    {
        $certificate = Certificate::firstOrNew(['kind' => 'panel'], [
            'name' => 'panel',
            'source' => Certificate::LETS_ENCRYPT,
            'challenge' => 'http-01',
        ]);
        if (! $certificate->isInstalled()) {
            $certificate->domains = [$hostname];
        }
        // 从此以后，上传的证书会由 Let's Encrypt 的证书替换。
        $certificate->fill(['source' => Certificate::LETS_ENCRYPT, 'challenge' => 'http-01', 'auto_renew' => true, 'status' => CertificateStatus::Issuing, 'last_error' => null])->save();
        IssuePanelCertificate::dispatch($certificate);

        return $certificate;
    }

    /**
     * 申请（或续期）邮件服务器名称的证书，由 SMTP、IMAP、POP3 和 Webmail
     * 共用，与站点证书分开保存。
     */
    public function issueMail(string $hostname): Certificate
    {
        $certificate = Certificate::firstOrNew(['kind' => 'mail'], [
            'name' => 'mail',
            'source' => Certificate::LETS_ENCRYPT,
            'challenge' => 'http-01',
        ]);
        if (! $certificate->isInstalled()) {
            $certificate->domains = [$hostname];
        }
        $certificate->fill(['status' => CertificateStatus::Issuing, 'last_error' => null])->save();
        IssueMailCertificate::dispatch($certificate);

        return $certificate;
    }

    /**
     * 本服务器上承载 $domain 的区域，用于 DNS-01 验证：其自身区域或父级区域。
     * DNS 托管在别处时返回 null。
     */
    public function zoneFor(string $domain): ?DnsZone
    {
        $zone = DnsZone::where('name', $domain)->first() ?? $this->zones->parentZone($domain);

        return $zone !== null && $zone->status !== ZoneStatus::Deleting ? $zone : null;
    }

    /**
     * 包含 $names 中所有名称的 Cloudflare 区域，用于在彼处做 DNS 验证；
     * 若站点 DNS 不在 Cloudflare，或有名称位于区域之外（例如另一个域名上的
     * 别名），则返回 null。
     *
     * @param  list<string>  $names
     */
    public function cloudflareZoneFor(Site $site, array $names): ?DnsZone
    {
        $zone = $this->zoneFor($site->domain);
        if ($zone === null || ! $zone->atCloudflare() || $names === []) {
            return null;
        }
        foreach ($names as $n) {
            $base = str_starts_with($n, '*.') ? substr($n, 2) : $n;
            if ($base !== $zone->name && ! str_ends_with($base, '.'.$zone->name)) {
                return null;
            }
        }

        return $zone;
    }

    /**
     * Let's Encrypt 发送到期通知的地址。
     */
    public static function email(): ?string
    {
        return Setting::get('ssl.email') ?: User::query()->orderBy('id')->value('email');
    }

    /**
     * 尚未占用的证书名称：域名，然后是 domain-2、domain-3……
     */
    private function freeName(string $domain): string
    {
        return DB::transaction(function () use ($domain) {
            $taken = Certificate::where('name', $domain)->orWhere('name', 'like', $domain.'-%')->pluck('name')->all();
            $name = $domain;
            for ($i = 2; in_array($name, $taken, true); $i++) {
                $name = $domain.'-'.$i;
            }

            return $name;
        });
    }
}
