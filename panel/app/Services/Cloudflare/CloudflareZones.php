<?php

namespace App\Services\Cloudflare;

use App\Enums\ZoneStatus;
use App\Jobs\SyncDnsZone;
use App\Models\CloudflareAccount;
use App\Models\DnsRecord;
use App\Models\DnsZone;
use App\Models\Site;
use App\Services\Dns\DnsSettings;
use App\Services\Dns\ZoneTemplate;
use App\Support\DnsRecords;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * 将区域托管到 Cloudflare 并从中迁回：在已连接的账户中查找域名，
 * 比较其中记录与面板记录，并按所选方案连接区域。
 */
class CloudflareZones
{
    /** 按行类型区分的差异处理方式。 */
    public const CHOICES = [
        'differ' => ['cpx', 'cloudflare'],
        'cloudflare' => ['import', 'delete'],
        'cpx' => ['push', 'drop'],
    ];

    public function __construct(
        private readonly DnsSettings $dns,
        private readonly ZoneTemplate $template,
        private readonly CloudflareSettings $settings,
    ) {}

    /**
     * 校验令牌，并填入 Cloudflare 对该令牌的说明。
     *
     * @throws CloudflareException
     */
    public function check(CloudflareAccount $account): CloudflareAccount
    {
        $api = CloudflareApi::for($account->token);
        try {
            $status = $api->verify();
            if ($status !== 'active') {
                throw new CloudflareException(__('The token is not active (:status).', ['status' => $status ?: '?']));
            }
            try {
                $accounts = $api->accounts();
            } catch (CloudflareException) {
                $accounts = [];
            }
            $count = $api->zoneCount();
            // 读取它能看到的某个区域的 SSL 模式，说明令牌具有
            // Zone Settings 权限；添加区域则需要它能看到某个账户。
            $ssl = false;
            if ($count > 0) {
                try {
                    $first = $api->zones()[0] ?? null;
                    $ssl = $first !== null && $api->sslMode((string) $first['id']) !== '';
                } catch (CloudflareException) {
                    $ssl = false;
                }
            }
            $account->fill([
                'account_id' => $accounts[0]['id'] ?? null,
                'account_name' => $accounts[0]['name'] ?? null,
                'zones_count' => $count,
                'checks' => ['dns' => $count > 0, 'ssl' => $ssl, 'create' => $accounts !== []],
                'status' => CloudflareAccount::OK,
                'last_error' => null,
                'checked_at' => now(),
            ]);
        } catch (CloudflareException $e) {
            $account->fill(['status' => CloudflareAccount::INVALID, 'last_error' => $e->getMessage(), 'checked_at' => now()]);
            if ($account->exists) {
                $account->save();
            }

            throw $e;
        }
        if ($account->exists) {
            $account->save();
        }

        return $account;
    }

    /**
     * 托管 $domain 的已连接账户与 Cloudflare 区域（其自身区域
     * 或父级区域），找不到时为 null。
     *
     * @return array{account: CloudflareAccount, zone: array<string, mixed>}|null
     */
    public function find(string $domain): ?array
    {
        $names = [];
        $labels = explode('.', $domain);
        for ($i = 0; $i < count($labels) - 1; $i++) {
            $names[] = implode('.', array_slice($labels, $i));
        }
        foreach (CloudflareAccount::where('status', CloudflareAccount::OK)->orderBy('id')->get() as $account) {
            $api = CloudflareApi::for($account->token);
            foreach ($names as $name) {
                try {
                    $zones = $api->zones($name);
                } catch (CloudflareException) {
                    continue 2;
                }
                foreach ($zones as $z) {
                    if (($z['name'] ?? null) === $name) {
                        return ['account' => $account, 'zone' => $z];
                    }
                }
            }
        }

        return null;
    }

    /**
     * 将 $domain 添加到 Cloudflare 上的账户中（需要 Zone → Zone → Edit 权限）。
     *
     * @return array<string, mixed>
     *
     * @throws CloudflareException
     */
    public function create(CloudflareAccount $account, string $domain): array
    {
        if ($account->account_id === null) {
            throw new CloudflareException(__('This token shows no Cloudflare account; add the domain at Cloudflare.'));
        }

        return CloudflareApi::for($account->token)->createZone($account->account_id, $domain);
    }

    /**
     * 新站点在其 Cloudflare 区域中所需的记录：其地址记录（Cpx 的
     * 记录优先于现有记录），以及模板中 Cloudflare 在该名称下
     * 没有任何记录的其他行。
     *
     * @return list<array{name: string, type: string, content: string, priority: ?int, ttl: int}>
     */
    public function siteRecords(Site $site, string $zoneName): array
    {
        $label = $site->domain === $zoneName ? '@' : substr($site->domain, 0, -strlen('.'.$zoneName));
        $ttl = $this->dns->defaultTtl();
        $this->template->detectAddresses();
        $out = [];
        foreach (['A' => $this->dns->ipv4(), 'AAAA' => $this->dns->ipv6()] as $type => $ip) {
            if ($ip !== null) {
                $out[] = ['name' => $label, 'type' => $type, 'content' => $ip, 'priority' => null, 'ttl' => $ttl];
            }
        }
        if (in_array('www.'.$site->domain, $site->aliases ?? [], true)) {
            $out[] = ['name' => $label === '@' ? 'www' : 'www.'.$label, 'type' => 'CNAME', 'content' => $site->domain.'.', 'priority' => null, 'ttl' => $ttl];
        }

        return $out;
    }

    /**
     * 比较面板与 Cloudflare 的记录。每一行是两者存在差异的一个名称
     * （以及记录类型），并附带默认选择；$siteNames 是正在为其创建
     * 站点、且面板地址记录优先的名称。
     *
     * @param  list<array{name: string, type: string, content: string, priority: ?int, ttl?: int, id?: int}>  $panel
     * @param  list<array<string, mixed>>  $cloudflare  按 API 返回格式给出的 Cloudflare 记录
     * @param  list<string>|null  $siteNames  相对名称；连接现有区域时为 null
     * @return array{same: int, rows: list<array{key: string, kind: string, name: string, type: string, cloudflare: list<string>, cpx: list<string>, choice: string}>}
     */
    public function compare(string $zone, int $defaultTtl, array $panel, array $cloudflare, ?array $siteNames = null): array
    {
        $theirs = [];
        foreach ($cloudflare as $cf) {
            $rec = CloudflareRecords::fromCloudflare($cf, $zone, $defaultTtl);
            if ($rec !== null) {
                $theirs[] = $rec + ['cf_id' => (string) ($cf['id'] ?? '')];
            }
        }
        $ours = array_values(array_filter($panel, fn ($r) => ! ($r['type'] === 'NS' && $r['name'] === '@')));

        // 两侧相同。
        $same = 0;
        foreach ($ours as $i => $o) {
            foreach ($theirs as $j => $t) {
                if (CloudflareRecords::identity($o) === CloudflareRecords::identity($t)) {
                    unset($ours[$i], $theirs[$j]);
                    $same++;
                    break;
                }
            }
        }

        $groups = [];
        foreach ($ours as $o) {
            $groups[self::group($o)]['cpx'][] = $o;
        }
        foreach ($theirs as $t) {
            $groups[self::group($t)]['cloudflare'][] = $t;
        }
        ksort($groups);
        $rows = [];
        foreach ($groups as $key => $g) {
            $s = $g['cpx'] ?? [];
            $c = $g['cloudflare'] ?? [];
            $first = $s[0] ?? $c[0];
            $kind = $s !== [] && $c !== [] ? 'differ' : ($s !== [] ? 'cpx' : 'cloudflare');
            $choice = match ($kind) {
                'differ' => $siteNames === null || (in_array($first['name'], $siteNames, true) && in_array($first['type'], DnsRecord::PROXIABLE, true)) ? 'cpx' : 'cloudflare',
                'cpx' => 'push',
                default => 'import',
            };
            $types = array_values(array_unique(array_map(fn ($r) => $r['type'], [...$s, ...$c])));
            $rows[] = [
                'key' => md5($key),
                'kind' => $kind,
                'name' => $first['name'],
                'type' => implode('/', $types),
                'cloudflare' => array_map(fn ($r) => self::display($r, count($types) > 1), $c),
                'cpx' => array_map(fn ($r) => self::display($r, count($types) > 1), $s),
                'choice' => $choice,
                'group' => $key,
            ];
        }

        return ['same' => $same, 'rows' => $rows];
    }

    /**
     * 新站点将会替换掉的 Cloudflare 记录（即"添加站点"页面在创建
     * 站点前所展示的内容）。
     *
     * @return array{zone: string, changes: list<array{name: string, type: string, from: list<string>, to: list<string>}>, kept: int}
     *
     * @throws CloudflareException
     */
    public function preview(CloudflareAccount $account, array $cfZone, string $domain, bool $www): array
    {
        $site = new Site(['domain' => $domain, 'aliases' => $www ? ['www.'.$domain] : []]);
        $zoneName = (string) $cfZone['name'];
        $remote = CloudflareApi::for($account->token)->records((string) $cfZone['id']);
        $panel = $this->siteRecords($site, $zoneName);
        $names = array_values(array_unique(array_column($panel, 'name')));
        $plan = $this->compare($zoneName, $this->dns->defaultTtl(), $panel, $remote, $names);
        $changes = [];
        foreach ($plan['rows'] as $row) {
            if ($row['kind'] === 'differ' && $row['choice'] === 'cpx') {
                $changes[] = ['name' => DnsRecords::fqdn($row['name'], $zoneName), 'type' => $row['type'], 'from' => $row['cloudflare'], 'to' => $row['cpx']];
            } elseif ($row['kind'] === 'cpx') {
                $changes[] = ['name' => DnsRecords::fqdn($row['name'], $zoneName), 'type' => $row['type'], 'from' => [], 'to' => $row['cpx']];
            }
        }
        $kept = count(array_filter($remote, fn ($cf) => CloudflareRecords::fromCloudflare($cf, $zoneName, 3600) !== null)) - array_sum(array_map(fn ($c) => count($c['from']), $changes));

        return ['zone' => $zoneName, 'changes' => $changes, 'kept' => max(0, $kept)];
    }

    /**
     * 在 Cloudflare 为新站点配置 DNS：Cloudflare 区域对应的面板区域
     * 会采用 Cloudflare 的记录，并以站点自身的地址记录取代其中
     * 已有的记录。$proxied 决定它们的代理设置。
     *
     * @param  array<string, mixed>  $cfZone
     *
     * @throws CloudflareException
     */
    public function attachSite(Site $site, CloudflareAccount $account, array $cfZone, bool $proxied): DnsZone
    {
        $zoneName = (string) $cfZone['name'];
        $remote = CloudflareApi::for($account->token)->records((string) $cfZone['id']);
        $zone = DnsZone::where('name', $zoneName)->first();
        $panel = $this->siteRecords($site, $zoneName);
        if ($zone !== null) {
            $panel = [...$zone->records->map(fn (DnsRecord $r) => $r->toRecord())->all(), ...$panel];
        }
        $names = array_values(array_unique(array_column($this->siteRecords($site, $zoneName), 'name')));
        $plan = $this->compare($zoneName, $this->dns->defaultTtl(), $panel, $remote, $names);
        $choices = array_column($plan['rows'], 'choice', 'key');

        $zone ??= new DnsZone([
            'name' => $zoneName,
            'site_id' => $site->domain === $zoneName ? $site->id : null,
            'hostmaster' => $this->dns->hostmaster(),
            'default_ttl' => $this->dns->defaultTtl(),
            ...$this->dns->soa(),
        ]);
        $siteNames = array_flip($names);
        $this->connect($zone, $account, $cfZone, $remote, $panel, $choices, function (array $r) use ($siteNames, $proxied) {
            return isset($siteNames[$r['name']]) && in_array($r['type'], DnsRecord::PROXIABLE, true) ? $proxied : null;
        });

        return $zone;
    }

    /**
     * 按比较结果中的选择（行键 => 选择）把现有区域连接到 Cloudflare；
     * 未做选择的行保持默认。
     *
     * @param  array<string, mixed>  $cfZone
     * @param  array<string, string>  $choices
     *
     * @throws CloudflareException
     */
    public function attach(DnsZone $zone, CloudflareAccount $account, array $cfZone, array $choices): void
    {
        $remote = CloudflareApi::for($account->token)->records((string) $cfZone['id']);
        $panel = $zone->records()->get()->map(fn (DnsRecord $r) => $r->toRecord())->all();
        $plan = $this->compare($zone->name, $zone->default_ttl, $panel, $remote);
        $picked = [];
        foreach ($plan['rows'] as $row) {
            $c = $choices[$row['key']] ?? $row['choice'];
            $picked[$row['key']] = in_array($c, self::CHOICES[$row['kind']], true) ? $c : $row['choice'];
        }
        $this->connect($zone, $account, $cfZone, $remote, $panel, $picked, fn () => null);
    }

    /**
     * 停止为该区域使用 Cloudflare：改由本服务器的 DNS 以面板记录
     * 继续提供解析。Cloudflare 侧不做任何更改。
     */
    public function detach(DnsZone $zone): void
    {
        DB::transaction(function () use ($zone) {
            if ($zone->records()->where('name', '@')->where('type', 'NS')->doesntExist()) {
                foreach ($this->template->records($zone->name, true) as $r) {
                    if ($zone->records()->where('name', $r['name'])->where('type', $r['type'])->where('content', $r['content'])->doesntExist()) {
                        $zone->records()->create($r);
                    }
                }
            }
            $zone->records()->update(['cloudflare_id' => null, 'cloudflare_hash' => null, 'cloudflare_modified_at' => null]);
            $zone->update([
                'cloudflare_account_id' => null,
                'cloudflare_zone_id' => null,
                'cloudflare_info' => null,
                'cloudflare_known_ids' => null,
                'cloudflare_synced_at' => null,
                'status' => ZoneStatus::Syncing,
                'last_error' => null,
            ]);
        });
        SyncDnsZone::dispatch($zone);
    }

    /**
     * 为该区域开启或关闭 Cloudflare 的 DNSSEC。
     *
     * @throws CloudflareException
     */
    public function setDnssec(DnsZone $zone, bool $on): void
    {
        $res = CloudflareApi::for($zone->cloudflareAccount->token)->setDnssec((string) $zone->cloudflare_zone_id, $on);
        $info = $zone->cloudflare_info ?? [];
        $info['dnssec'] = ['status' => $res['status'] ?? ($on ? 'pending' : 'disabled'), 'ds' => $res['ds'] ?? null];
        $zone->forceFill(['cloudflare_info' => $info])->saveQuietly();
    }

    /**
     * 设置该区域的 SSL/TLS 模式。
     *
     * @throws CloudflareException
     */
    public function setSsl(DnsZone $zone, string $mode): void
    {
        CloudflareApi::for($zone->cloudflareAccount->token)->setSslMode((string) $zone->cloudflare_zone_id, $mode);
        $info = $zone->cloudflare_info ?? [];
        $info['ssl'] = $mode;
        unset($info['ssl_error']);
        $zone->forceFill(['cloudflare_info' => $info])->saveQuietly();
    }

    /**
     * 从 Cloudflare 缓存中清除该站点的页面。若区域中仅有这一个
     * 站点，则整体清除。
     *
     * @throws CloudflareException
     */
    public function purge(Site $site): void
    {
        $zone = $this->zoneOf($site) ?? throw new CloudflareException(__('This site\'s DNS is not at Cloudflare.'));
        $others = Site::whereKeyNot($site->id)->where(fn ($q) => $q->where('domain', $zone->name)->orWhere('domain', 'like', '%.'.$zone->name))->exists();
        CloudflareApi::for($zone->cloudflareAccount->token)->purge((string) $zone->cloudflare_zone_id, $others ? $site->hostnames() : []);
    }

    /**
     * 托管该站点域名的 Cloudflare 区域（若其 DNS 位于 Cloudflare）。
     */
    public function zoneOf(Site $site): ?DnsZone
    {
        $labels = explode('.', $site->domain);
        $names = [];
        for ($i = 0; $i < count($labels) - 1; $i++) {
            $names[] = implode('.', array_slice($labels, $i));
        }

        return DnsZone::with('cloudflareAccount')->whereIn('name', $names)->whereNotNull('cloudflare_zone_id')->whereNotNull('cloudflare_account_id')
            ->orderByRaw('length(name) desc')->first();
    }

    /**
     * 按比较结果中的选择写入区域记录，并将其切换到 Cloudflare；
     * 随后的同步会写入存在差异的内容。
     *
     * @param  array<string, mixed>  $cfZone
     * @param  list<array<string, mixed>>  $remote
     * @param  list<array<string, mixed>>  $panel
     * @param  array<string, string>  $choices  行键 => 选择
     * @param  callable(array<string, mixed>): ?bool  $proxy  为 Cpx 新增记录选择的代理设置
     */
    private function connect(DnsZone $zone, CloudflareAccount $account, array $cfZone, array $remote, array $panel, array $choices, callable $proxy): void
    {
        $ttl = $zone->default_ttl ?? $this->dns->defaultTtl();
        $byGroup = [];
        $same = [];
        $theirs = [];
        foreach ($remote as $cf) {
            $rec = CloudflareRecords::fromCloudflare($cf, $zone->name, $ttl);
            if ($rec !== null) {
                $theirs[] = ['rec' => $rec, 'cf' => $cf];
            }
        }
        $ours = array_values(array_filter($panel, fn ($r) => ! ($r['type'] === 'NS' && $r['name'] === '@')));
        foreach ($ours as $i => $o) {
            foreach ($theirs as $j => $t) {
                if (CloudflareRecords::identity($o) === CloudflareRecords::identity($t['rec'])) {
                    $same[] = $t;
                    unset($ours[$i], $theirs[$j]);
                    break;
                }
            }
        }
        foreach ($ours as $o) {
            $byGroup[md5(self::group($o))]['cpx'][] = $o;
        }
        foreach ($theirs as $t) {
            $byGroup[md5(self::group($t['rec']))]['cloudflare'][] = $t;
        }

        // 区域最终包含的记录：保留 Cloudflare 记录时采用 Cloudflare 的
        // （连同其 id），记录以面板为准则采用面板的。
        $final = [];
        foreach ($same as $t) {
            $final[] = ['rec' => $t['rec'], 'cf' => $t['cf']];
        }
        foreach ($byGroup as $key => $g) {
            $choice = $choices[$key] ?? null;
            $keepTheirs = in_array($choice, ['cloudflare', 'import'], true) || ($choice === null && ! isset($g['cpx']));
            $keepOurs = in_array($choice, ['cpx', 'push'], true) || ($choice === null && ! isset($g['cloudflare']));
            if ($keepTheirs) {
                foreach ($g['cloudflare'] ?? [] as $t) {
                    $final[] = ['rec' => $t['rec'], 'cf' => $t['cf']];
                }
            }
            if ($keepOurs) {
                foreach ($g['cpx'] ?? [] as $o) {
                    $final[] = ['rec' => $o, 'cf' => null];
                }
            }
        }

        DB::transaction(function () use ($zone, $account, $cfZone, $remote, $final, $proxy) {
            $zone->fill([
                'cloudflare_account_id' => $account->id,
                'cloudflare_zone_id' => (string) $cfZone['id'],
                'cloudflare_info' => [
                    'status' => $cfZone['status'] ?? null,
                    'name_servers' => array_values($cfZone['name_servers'] ?? []),
                    'original_name_servers' => array_values($cfZone['original_name_servers'] ?? []),
                    'account_name' => $cfZone['account']['name'] ?? $account->account_name,
                ],
                // Cloudflare 当前的所有记录都会被记录：区域不再保留的记录
                // 会由同步在 Cloudflare 删除。
                'cloudflare_known_ids' => array_values(array_filter(array_map(fn ($cf) => isset($cf['id']) && CloudflareRecords::fromCloudflare($cf, $zone->name, 3600) !== null ? (string) $cf['id'] : null, $remote))),
                'cloudflare_synced_at' => null,
                'status' => ZoneStatus::Syncing,
                'last_error' => null,
            ])->save();
            $zone->records()->delete();
            foreach ($final as $f) {
                $r = $zone->records()->make([
                    'name' => $f['rec']['name'],
                    'type' => $f['rec']['type'],
                    'content' => $f['rec']['content'],
                    'priority' => $f['rec']['priority'],
                    'ttl' => $f['rec']['ttl'] ?? $zone->default_ttl,
                    'proxied' => $f['cf'] !== null ? $f['rec']['proxied'] : $proxy($f['rec']),
                ]);
                if ($f['cf'] !== null) {
                    $r->cloudflare_id = (string) $f['cf']['id'];
                    $r->cloudflare_modified_at = isset($f['cf']['modified_on']) ? Carbon::parse($f['cf']['modified_on']) : now();
                    $r->cloudflare_hash = CloudflareRecords::hash($r);
                }
                $r->save();
            }
        });
        $zone->unsetRelation('records');
        SyncDnsZone::dispatch($zone);
    }

    /**
     * 记录比较时所依据的键：同一名称的地址记录（A、AAAA、CNAME）归为
     * 一组，SPF、DMARC 和 DKIM 按其类型分组，其他 TXT 记录逐条比较，
     * 其余按名称与类型比较。
     *
     * @param  array{name: string, type: string, content: string}  $r
     */
    private static function group(array $r): string
    {
        if (in_array($r['type'], DnsRecord::PROXIABLE, true)) {
            return $r['name'].'|ADDR';
        }
        if ($r['type'] === 'TXT') {
            foreach (['v=spf1', 'v=DMARC1', 'v=DKIM1'] as $prefix) {
                if (stripos($r['content'], $prefix) === 0) {
                    return $r['name'].'|TXT|'.$prefix;
                }
            }

            return $r['name'].'|TXT|'.$r['content'];
        }

        return $r['name'].'|'.$r['type'];
    }

    /**
     * @param  array{type: string, content: string, priority: ?int}  $r
     */
    private static function display(array $r, bool $withType): string
    {
        $value = ($r['priority'] !== null ? $r['priority'].' ' : '').rtrim($r['content'], '.');

        return $withType ? $r['type'].' '.$value : $value;
    }
}
