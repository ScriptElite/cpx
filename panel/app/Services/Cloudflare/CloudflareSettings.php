<?php

namespace App\Services\Cloudflare;

use App\Models\Setting;

/**
 * 服务器范围内针对 Cloudflare 上区域的选择项。
 */
class CloudflareSettings
{
    /**
     * 当 Cpx 写入站点地址（域名、www 以及站点响应的其他名称）时，
     * 这些记录是否经过 Cloudflare 的代理。邮件、Webmail 及其他
     * 主机则从不经过。
     */
    public function proxySites(): bool
    {
        return (bool) Setting::get('cloudflare.proxy_sites', true);
    }

    /**
     * 站点的证书就绪后，Cpx 是否将该区域的 SSL/TLS 模式设为
     * Full (strict)。
     */
    public function strictSsl(): bool
    {
        return (bool) Setting::get('cloudflare.strict_ssl', true);
    }

    /**
     * Laravel 部署后是否从 Cloudflare 缓存中清除该站点的页面。
     */
    public function purgeAfterDeploy(): bool
    {
        return (bool) Setting::get('cloudflare.purge_after_deploy', false);
    }

    /**
     * @param  array{proxy_sites?: bool, strict_ssl?: bool, purge_after_deploy?: bool}  $values
     */
    public function save(array $values): void
    {
        foreach ($values as $key => $value) {
            Setting::put('cloudflare.'.$key, (bool) $value);
        }
    }
}
