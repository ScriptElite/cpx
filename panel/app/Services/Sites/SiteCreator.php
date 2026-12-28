<?php

namespace App\Services\Sites;

use App\Enums\SiteStatus;
use App\Jobs\ProvisionSite;
use App\Models\CloudflareAccount;
use App\Models\Customer;
use App\Models\Site;
use App\Models\SystemUser;
use App\Services\Cloudflare\CloudflareException;
use App\Services\Cloudflare\CloudflareZones;
use App\Services\Components\Components;
use App\Services\Customers\Customers;
use App\Services\Dns\Zones;
use App\Services\Mail\MailDomains;
use Illuminate\Support\Facades\DB;

/**
 * 在表单（或 API 请求）通过校验后创建站点：记录、开通任务、
 * 其 DNS 区域，以及套餐包含邮件时其邮件域。"添加站点"和面板
 * API 都经由这里。
 */
class SiteCreator
{
    public function __construct(
        private readonly Customers $customers,
        private readonly Components $components,
        private readonly Zones $zones,
        private readonly MailDomains $mail,
        private readonly CloudflareZones $cloudflare,
    ) {}

    /**
     * 站点 DNS 无法按请求迁到 Cloudflare 时设置；此时站点
     * 的 DNS 区域留在本服务器上。
     */
    public ?string $dnsError = null;

    /**
     * @param  Customer|null  $customer  站点所属客户；将使用其账户
     * @param  Customer|null  $owner  站点最终归属（该客户，或账户本身）
     * @param  string  $preferred  Site::PREFER_*：域名与其 www. 名称中，访客最终使用哪一个
     * @param  array{account: CloudflareAccount, zone: ?array<string, mixed>, proxied: bool}|null  $cloudflare  将站点 DNS 放到 Cloudflare：使用在其中找到的区域，或（zone 为 null 时）向账户添加的区域
     */
    public function create(string $domain, string $account, string $php, bool $www, ?Customer $customer, ?Customer $owner, string $preferred = Site::PREFER_BARE, ?array $cloudflare = null): Site
    {
        $this->dnsError = null;
        $site = DB::transaction(function () use ($domain, $account, $php, $www, $customer, $preferred) {
            $user = $customer !== null ? $this->customers->account($customer) : SystemUser::firstOrCreate(['name' => $account]);

            return $user->sites()->create([
                'domain' => $domain,
                'aliases' => $www && ! str_starts_with($domain, 'www.') ? ['www.'.$domain] : [],
                'php_version' => $php,
                'preferred_host' => in_array($preferred, Site::PREFERRED, true) ? $preferred : Site::PREFER_BARE,
                'web_server' => $this->components->defaultStack(),
                'status' => SiteStatus::Provisioning,
            ]);
        });

        ProvisionSite::dispatch($site);
        // DNS 不等待 Web 服务器：即使开通失败并重试，
        // 区域也会先行发布。
        if ($cloudflare !== null) {
            try {
                $cfZone = $cloudflare['zone'] ?? $this->cloudflare->create($cloudflare['account'], $domain);
                $this->cloudflare->attachSite($site, $cloudflare['account'], $cfZone, $cloudflare['proxied']);
            } catch (CloudflareException $e) {
                report($e);
                $this->dnsError = $e->getMessage();
                $this->zones->forSite($site);
            }
        } else {
            $this->zones->forSite($site);
        }
        if ($owner === null || $owner->package->allows('mail')) {
            $this->mail->forSite($site);
        }

        return $site;
    }
}
