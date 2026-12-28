<?php

namespace App\Services\Cloudflare;

use App\Enums\CertificateStatus;
use App\Models\DnsRecord;
use App\Models\DnsZone;
use App\Models\Site;
use App\Support\DnsRecords;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * 使区域的记录在面板与 Cloudflare 两侧保持双向一致。
 *
 * 每条记录会记住其 Cloudflare id、上次同步时的状态（哈希）以及
 * Cloudflare 最后一次修改它的时间。因此同步可以判断：
 *
 *  - 自上次同步后在面板中更改 → 写入 Cloudflare（两侧都改了同一条
 *    记录时，以面板为准）；
 *  - 仅在 Cloudflare 更改 → 导入面板；
 *  - 在面板中删除（其 id 已知且此处已不存在）→ 在 Cloudflare 删除；
 *  - 在 Cloudflare 删除且此处未更改 → 在此处删除；
 *  - 在 Cloudflare 新增（未见过的 id）→ 在此处添加；
 *  - 在面板中新增 → 添加到 Cloudflare。
 *
 * 面板不保留类型的记录在 Cloudflare 保持不动。
 * 顶点处的名称服务器记录属于 Cloudflare，永不写入。
 */
class CloudflareSync
{
    public function __construct(private readonly CloudflareSettings $settings) {}

    /**
     * 同步记录并刷新该区域所展示的 Cloudflare 状态。返回各操作的
     * 计数；记录错误（Cloudflare 拒绝的写入）会被收集，最后一次性抛出，
     * 以免一条错误记录阻塞其他记录。
     *
     * @return array{created: int, updated: int, deleted: int, imported: int, removed: int}
     *
     * @throws CloudflareException
     */
    public function sync(DnsZone $zone): array
    {
        $account = $zone->cloudflareAccount ?? throw new CloudflareException(__('Cloudflare account not found.'));
        $api = CloudflareApi::for($account->token);
        $zoneId = (string) $zone->cloudflare_zone_id;

        $this->refreshInfo($zone, $api);

        $remote = [];
        foreach ($api->records($zoneId) as $cf) {
            $rec = CloudflareRecords::fromCloudflare($cf, $zone->name, $zone->default_ttl);
            if ($rec !== null && isset($cf['id'])) {
                $remote[(string) $cf['id']] = ['cf' => $cf, 'rec' => $rec, 'modified' => self::modified($cf)];
            }
        }
        $known = array_flip($zone->cloudflare_known_ids ?? []);
        $records = $zone->records()->orderBy('id')->get()->reject(fn (DnsRecord $r) => ! self::synced($r));
        $this->decideProxied($zone, $records);

        // 在面板中被重写过的记录（撤销、重置）丢失了 id：按它们
        // 的内容重新找到它们。
        $claimed = $records->pluck('cloudflare_id')->filter()->flip()->all();
        foreach ($records->whereNull('cloudflare_id') as $r) {
            foreach ($remote as $id => $x) {
                if (! isset($claimed[$id]) && CloudflareRecords::identity($x['rec']) === CloudflareRecords::identity($r)) {
                    $r->cloudflare_id = $id;
                    $r->proxied ??= $x['rec']['proxied'];
                    $claimed[$id] = true;
                    break;
                }
            }
        }

        $done = ['created' => 0, 'updated' => 0, 'deleted' => 0, 'imported' => 0, 'removed' => 0];
        $errors = [];
        foreach ($records as $r) {
            $id = $r->cloudflare_id;
            $dirty = $r->cloudflare_hash !== CloudflareRecords::hash($r);
            try {
                if ($id !== null && isset($remote[$id])) {
                    $x = $remote[$id];
                    $theirs = $r->cloudflare_modified_at !== null && $x['modified']->gt($r->cloudflare_modified_at);
                    if ($dirty && ! $this->same($r, $x['cf'], $zone)) {
                        $this->remember($r, $api->updateRecord($zoneId, $id, CloudflareRecords::toCloudflare($r, $zone->name)));
                        $done['updated']++;
                    } elseif (! $dirty && $theirs) {
                        $r->fill(array_intersect_key($x['rec'], array_flip(['name', 'type', 'content', 'priority', 'ttl', 'proxied'])));
                        $this->remember($r, $x['cf']);
                        $done['imported']++;
                    } else {
                        $this->remember($r, $x['cf']);
                    }
                } elseif ($id !== null && ! $dirty) {
                    // 已在 Cloudflare 删除。
                    $r->delete();
                    $done['removed']++;
                } else {
                    $this->remember($r, $api->createRecord($zoneId, CloudflareRecords::toCloudflare($r, $zone->name)));
                    $done['created']++;
                }
            } catch (CloudflareException $e) {
                if ($e->isAuthorization()) {
                    throw $e;
                }
                $errors[] = $r->type.' '.DnsRecords::fqdn($r->name, $zone->name).': '.$e->getMessage();
            }
        }

        // 存在于 Cloudflare 而面板中完全没有的记录。
        $have = $zone->records()->whereNotNull('cloudflare_id')->pluck('cloudflare_id')->flip()->all();
        foreach ($remote as $id => $x) {
            if (isset($have[$id])) {
                continue;
            }
            if (isset($known[$id])) {
                // 自上次同步以来在面板中被删除。
                try {
                    $api->deleteRecord($zoneId, $id);
                    $done['deleted']++;
                } catch (CloudflareException $e) {
                    if ($e->isAuthorization()) {
                        throw $e;
                    }
                    $errors[] = $x['rec']['type'].' '.$x['cf']['name'].': '.$e->getMessage();
                    $have[$id] = true;
                }

                continue;
            }
            $r = $zone->records()->make(array_intersect_key($x['rec'], array_flip(['name', 'type', 'content', 'priority', 'ttl', 'proxied'])));
            $this->remember($r, $x['cf']);
            $have[$id] = true;
            $done['imported']++;
        }

        $ids = $zone->records()->whereNotNull('cloudflare_id')->pluck('cloudflare_id')->values()->all();
        $zone->forceFill(['cloudflare_known_ids' => $ids, 'cloudflare_synced_at' => now()])->saveQuietly();

        if ($errors !== []) {
            throw new CloudflareException(implode("\n", array_slice($errors, 0, 5)));
        }

        return $done;
    }

    /**
     * 读取该区域在 Cloudflare 的状态（pending 或 active、其名称
     * 服务器、SSL 模式、DNSSEC），并在站点证书就绪后将 SSL 模式
     * 设为 Full (strict)。
     *
     * @throws CloudflareException
     */
    public function refreshInfo(DnsZone $zone, ?CloudflareApi $api = null): void
    {
        $api ??= CloudflareApi::for($zone->cloudflareAccount->token);
        $id = (string) $zone->cloudflare_zone_id;
        $cf = $api->zone($id);
        $info = $zone->cloudflare_info ?? [];
        $info['status'] = $cf['status'] ?? null;
        $info['name_servers'] = array_values($cf['name_servers'] ?? []);
        $info['original_name_servers'] = array_values($cf['original_name_servers'] ?? []);
        $info['account_name'] = $cf['account']['name'] ?? ($info['account_name'] ?? null);
        try {
            $info['ssl'] = $api->sslMode($id);
            unset($info['ssl_error']);
        } catch (CloudflareException $e) {
            $info['ssl'] = null;
            $info['ssl_error'] = $e->getMessage();
        }
        try {
            $dnssec = $api->dnssec($id);
            $info['dnssec'] = ['status' => $dnssec['status'] ?? null, 'ds' => $dnssec['ds'] ?? null];
        } catch (CloudflareException) {
            $info['dnssec'] = null;
        }

        if ($this->settings->strictSsl() && empty($info['ssl_set']) && $info['ssl'] !== null && $info['ssl'] !== 'strict' && $this->certificateReady($zone)) {
            try {
                $api->setSslMode($id, 'strict');
                $info['ssl'] = 'strict';
                $info['ssl_set'] = now()->toIso8601String();
            } catch (CloudflareException $e) {
                $info['ssl_error'] = $e->getMessage();
            }
        }
        $info['checked_at'] = now()->toIso8601String();
        $zone->forceFill(['cloudflare_info' => $info])->saveQuietly();
    }

    /**
     * 区域内的站点是否已为其域名准备了可用的证书，
     * 以免 Cloudflare 的 Full (strict) 模式导致其不可用。
     */
    public function certificateReady(DnsZone $zone): bool
    {
        $sites = Site::with('certificate')->where('domain', $zone->name)->orWhere('domain', 'like', '%.'.$zone->name)->get();
        foreach ($sites as $site) {
            $c = $site->certificate;
            if ($c !== null && $c->status === CertificateStatus::Active && $c->isInstalled() && ! $c->isExpired()) {
                return true;
            }
        }

        return false;
    }

    /**
     * 为 Cpx 写入的记录（尚未做出选择）赋予代理设置：当设置允许时，
     * 站点响应的名称经过代理；其余一切（邮件、Webmail、FTP、
     * 面板）则从不经过。
     *
     * @param  Collection<int, DnsRecord>  $records
     */
    public function decideProxied(DnsZone $zone, Collection $records): void
    {
        $undecided = $records->filter(fn (DnsRecord $r) => $r->proxied === null && $r->canBeProxied());
        if ($undecided->isEmpty()) {
            return;
        }
        $hosts = $this->settings->proxySites() ? $this->siteHosts($zone) : [];
        foreach ($undecided as $r) {
            $r->proxied = isset($hosts[DnsRecords::fqdn($r->name, $zone->name)]);
            $r->saveQuietly();
        }
    }

    /**
     * 区域内的站点所响应的名称。
     *
     * @return array<string, true>
     */
    public function siteHosts(DnsZone $zone): array
    {
        $hosts = [];
        $sites = Site::where('domain', $zone->name)->orWhere('domain', 'like', '%.'.$zone->name)->get();
        foreach ($sites as $site) {
            foreach ($site->hostnames() as $h) {
                if ($h === $zone->name || str_ends_with($h, '.'.$zone->name)) {
                    $hosts[$h] = true;
                }
            }
        }

        return $hosts;
    }

    /**
     * 记录是否在两侧保持一致：Cloudflare 自身的名称服务器记录
     * 则不需要。
     */
    public static function synced(DnsRecord $r): bool
    {
        return ! ($r->type === 'NS' && $r->name === '@');
    }

    /**
     * 记录 Cloudflare 目前对 $r 所拥有的内容并保存。
     *
     * @param  array<string, mixed>  $cf
     */
    private function remember(DnsRecord $r, array $cf): void
    {
        DB::transaction(function () use ($r, $cf) {
            $r->cloudflare_id = (string) ($cf['id'] ?? $r->cloudflare_id);
            $r->cloudflare_modified_at = self::modified($cf);
            $r->cloudflare_hash = CloudflareRecords::hash($r);
            $r->saveQuietly();
        });
    }

    /**
     * Cloudflare 的副本是否已与面板一致（经代理记录的 TTL
     * 始终使用 Cloudflare 自己的值）。
     *
     * @param  array<string, mixed>  $cf
     */
    private function same(DnsRecord $r, array $cf, DnsZone $zone): bool
    {
        $theirs = CloudflareRecords::fromCloudflare($cf, $zone->name, $r->ttl);
        if ($theirs === null || CloudflareRecords::identity($theirs) !== CloudflareRecords::identity($r)) {
            return false;
        }
        if ($r->canBeProxied() && (bool) $theirs['proxied'] !== (bool) $r->proxied) {
            return false;
        }

        return ($r->canBeProxied() && $r->proxied) || $theirs['ttl'] === $r->ttl;
    }

    /**
     * @param  array<string, mixed>  $cf
     */
    private static function modified(array $cf): Carbon
    {
        return isset($cf['modified_on']) ? Carbon::parse($cf['modified_on']) : now();
    }
}
