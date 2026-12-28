<?php

namespace App\Services\Dns;

use App\Enums\ZoneStatus;
use App\Jobs\DeleteDnsZone;
use App\Jobs\SyncDnsZone;
use App\Models\CloudflareAccount;
use App\Models\DnsRecord;
use App\Models\DnsZone;
use App\Models\Site;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * 在面板中创建、更改和移除区域，并排队执行让 PowerDNS 跟随的
 * agent 工作。
 */
class Zones
{
    /** 撤销可用的时长，单位为秒。 */
    public const UNDO_SECONDS = 600;

    public function __construct(
        private readonly ZoneTemplate $template,
        private readonly DnsSettings $settings,
    ) {}

    /**
     * 使用模板记录（或仅有 NS 记录）创建一个区域。
     */
    public function create(string $name, ?Site $site = null, bool $empty = false): DnsZone
    {
        $records = $this->template->records($name, $empty);

        $zone = DB::transaction(function () use ($name, $site, $records) {
            $zone = DnsZone::create([
                'name' => $name,
                'site_id' => $site?->id,
                'status' => ZoneStatus::Syncing,
                'hostmaster' => $this->settings->hostmaster(),
                'default_ttl' => $this->settings->defaultTtl(),
                ...$this->settings->soa(),
            ]);
            $zone->records()->createMany($records);

            return $zone;
        });
        SyncDnsZone::dispatch($zone);

        return $zone;
    }

    /**
     * 为新站点配置 DNS：它自己的区域，或当其父域名的区域
     * 托管在此处时，在父域名的区域中添加地址记录（example.com 中的
     * blog.example.com）。若父区域属于其他账号，则为该站点创建它
     * 自己的区域，并从父区域委派。返回所创建的区域（若有）。
     */
    public function forSite(Site $site): ?DnsZone
    {
        $existing = DnsZone::where('name', $site->domain)->first();
        if ($existing !== null) {
            if ($existing->site_id === null) {
                $existing->update(['site_id' => $site->id]);
            }

            return null;
        }

        $parent = $this->parentZone($site->domain);
        if ($parent === null) {
            return $this->create($site->domain, $site);
        }
        if ($this->needsOwnZone($site, $parent)) {
            return $this->delegate($site);
        }

        $this->template->detectAddresses();
        $label = substr($site->domain, 0, -strlen('.'.$parent->name));
        $wanted = [];
        foreach (['A' => $this->settings->ipv4(), 'AAAA' => $this->settings->ipv6()] as $type => $ip) {
            if ($ip !== null) {
                $wanted[] = ['name' => $label, 'type' => $type, 'content' => $ip];
            }
        }
        foreach ($site->aliases ?? [] as $alias) {
            if ($alias === 'www.'.$site->domain) {
                $wanted[] = ['name' => 'www.'.$label, 'type' => 'CNAME', 'content' => $site->domain.'.'];
            }
        }
        $this->change($parent, function (DnsZone $zone) use ($wanted) {
            foreach ($wanted as $w) {
                if ($zone->records()->where('name', $w['name'])->where('type', $w['type'])->doesntExist()
                    && ($w['type'] !== 'CNAME' || $zone->records()->where('name', $w['name'])->doesntExist())) {
                    $zone->records()->create([...$w, 'ttl' => $zone->default_ttl]);
                }
            }
        });

        return null;
    }

    /**
     * 站点的客户是否不拥有父区域：此时该名称会获得它自己的区域，
     * 由父区域委派而来，以便其所有者管理其记录。不带站点的区域
     * （管理员的仅 DNS 区域）也不属于该客户。
     */
    private function needsOwnZone(Site $site, DnsZone $parent): bool
    {
        $customerId = $site->systemUser?->customer_id;
        if ($customerId === null) {
            return false;
        }

        $owner = $parent->site;

        return $owner === null || $owner->systemUser?->customer_id !== $customerId;
    }

    /**
     * 给 $site 一个自己的区域，并用 NS 记录把父区域指向它，
     * 以便解析器向本服务器查询该子域名的记录。
     */
    public function delegate(Site $site): DnsZone
    {
        $zone = DnsZone::where('name', $site->domain)->first();
        if ($zone === null) {
            $zone = $this->create($site->domain, $site);
        } elseif ($zone->site_id === null) {
            $zone->update(['site_id' => $site->id]);
        }

        $parent = $this->parentZone($site->domain);
        if ($parent !== null) {
            $this->delegateIn($parent, $site->domain);
        }

        return $zone;
    }

    /**
     * 为 $child 向 $parent 添加 NS 记录，并移除旧的共享安排中的地址
     * 记录，因为委派会使它们无法访问。
     */
    private function delegateIn(DnsZone $parent, string $child): void
    {
        $label = substr($child, 0, -strlen('.'.$parent->name));
        $nameservers = $this->template->nameservers($child);

        $this->change($parent, function (DnsZone $parent) use ($label, $nameservers) {
            $parent->records()->whereIn('type', ['A', 'AAAA', 'CNAME'])
                ->where(fn ($q) => $q->where('name', $label)->orWhere('name', 'like', $label.'.%'))
                ->delete();

            foreach ($nameservers as $ns) {
                if ($parent->records()->where('name', $label)->where('type', 'NS')->where('content', $ns)->doesntExist()) {
                    $parent->records()->create([
                        'name' => $label,
                        'type' => 'NS',
                        'content' => $ns,
                        'ttl' => $parent->default_ttl,
                    ]);
                }
            }
        });
    }

    /**
     * 本服务器上持有 $name 的区域：其自身的或其父级的。
     */
    public function holding(string $name): ?DnsZone
    {
        $zone = DnsZone::where('name', $name)->first() ?? $this->parentZone($name);

        return $zone !== null && $zone->status !== ZoneStatus::Deleting ? $zone : null;
    }

    /**
     * 把站点应答的名称（别名、子域名、
     * 被重定向的域名）指向本服务器：在持有它的区域中添加地址记录，
     * 除非它已存在记录。当 $create 为真时，此处没有任何区域持有的名称
     * 会为该站点获得自己的区域。返回该区域，若其 DNS 在别处则
     * 返回 null。
     */
    public function addHost(string $name, Site $site, bool $create = false): ?DnsZone
    {
        $zone = $this->holding($name);
        if ($zone === null) {
            return $create ? $this->create($name, $site) : null;
        }
        $this->template->detectAddresses();
        $label = $zone->name === $name ? '@' : substr($name, 0, -strlen('.'.$zone->name));
        if ($zone->records()->where('name', $label)->whereIn('type', ['A', 'AAAA', 'CNAME'])->exists()) {
            return $zone;
        }
        $wanted = [];
        foreach (['A' => $this->settings->ipv4(), 'AAAA' => $this->settings->ipv6()] as $type => $ip) {
            if ($ip !== null) {
                $wanted[] = ['name' => $label, 'type' => $type, 'content' => $ip, 'ttl' => $zone->default_ttl];
            }
        }
        if ($wanted !== []) {
            $this->change($zone, fn (DnsZone $zone) => $zone->records()->createMany($wanted));
        }

        return $zone;
    }

    /**
     * 移除 addHost() 为 $name 写入的地址记录：指向本服务器的 A 和
     * AAAA 记录。它自己的区域会保留；其中可能存有邮件
     * 及其他记录。返回撤销令牌，未做任何更改时为 null。
     */
    public function removeHost(string $name): ?string
    {
        $zone = $this->holding($name);
        if ($zone === null || $zone->name === $name) {
            return null;
        }
        $label = substr($name, 0, -strlen('.'.$zone->name));
        $ours = $zone->records()->where('name', $label)->whereIn('type', ['A', 'AAAA'])
            ->whereIn('content', array_filter([$this->settings->ipv4(), $this->settings->ipv6()]));
        if ($ours->doesntExist()) {
            return null;
        }

        return $this->change($zone, fn () => (clone $ours)->delete());
    }

    /**
     * $domain 作为其子域名的最接近的托管区域。
     */
    public function parentZone(string $domain): ?DnsZone
    {
        $labels = explode('.', $domain);
        $candidates = [];
        for ($i = 1; $i < count($labels) - 1; $i++) {
            $candidates[] = implode('.', array_slice($labels, $i));
        }

        return $candidates === [] ? null : DnsZone::whereIn('name', $candidates)
            ->orderByRaw('length(name) desc')
            ->first();
    }

    /**
     * 在事务中对区域的记录执行 $change，然后
     * 把区域发送给 agent。返回可恢复此前记录和设置的撤销令牌。
     *
     * @param  callable(DnsZone): void  $change
     */
    public function change(DnsZone $zone, callable $change): string
    {
        $token = $this->remember($zone);
        DB::transaction(function () use ($zone, $change) {
            $change($zone);
            $zone->update(['status' => ZoneStatus::Syncing, 'last_error' => null]);
        });
        $zone->unsetRelation('records');
        SyncDnsZone::dispatch($zone);

        return $token;
    }

    /**
     * 替换区域的所有记录。
     *
     * @param  list<array<string, mixed>>  $records
     */
    public function replaceRecords(DnsZone $zone, array $records): string
    {
        return $this->change($zone, function (DnsZone $zone) use ($records) {
            $zone->records()->delete();
            $zone->records()->createMany($records);
        });
    }

    /**
     * 将区域恢复为模板记录。
     */
    public function reset(DnsZone $zone): string
    {
        return $this->replaceRecords($zone, $this->template->records($zone->name));
    }

    /**
     * 恢复撤销令牌所记住的内容。已删除的区域会被重新创建。
     * 返回该区域，令牌过期时为 null。
     */
    public function undo(string $token): ?DnsZone
    {
        $saved = Cache::pull('dns-undo:'.$token);
        if ($saved === null) {
            return null;
        }
        // 签名密钥在记住时仍是加密的。
        if (($saved['dnssec_key'] ?? null) !== null) {
            $saved['zone']['dnssec_key'] = Crypt::decryptString($saved['dnssec_key']);
        }
        if ($saved['zone']['site_id'] !== null && ! Site::whereKey($saved['zone']['site_id'])->exists()) {
            $saved['zone']['site_id'] = null;
        }
        if (($saved['zone']['cloudflare_account_id'] ?? null) !== null && ! CloudflareAccount::whereKey($saved['zone']['cloudflare_account_id'])->exists()) {
            $saved['zone']['cloudflare_account_id'] = null;
            $saved['zone']['cloudflare_zone_id'] = null;
        }
        $zone = DnsZone::find($saved['id']);
        if ($zone === null || $zone->status === ZoneStatus::Deleting) {
            if (DnsZone::where('name', $saved['zone']['name'])->whereKeyNot($saved['id'])->exists()) {
                return null;
            }
            $zone ??= new DnsZone;
            $zone->fill([...$saved['zone'], 'status' => ZoneStatus::Syncing, 'last_error' => null]);
            if (! $zone->exists) {
                $zone->id = $saved['id'];
            }
            DB::transaction(function () use ($zone, $saved) {
                $zone->save();
                $zone->records()->delete();
                $zone->records()->createMany($saved['records']);
            });
            SyncDnsZone::dispatch($zone);

            return $zone;
        }

        $this->change($zone, function (DnsZone $zone) use ($saved) {
            $zone->update($saved['zone']);
            $zone->records()->delete();
            $zone->records()->createMany($saved['records']);
        });

        return $zone;
    }

    /**
     * 将区域标记为待删除，并排队从 PowerDNS 中移除它们。
     * 返回每个区域的撤销令牌。
     *
     * @return array<int, string>
     */
    public function delete(DnsZone ...$zones): array
    {
        $tokens = [];
        foreach ($zones as $zone) {
            if ($zone->status === ZoneStatus::Deleting) {
                continue;
            }
            $tokens[$zone->id] = $this->remember($zone);
            $zone->update(['status' => ZoneStatus::Deleting]);
            DeleteDnsZone::dispatch($zone);
        }

        return $tokens;
    }

    /**
     * 保存区域的设置和记录，供撤销使用。
     */
    private function remember(DnsZone $zone): string
    {
        $token = Str::random(24);
        Cache::put('dns-undo:'.$token, [
            'id' => $zone->id,
            'zone' => $zone->only(['name', 'site_id', 'hostmaster', 'default_ttl', 'refresh', 'retry', 'expire', 'minimum', 'dnssec',
                'cloudflare_account_id', 'cloudflare_zone_id', 'cloudflare_info', 'cloudflare_known_ids']),
            'dnssec_key' => $zone->getRawOriginal('dnssec_key'),
            // 代理选项和 Cloudflare id 也会一并恢复，以便撤销时
            // 在 Cloudflare 找到相同的记录。
            'records' => $zone->records()->get()->map(fn (DnsRecord $r) => [...$r->toRecord(), 'proxied' => $r->proxied, 'cloudflare_id' => $r->cloudflare_id])->all(),
        ], self::UNDO_SECONDS);

        return $token;
    }
}
