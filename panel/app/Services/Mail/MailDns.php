<?php

namespace App\Services\Mail;

use App\Enums\ZoneStatus;
use App\Models\DnsRecord;
use App\Models\DnsZone;
use App\Models\MailDomain;
use App\Services\Dns\DnsSettings;
use App\Services\Dns\Zones;
use App\Support\Badge;
use Illuminate\Support\Collection;

/**
 * 邮件域所需的 DNS 记录（MX、SPF、DKIM、DMARC、邮件地址，
 * 以及邮件客户端用来查找其设置的内容），写入该域名在本服务器上的区域，
 * 并与公共 DNS 进行核对。
 */
class MailDns
{
    /** agent 用于签名的 DKIM 选择器。 */
    public const DKIM_SELECTOR = 'cpx';

    public function __construct(
        private readonly Zones $zones,
        private readonly DnsSettings $dns,
        private readonly MailSettings $settings,
        private readonly PublicDns $public,
    ) {}

    /**
     * 本服务器上持有该域名的区域：其自身的或其父级的。
     */
    public function zoneFor(MailDomain $domain): ?DnsZone
    {
        $zone = DnsZone::where('name', $domain->name)->first() ?? $this->zones->parentZone($domain->name);

        return $zone !== null && $zone->status !== ZoneStatus::Deleting ? $zone : null;
    }

    /**
     * 域名应具有的记录。名称是绝对名称，不含结尾的点；
     * 内容采用面板的记录形式。
     *
     * policy 指明区域中已有的哪些记录可代替所需的记录："type" 表示
     * 同名同类型的任意记录，"prefix" 表示以相同内容开头的 TXT
     * 记录（每个名称一条 SPF 或 DMARC 记录），"own" 表示该名称处的任意
     * TXT（Cpx 的 DKIM 密钥，总是被替换），"name" 表示该名称处的
     * 任意记录（CNAME 独立存在）。
     *
     * @return list<array{key: string, label: string, name: string, type: string, content: string, priority: ?int, policy: string, prefix?: string}>
     */
    public function wanted(MailDomain $domain): array
    {
        $d = $domain->name;
        $host = $this->settings->hostname();
        $ip4 = $this->dns->ipv4();
        $ip6 = $this->dns->ipv6();

        $spf = 'v=spf1 a mx'.($ip4 ? ' ip4:'.$ip4 : '').($ip6 ? ' ip6:'.$ip6 : '').' ~all';
        $rows = [
            ['key' => 'mx', 'label' => __('Incoming mail (MX)'), 'name' => $d, 'type' => 'MX', 'content' => 'mail.'.$d.'.', 'priority' => 10, 'policy' => 'type'],
        ];
        if ($ip4) {
            $rows[] = ['key' => 'mail-a', 'label' => __('Mail server address'), 'name' => 'mail.'.$d, 'type' => 'A', 'content' => $ip4, 'priority' => null, 'policy' => 'type'];
        }
        if ($ip6) {
            $rows[] = ['key' => 'mail-aaaa', 'label' => __('Mail server address (IPv6)'), 'name' => 'mail.'.$d, 'type' => 'AAAA', 'content' => $ip6, 'priority' => null, 'policy' => 'type'];
        }
        $rows[] = ['key' => 'spf', 'label' => 'SPF', 'name' => $d, 'type' => 'TXT', 'content' => $spf, 'priority' => null, 'policy' => 'prefix', 'prefix' => 'v=spf1'];
        if ($domain->dkim_record) {
            $rows[] = ['key' => 'dkim', 'label' => 'DKIM', 'name' => self::DKIM_SELECTOR.'._domainkey.'.$d, 'type' => 'TXT', 'content' => $domain->dkim_record, 'priority' => null, 'policy' => 'own'];
        }
        $rows[] = ['key' => 'dmarc', 'label' => 'DMARC', 'name' => '_dmarc.'.$d, 'type' => 'TXT', 'content' => 'v=DMARC1; p=none', 'priority' => null, 'policy' => 'prefix', 'prefix' => 'v=DMARC1'];
        if ($host !== null) {
            $rows[] = ['key' => 'autoconfig', 'label' => __('Client settings (Thunderbird)'), 'name' => 'autoconfig.'.$d, 'type' => 'CNAME', 'content' => $host.'.', 'priority' => null, 'policy' => 'name'];
            $rows[] = ['key' => 'autodiscover', 'label' => __('Client settings (Outlook)'), 'name' => 'autodiscover.'.$d, 'type' => 'CNAME', 'content' => $host.'.', 'priority' => null, 'policy' => 'name'];
            $rows[] = ['key' => 'srv-autodiscover', 'label' => __('Client settings (Outlook)'), 'name' => '_autodiscover._tcp.'.$d, 'type' => 'SRV', 'content' => '1 443 '.$host.'.', 'priority' => 0, 'policy' => 'type'];
            $rows[] = ['key' => 'srv-submissions', 'label' => __('Outgoing mail (SMTP)'), 'name' => '_submissions._tcp.'.$d, 'type' => 'SRV', 'content' => '1 465 '.$host.'.', 'priority' => 0, 'policy' => 'type'];
            $rows[] = ['key' => 'srv-imaps', 'label' => __('Incoming mail (IMAP)'), 'name' => '_imaps._tcp.'.$d, 'type' => 'SRV', 'content' => '1 993 '.$host.'.', 'priority' => 0, 'policy' => 'type'];
        }

        return $rows;
    }

    /**
     * 把缺失的记录（以及 Cpx 的 DKIM 密钥）写入
     * 区域。提供 $fix 时，不一致的记录也会被替换。返回
     * 区域的撤销令牌；未做更改或没有区域时为 null。
     */
    public function apply(MailDomain $domain, bool $fix = false): ?string
    {
        $zone = $this->zoneFor($domain);
        if ($zone === null) {
            return null;
        }
        $records = $zone->records()->get();
        $plan = [];
        foreach ($this->wanted($domain) as $w) {
            $state = $this->zoneState($w, $records, $zone);
            if ($state['state'] === 'written' || ($state['state'] === 'different' && ! $fix && $w['policy'] !== 'own')) {
                continue;
            }
            // CNAME 不能替换其他类型的记录。
            if ($w['policy'] === 'name' && $state['others']->contains(fn (DnsRecord $r) => $r->type !== 'CNAME')) {
                continue;
            }
            $plan[] = [$w, $state['others']->modelKeys()];
        }
        if ($plan === []) {
            return null;
        }

        return $this->zones->change($zone, function (DnsZone $zone) use ($plan) {
            foreach ($plan as [$w, $replace]) {
                $zone->records()->whereKey($replace)->delete();
                $zone->records()->create([
                    'name' => $this->relative($w['name'], $zone),
                    'type' => $w['type'],
                    'content' => $w['content'],
                    'priority' => $w['priority'],
                    'ttl' => $zone->default_ttl,
                ]);
            }
        });
    }

    /**
     * 移除 Cpx 为该域名写入的记录，保留用户更改过的记录。
     * 返回区域的撤销令牌，或 null。
     */
    public function remove(MailDomain $domain): ?string
    {
        $zone = $this->zoneFor($domain);
        if ($zone === null) {
            return null;
        }
        $records = $zone->records()->get();
        $ids = [];
        foreach ($this->wanted($domain) as $w) {
            $match = $this->candidates($w, $records, $zone)->first(fn (DnsRecord $r) => $this->equals($w, $r));
            if ($match !== null) {
                $ids[] = $match->id;
            }
        }
        if ($ids === []) {
            return null;
        }

        return $this->zones->change($zone, fn (DnsZone $zone) => $zone->records()->whereKey($ids)->delete());
    }

    /**
     * 每条所需记录及其在区域中的状态，以及（$public 为真时）在
     * 公共 DNS 中的状态：written、propagated、missing 或 different。
     *
     * @return list<array<string, mixed>>
     */
    public function check(MailDomain $domain, bool $public = true): array
    {
        $zone = $this->zoneFor($domain);
        $records = $zone?->records()->get() ?? collect();
        $out = [];
        foreach ($this->wanted($domain) as $w) {
            $state = $zone === null ? ['state' => 'nozone', 'others' => collect()] : $this->zoneState($w, $records, $zone);
            $found = $public ? $this->public->lookup($w['name'], $w['type']) : null;
            $live = $found === null ? null : in_array($this->display($w), $this->normalize($found, $w), true);
            $out[] = [
                ...$w,
                'value' => $this->display($w),
                'zone' => $state['state'],
                'current' => $state['others']->map(fn (DnsRecord $r) => trim(($r->priority !== null ? $r->priority.' ' : '').$r->content))->values()->all(),
                'public' => $live,
                'badge' => $this->badge($state['state'], $live),
            ];
        }

        return $out;
    }

    /**
     * 清除该域名记录的公共应答缓存。
     */
    public function recheck(MailDomain $domain): void
    {
        $this->public->forget(array_map(fn ($w) => [$w['name'], $w['type']], $this->wanted($domain)));
    }

    /**
     * 用于列表的一个徽标：记录是否已在区域中？
     */
    public function summary(MailDomain $domain): Badge
    {
        $rows = $this->check($domain, public: false);
        if ($rows !== [] && $rows[0]['zone'] === 'nozone') {
            return new Badge(__('DNS is elsewhere'), 'muted');
        }
        $missing = count(array_filter($rows, fn ($r) => $r['zone'] === 'missing'));
        $different = count(array_filter($rows, fn ($r) => $r['zone'] === 'different'));

        return match (true) {
            $missing > 0 => new Badge(__(':missing record missing|:missing records missing', ['missing' => $missing]), 'crit'),
            $different > 0 => new Badge(__(':different record differs|:different records differ', ['different' => $different]), 'warn'),
            default => new Badge(__('Records are fine'), 'ok'),
        };
    }

    private function badge(string $zone, ?bool $live): Badge
    {
        return match (true) {
            $live === true => new Badge(__('Propagated'), 'ok'),
            $zone === 'written' => new Badge(__('Written'), 'info'),
            $zone === 'different' => new Badge(__('Different'), 'warn'),
            $zone === 'nozone' => new Badge(__('Missing'), 'warn'),
            default => new Badge(__('Missing'), 'crit'),
        };
    }

    /**
     * @param  array<string, mixed>  $w
     * @param  Collection<int, DnsRecord>  $records
     * @return array{state: string, others: Collection<int, DnsRecord>}
     */
    private function zoneState(array $w, Collection $records, DnsZone $zone): array
    {
        $candidates = $this->candidates($w, $records, $zone);
        if ($candidates->contains(fn (DnsRecord $r) => $this->equals($w, $r))) {
            return ['state' => 'written', 'others' => collect()];
        }

        return ['state' => $candidates->isEmpty() ? 'missing' : 'different', 'others' => $candidates->values()];
    }

    /**
     * 区域中将被所需记录替换的记录。
     *
     * @param  array<string, mixed>  $w
     * @param  Collection<int, DnsRecord>  $records
     * @return Collection<int, DnsRecord>
     */
    private function candidates(array $w, Collection $records, DnsZone $zone): Collection
    {
        $name = $this->relative($w['name'], $zone);
        $at = $records->where('name', $name);

        return match ($w['policy']) {
            'name' => $at,
            'prefix' => $at->where('type', 'TXT')->filter(fn (DnsRecord $r) => stripos(ltrim($r->content), $w['prefix']) === 0),
            default => $at->where('type', $w['type']),
        };
    }

    /**
     * @param  array<string, mixed>  $w
     */
    private function equals(array $w, DnsRecord $r): bool
    {
        return $r->type === $w['type'] && $r->content === $w['content']
            && (! in_array($w['type'], ['MX', 'SRV'], true) || (int) $r->priority === (int) $w['priority']);
    }

    /**
     * @param  array<string, mixed>  $w
     */
    private function display(array $w): string
    {
        return $w['priority'] !== null ? $w['priority'].' '.$w['content'] : $w['content'];
    }

    /**
     * @param  list<string>  $found
     * @param  array<string, mixed>  $w
     * @return list<string>
     */
    private function normalize(array $found, array $w): array
    {
        return $w['type'] === 'TXT' ? $found : array_map('strtolower', $found);
    }

    /**
     * 相对于区域的绝对名称；顶点为 "@"。
     */
    private function relative(string $name, DnsZone $zone): string
    {
        return $name === $zone->name ? '@' : substr($name, 0, -strlen('.'.$zone->name));
    }
}
