<?php

namespace App\Services\Sites;

use App\Enums\CertificateStatus;
use App\Enums\SiteStatus;
use App\Models\Certificate;
use App\Models\DnsZone;
use App\Models\Setting;
use App\Models\Site;
use App\Models\SiteRedirect;
use App\Models\Subdomain;
use App\Models\User;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Services\Customers\Quotas;
use App\Services\Dns\Zones;
use App\Services\Ssl\Certificates;
use App\Services\Ssl\DnsCheck;
use App\Support\Badge;
use App\Support\Hostnames;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * 站点除自身域名外还响应的名称：子域、附加域名（别名）和重定向域名，
 * 以及路径重定向。
 *
 * 变更会立即写入服务器（site.apply，会先测试配置）；当 agent 拒绝时，
 * 面板中的变更会回滚。新名称若其区域位于本服务器，则会获得地址记录；
 * 一旦其 DNS 指向此处，站点的 Let's Encrypt 证书就会重新签发以
 * 覆盖它。
 */
class SiteDomains
{
    /** 删除操作可撤销的时长（秒）。 */
    public const UNDO_SECONDS = 600;

    public function __construct(
        private readonly AgentClient $agent,
        private readonly Zones $zones,
        private readonly Certificates $certificates,
        private readonly DnsCheck $dns,
        private readonly Quotas $quotas,
    ) {}

    /**
     * 谁已经在响应 $name，以文字说明；未被占用时为 null。
     */
    public function taken(string $name): ?string
    {
        if (Site::where('domain', $name)->exists()) {
            return __(':name is already a site.', ['name' => $name]);
        }
        if ($site = Site::whereJsonContains('aliases', $name)->first()) {
            return __(':name is already a domain alias of the :domain site.', ['name' => $name, 'domain' => $site->domain]);
        }
        if ($sub = Subdomain::with('site')->where('name', $name)->first()) {
            return __(':name is already a subdomain of the :domain site.', ['name' => $name, 'domain' => $sub->site->domain]);
        }
        if ($redirect = $this->redirectFor($name)) {
            return __(':name is already redirected on the :domain site.', ['name' => $name, 'domain' => $redirect->site->domain]);
        }

        return null;
    }

    /**
     * 以任何方式响应 $name 的站点（若存在）。
     */
    public function siteFor(string $name): ?Site
    {
        return Site::where('domain', $name)->first()
            ?? Site::whereJsonContains('aliases', $name)->first()
            ?? Subdomain::where('name', $name)->first()?->site
            ?? $this->redirectFor($name)?->site;
    }

    private function redirectFor(string $name): ?SiteRedirect
    {
        $bare = str_starts_with($name, 'www.') ? substr($name, 4) : null;

        return SiteRedirect::with('site')->where('kind', SiteRedirect::DOMAIN)
            ->where(fn ($q) => $q->where('source', $name)
                ->when($bare !== null, fn ($q) => $q->orWhere(fn ($q) => $q->where('source', $bare)->where('with_www', true))))
            ->first();
    }

    /**
     * $user 不能将 $name 添加到 $site 的原因；可以时为 null。名称必须
     * 空闲；客户不能使用其他账户区域内的名称。
     */
    public function nameRefusal(Site $site, string $name, User $user): ?string
    {
        if (! Hostnames::isValidDomain($name)) {
            return __('Enter a valid domain, for example example.com.');
        }
        if ($taken = $this->taken($name)) {
            return $taken;
        }
        if ($user->isCustomer()) {
            $labels = explode('.', $name);
            $names = [];
            for ($i = 0; $i < count($labels) - 1; $i++) {
                $names[] = implode('.', array_slice($labels, $i));
            }
            $customer = $user->customer;
            if (DnsZone::with('site.systemUser')->whereIn('name', $names)->get()
                ->contains(fn (DnsZone $zone) => $zone->site === null || ! $customer->owns($zone->site))) {
                return __('This domain or its parent domain belongs to another account.');
            }
        }

        return null;
    }

    /**
     * 站点所有者不能再添加一个 $kind（子域或别名）的原因；可以时
     * 为 null。
     */
    public function limitRefusal(Site $site, string $kind): ?string
    {
        return $this->quotas->refusal($site->customer(), $kind);
    }

    /**
     * 立即将站点写入服务器，使拒绝能反馈给
     * 发起变更的人。
     *
     * @throws AgentException
     */
    public function apply(Site $site): void
    {
        $site->unsetRelation('subdomains')->unsetRelation('redirects');
        $site->load('systemUser.customer', 'certificate', 'subdomains', 'redirects');
        $result = $this->agent->call('site.apply', $site->agentSpec(), config('cpx.agent.job_timeout'));
        $site->update([
            'status' => SiteStatus::Active,
            'last_error' => null,
            'document_root' => $result['document_root'] ?? $site->document_root,
            'provisioned_at' => $site->provisioned_at ?? now(),
        ]);
    }

    /**
     * 执行 $change，然后将站点写入服务器；当服务器拒绝时，
     * 该变更会回滚。
     *
     * @template T
     *
     * @param  callable(): T  $change
     * @return T
     *
     * @throws AgentException
     */
    public function change(Site $site, callable $change): mixed
    {
        return DB::transaction(function () use ($site, $change) {
            $result = $change();
            $this->apply($site);

            return $result;
        });
    }

    /**
     * @throws AgentException
     */
    public function addSubdomain(Site $site, string $name, string $webRoot): Subdomain
    {
        $subdomain = $this->change($site, fn () => $site->subdomains()->create(['name' => $name, 'web_root' => $webRoot]));
        $this->published($site, [$name]);

        return $subdomain;
    }

    /**
     * @throws AgentException
     */
    public function addAlias(Site $site, string $name, bool $createZone = false): void
    {
        $this->change($site, fn () => $site->update(['aliases' => [...($site->aliases ?? []), $name]]));
        $this->published($site, [$name], $createZone);
    }

    /**
     * @param  array{kind: string, source: string, with_www?: bool, target: string, code: int, keep_path: bool}  $values
     *
     * @throws AgentException
     */
    public function addRedirect(Site $site, array $values, bool $createZone = false): SiteRedirect
    {
        $redirect = $this->change($site, fn () => $site->redirects()->create($values));
        if ($redirect->isDomain()) {
            $this->published($site, $redirect->hosts(), $createZone);
        }

        return $redirect;
    }

    /**
     * @param  array{target: string, code: int, keep_path: bool}  $values
     * @return array<string, mixed> 变更前的值，用于撤销
     *
     * @throws AgentException
     */
    public function updateRedirect(Site $site, SiteRedirect $redirect, array $values): array
    {
        $before = $redirect->only(['target', 'code', 'keep_path']);
        $this->change($site, fn () => $redirect->update($values));

        return $before;
    }

    /**
     * 从站点和服务器移除一个子域、别名或重定向；其文件与区域保留。
     * 返回一个撤销令牌。
     *
     * @param  'subdomain'|'alias'|'redirect'  $kind
     *
     * @throws AgentException
     */
    public function remove(Site $site, string $kind, string|int $key): ?string
    {
        $saved = ['site_id' => $site->id, 'kind' => $kind];
        $hosts = [];
        $this->change($site, function () use ($site, $kind, $key, &$saved, &$hosts) {
            switch ($kind) {
                case 'subdomain':
                    $sub = $site->subdomains()->findOrFail($key);
                    $saved['row'] = $sub->only(['name', 'web_root']);
                    $hosts = [$sub->name];
                    $sub->delete();
                    break;
                case 'alias':
                    abort_unless(in_array($key, $site->aliases ?? [], true), 404);
                    $saved['row'] = ['name' => $key];
                    $hosts = [$key];
                    $site->update(['aliases' => array_values(array_diff($site->aliases ?? [], [$key]))]);
                    break;
                default:
                    $redirect = $site->redirects()->findOrFail($key);
                    $saved['row'] = $redirect->only(['kind', 'source', 'with_www', 'target', 'code', 'keep_path']);
                    $hosts = $redirect->hosts();
                    $redirect->delete();
            }
        });
        $saved['dns'] = array_values(array_filter(array_map(fn ($h) => $this->zones->removeHost($h), $hosts)));

        $token = Str::random(24);
        Cache::put('site-domain-undo:'.$token, $saved, self::UNDO_SECONDS);

        return $token;
    }

    /**
     * 恢复 remove() 移除的内容，除非该名称此后已被占用。
     * 返回面向用户的消息；令牌过期时为 null。
     *
     * @throws AgentException
     */
    public function undo(Site $site, string $token): ?string
    {
        $saved = Cache::get('site-domain-undo:'.$token);
        if ($saved === null || $saved['site_id'] !== $site->id) {
            return null;
        }
        $row = $saved['row'];
        $name = $row['name'] ?? $row['source'];
        if (($saved['kind'] !== 'redirect' || $row['kind'] === SiteRedirect::DOMAIN) && ($taken = $this->taken($name))) {
            Cache::forget('site-domain-undo:'.$token);

            return __('Could not undo: :taken', ['taken' => $taken]);
        }
        $this->change($site, fn () => match ($saved['kind']) {
            'subdomain' => $site->subdomains()->create($row),
            'alias' => $site->update(['aliases' => [...($site->aliases ?? []), $row['name']]]),
            default => $site->redirects()->create($row),
        });
        Cache::forget('site-domain-undo:'.$token);
        foreach ($saved['dns'] as $dnsToken) {
            $this->zones->undo($dnsToken);
        }

        return __('Undone.');
    }

    /**
     * 新名称生效之后：其 DNS（当区域在本服务器时）以及
     * 站点的证书。
     *
     * @param  list<string>  $names
     */
    public function published(Site $site, array $names, bool $createZone = false): void
    {
        foreach ($names as $name) {
            $this->zones->addHost($name, $site, $createZone && ! str_starts_with($name, 'www.'));
        }
        $this->extendCertificate($site->fresh());
    }

    /**
     * 当站点的证书（或其待处理的请求）未覆盖所有名称时，重新向
     * Let's Encrypt 申请。DNS 尚未指向此处的名称由 IssueCertificate
     * 排除，并由每小时的 cpx:ssl-renew 补上。上传的证书保持不变。
     */
    public function extendCertificate(Site $site): bool
    {
        $certificate = $site->certificate;
        if ($certificate !== null && ! $certificate->isLetsEncrypt()) {
            return false;
        }
        if ($certificate === null && ! Setting::get('ssl.auto', true) && $site->certificates()->doesntExist()) {
            return false;
        }
        if ($certificate?->status === CertificateStatus::Issuing || $site->pendingCertificate()?->status === CertificateStatus::Issuing) {
            return false;
        }
        // 为在此处无法解析的名称重新签发，只会再次获得同样的证书
        // （并计入 Let's Encrypt 的限额）。
        if ($certificate !== null && array_filter($this->missing($site, $certificate), fn ($n) => $this->pointing($n)['ok']) === []) {
            return false;
        }
        if ($certificate?->isWildcard()) {
            // 通配符只能通过同一域名的 DNS 验证来扩展。
            return false;
        }
        $this->certificates->letsEncrypt($site, auto: true);

        return true;
    }

    /**
     * 站点响应但 $certificate 未覆盖的名称。
     *
     * @return list<string>
     */
    public function missing(Site $site, Certificate $certificate): array
    {
        return array_values(array_filter($site->hostnames(), fn ($n) => ! self::covers($certificate->domains ?? [], $n)));
    }

    /**
     * 为 $names 签发的证书是否可用于 $host。
     *
     * @param  list<string>  $names
     */
    public static function covers(array $names, string $host): bool
    {
        foreach ($names as $n) {
            if ($n === $host || (str_starts_with($n, '*.') && Str::after($host, '.') === substr($n, 2) && substr_count($host, '.') === substr_count($n, '.'))) {
                return true;
            }
        }

        return false;
    }

    /**
     * 名称当前所处的状态：已通过 HTTPS 提供，正在等待证书
     * 或等待其 DNS 指向此处。
     *
     * @return array{badge: Badge, hint: string}
     */
    public function state(Site $site, string $name): array
    {
        $certificate = $site->certificate;
        if ($certificate?->isInstalled() && self::covers($certificate->domains ?? [], $name)) {
            return ['badge' => new Badge('HTTPS', 'ok'), 'hint' => 'Sertifikada; '.$certificate->issuerLabel()];
        }
        $pointing = $this->pointing($name);
        if (! $pointing['ok']) {
            $here = implode(', ', $this->dns->serverAddresses()) ?: 'unknown';
            $there = $pointing['found'] === [] ? __('does not resolve to any address') : __('resolves to :found', ['found' => implode(', ', $pointing['found'])]);

            return ['badge' => new Badge(__('DNS does not point here yet'), 'warn'), 'hint' => __('Now :there; this server :here. It opens over HTTP; the certificate is added once DNS is fixed.', ['there' => $there, 'here' => $here])];
        }
        if ($certificate?->status === CertificateStatus::Issuing || $site->pendingCertificate()?->status === CertificateStatus::Issuing) {
            return ['badge' => new Badge(__('Getting the certificate'), 'info', busy: true), 'hint' => __('The Let\'s Encrypt certificate is being renewed with this name.')];
        }
        if ($certificate !== null && ! $certificate->isLetsEncrypt()) {
            return ['badge' => new Badge(__('Not covered by the certificate'), 'warn'), 'hint' => __('The uploaded certificate does not have this name; it opens over HTTP.')];
        }
        if ($certificate?->isWildcard()) {
            return ['badge' => new Badge(__('Not covered by the certificate'), 'warn'), 'hint' => __('The wildcard certificate does not cover this name; it opens over HTTP.')];
        }

        return ['badge' => new Badge(__('HTTP only'), 'muted'), 'hint' => __('Not in the certificate yet.')];
    }

    /**
     * $name 的公共 DNS，缓存五分钟。
     *
     * @return array{ok: bool, found: list<string>, proxied: bool}
     */
    private function pointing(string $name): array
    {
        return Cache::remember('cpx.dns-points:'.$name, 300, fn () => $this->dns->check($name));
    }

    /**
     * 新子域可用的空闲目录：subdomains/<label>。
     */
    public static function defaultRoot(string $label): string
    {
        return Subdomain::FOLDER.'/'.$label;
    }

    /**
     * $root 不能作为子域文档根目录的原因；可以时为 null。
     */
    public static function rootProblem(string $root): ?string
    {
        if ($root === '' || strlen($root) > 200 || ! preg_match('#^[A-Za-z0-9_][A-Za-z0-9._-]*(/[A-Za-z0-9_][A-Za-z0-9._-]*)*$#', $root)) {
            return __('Write a path relative to the site folder, for example public_html/blog. It cannot start with a dot or /.');
        }
        if ($root === 'logs' || str_starts_with($root, 'logs/')) {
            return __('The log folder cannot be the document root.');
        }

        return null;
    }
}
