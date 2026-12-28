<?php

namespace App\Livewire\Dns;

use App\Enums\ZoneStatus;
use App\Jobs\SyncDnsZone;
use App\Livewire\Attributes\ForCustomers;
use App\Models\Certificate;
use App\Models\CloudflareAccount;
use App\Models\DnsRecord;
use App\Models\DnsZone;
use App\Models\Site;
use App\Services\Cloudflare\CloudflareApi;
use App\Services\Cloudflare\CloudflareException;
use App\Services\Cloudflare\CloudflareZones;
use App\Services\Dns\Zones;
use App\Support\DnsRecords;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;
use Symfony\Component\HttpFoundation\StreamedResponse;

#[Layout('components.layouts.app')]
#[ForCustomers(feature: 'dns')]
class ZoneShow extends Component
{
    use EditsRecords;

    /** 表格中记录类型的顺序：先委托记录，类似区域文件。 */
    private const TYPE_ORDER = ['NS', 'A', 'AAAA', 'CNAME', 'MX', 'TXT', 'SRV', 'CAA'];

    public int $zoneId;

    /** 在某个站点内部显示页面时设置（站点 → 站点 → 域名与 DNS）。 */
    #[Locked]
    public ?int $siteId = null;

    #[Url(except: 'records')]
    public string $tab = 'records';

    #[Url(as: 'type', except: '')]
    public string $type = '';

    #[Url(as: 'q', except: '')]
    public string $search = '';

    /** @var list<int> */
    public array $selected = [];

    public bool $confirmingReset = false;

    // 设置标签页
    public int $defaultTtl = 3600;

    public string $hostmaster = '';

    public int $refresh = 10800;

    public int $retry = 3600;

    public int $expire = 604800;

    public int $minimum = 3600;

    public bool $dnssec = false;

    /** 关闭 DNSSEC 会等待此确认。 */
    public bool $confirmingDnssecOff = false;

    /** 正在编辑的记录是否通过 Cloudflare 的代理。 */
    public bool $recordProxied = false;

    /** “将 DNS 连接到 Cloudflare”已打开。 */
    public bool $connecting = false;

    /**
     * 在 Cloudflare 找到的区域及其记录的比较。
     *
     * @var array{account_id: int, account: string, zone: array<string, mixed>, same: int, rows: list<array<string, mixed>>}|null
     */
    public ?array $connectPlan = null;

    /** 行键 => 选择，用于比较。@var array<string, string> */
    public array $connectChoices = [];

    public ?string $connectError = null;

    /** “移回此服务器”正在等待此确认。 */
    public bool $confirmingDetach = false;

    /**
     * 接收 id 而非绑定的模型，与 SiteShow 类似：轮询一个刚被删除的
     * 区域不能变成 404。
     */
    public function mount(int $zone): void
    {
        $this->zoneId = DnsZone::visibleTo(auth()->user())->findOrFail($zone)->id;
        $this->fillSettings();
    }

    /**
     * 在代理处理该区域期间进行轮询。
     */
    public function refreshStatus(): void
    {
        if ($this->zone() === null) {
            session()->flash('toast', __('DNS zone deleted.'));
            $this->siteId !== null
                ? $this->redirectRoute('sites.dns', ['site' => $this->siteId], navigate: true)
                : $this->redirectRoute('dns.index', navigate: true);
        }
    }

    public function retry(): void
    {
        $zone = $this->zone();
        if ($zone === null || $zone->status !== ZoneStatus::Failed) {
            return;
        }
        $zone->update(['status' => ZoneStatus::Syncing, 'last_error' => null]);
        SyncDnsZone::dispatch($zone);
    }

    public function openAdd(): void
    {
        $zone = $this->zone();
        if ($zone !== null) {
            $this->openRecordForm(defaultTtl: $zone->default_ttl);
            $this->recordProxied = false;
        }
    }

    public function openEdit(int $id): void
    {
        $record = $this->zone()?->records()->find($id);
        if ($record !== null) {
            $this->openRecordForm($record->id, $record->toRecord());
            $this->recordProxied = (bool) $record->proxied;
        }
    }

    public function saveRecord(Zones $zones): void
    {
        $zone = $this->zone();
        if ($zone === null || $zone->status === ZoneStatus::Deleting) {
            return;
        }
        if ($this->recordKey !== null) {
            // 现有记录的类型不会改变。
            $this->recordType = $zone->records()->findOrFail($this->recordKey)->type;
        }
        $record = $this->validatedRecord($zone->name);
        if ($record === null) {
            return;
        }
        $others = $zone->records()->when($this->recordKey !== null, fn ($q) => $q->whereKeyNot($this->recordKey))->get();
        if ($this->conflictsWith($record, $others->map(fn (DnsRecord $r) => $r->toRecord()))) {
            return;
        }
        if (! $zone->atCloudflare() && $this->recordKey !== null && $record['name'] !== $this->originalName() && $this->isLastApexNs()) {
            $this->addError('recordName', __('The domain must keep at least one NS record.'));

            return;
        }

        if ($zone->atCloudflare() && in_array($record['type'], DnsRecord::PROXIABLE, true)) {
            $record['proxied'] = $this->recordProxied;
        }
        $siblings = $others->where('name', $record['name'])->where('type', $record['type'])->where('ttl', '!=', $record['ttl']);
        $key = $this->recordKey;
        $token = $zones->change($zone, function (DnsZone $zone) use ($record, $key, $siblings) {
            if ($key === null) {
                $zone->records()->create($record);
            } else {
                $zone->records()->whereKey($key)->update($record);
            }
            // PowerDNS 对每个名称和类型只保留一个 TTL。
            $zone->records()->whereKey($siblings->modelKeys())->update(['ttl' => $record['ttl']]);
        });

        $this->editingRecord = false;
        $name = DnsRecords::fqdn($record['name'], $zone->name);
        $message = $key === null
            ? __(':type record added: :name', ['type' => $record['type'], 'name' => $name])
            : __(':type record updated: :name', ['type' => $record['type'], 'name' => $name]);
        if ($siblings->isNotEmpty()) {
            $message .= __('. The TTL of :count record with the same name and type changed too.|. The TTL of :count records with the same name and type changed too.', ['count' => $siblings->count()]);
        }
        $this->dispatch('toast', message: $message, source: $this->getId(), undo: ['method' => 'undo', 'args' => [$token]]);
    }

    public function deleteSelected(Zones $zones): void
    {
        $zone = $this->zone();
        if ($zone === null || $this->selected === []) {
            return;
        }
        $apexNs = $zone->records()->where('name', '@')->where('type', 'NS');
        if (! $zone->atCloudflare() && (clone $apexNs)->whereKeyNot($this->selected)->doesntExist()) {
            $this->dispatch('toast', message: __('The domain must keep at least one NS record; not all NS records can be deleted.'));

            return;
        }
        $ids = $zone->records()->whereKey($this->selected)->pluck('id')->all();
        $token = $zones->change($zone, fn (DnsZone $zone) => $zone->records()->whereKey($ids)->delete());
        $this->selected = [];
        $this->dispatch('toast', message: __(':ids record deleted.|:ids records deleted.', ['ids' => count($ids)]), source: $this->getId(), undo: ['method' => 'undo', 'args' => [$token]]);
    }

    public function resetToTemplate(Zones $zones): void
    {
        $zone = $this->zone();
        if ($zone === null) {
            return;
        }
        $token = $zones->reset($zone);
        $this->confirmingReset = false;
        $this->selected = [];
        $this->dispatch('toast', message: __('The DNS zone is back to the template records.'), source: $this->getId(), undo: ['method' => 'undo', 'args' => [$token]]);
    }

    public function saveSettings(Zones $zones, bool $confirmed = false): void
    {
        $zone = $this->zone();
        if ($zone === null) {
            return;
        }
        $this->hostmaster = trim($this->hostmaster);
        $this->validate([
            'defaultTtl' => ['required', 'integer', 'min:'.DnsRecords::MIN_TTL, 'max:'.DnsRecords::MAX_TTL],
            'hostmaster' => ['nullable', 'email:rfc'],
            'refresh' => ['required', 'integer', 'min:1200', 'max:2419200'],
            'retry' => ['required', 'integer', 'min:180', 'max:2419200'],
            'expire' => ['required', 'integer', 'min:3600', 'max:4838400'],
            'minimum' => ['required', 'integer', 'min:60', 'max:86400'],
        ], [], [
            'defaultTtl' => __('default TTL'),
            'hostmaster' => __('administrator email'),
            'refresh' => 'yenileme',
            'retry' => __('retry'),
            'expire' => __('expire'),
            'minimum' => __('negative TTL'),
        ]);
        // 检查签名的解析器将找不到某个域名，而其注册商
        // 仍为已消失的密钥列出了 DS 记录。
        if ($zone->dnssec && ! $this->dnssec && ! $confirmed) {
            $this->confirmingDnssecOff = true;

            return;
        }
        $this->confirmingDnssecOff = false;

        $signing = $this->dnssec !== $zone->dnssec;
        $token = $zones->change($zone, fn (DnsZone $zone) => $zone->update([
            'default_ttl' => $this->defaultTtl,
            'hostmaster' => $this->hostmaster === '' || $this->hostmaster === 'hostmaster@'.$zone->name ? null : $this->hostmaster,
            'refresh' => $this->refresh,
            'retry' => $this->retry,
            'expire' => $this->expire,
            'minimum' => $this->minimum,
            'dnssec' => $this->dnssec,
        ]));
        $message = match (true) {
            $signing && $this->dnssec => __('Turning DNSSEC on. The DS record will show below in a moment; add it at your domain registrar.'),
            $signing => __('DNSSEC turned off. The zone is now served unsigned.'),
            default => __('DNS settings saved.'),
        };
        $this->dispatch('toast', message: $message, source: $this->getId(), undo: ['method' => 'undo', 'args' => [$token]]);
    }

    public function confirmDnssecOff(Zones $zones): void
    {
        $this->saveSettings($zones, true);
    }

    public function keepDnssec(): void
    {
        $this->confirmingDnssecOff = false;
        $this->dnssec = true;
    }

    /**
     * 为某条记录开启或关闭 Cloudflare 的代理。
     */
    public function toggleProxy(int $id, Zones $zones): void
    {
        $zone = $this->zone();
        $record = $zone?->records->find($id);
        if ($zone === null || ! $zone->atCloudflare() || $record === null || ! $record->canBeProxied()) {
            return;
        }
        $on = ! $record->proxied;
        $token = $zones->change($zone, fn (DnsZone $zone) => $zone->records()->whereKey($id)->update(['proxied' => $on]));
        $name = DnsRecords::fqdn($record->name, $zone->name);
        $this->dispatch('toast', message: $on ? __(':name now goes through Cloudflare\'s proxy.', ['name' => $name]) : __(':name is now DNS only.', ['name' => $name]),
            source: $this->getId(), undo: ['method' => 'undo', 'args' => [$token]]);
    }

    /**
     * 让 Cloudflare 再次检查名称服务器并立即同步。
     */
    public function syncNow(): void
    {
        $zone = $this->zone();
        if ($zone === null || ! $zone->atCloudflare() || $zone->status === ZoneStatus::Deleting) {
            return;
        }
        if ($zone->cloudflareStatus() === 'pending') {
            try {
                CloudflareApi::for($zone->cloudflareAccount->token)->activationCheck((string) $zone->cloudflare_zone_id);
            } catch (CloudflareException) {
                // Cloudflare 只允许偶尔执行；同步仍会运行。
            }
        }
        $zone->update(['status' => ZoneStatus::Syncing, 'last_error' => null]);
        SyncDnsZone::dispatch($zone);
    }

    public function strictSsl(CloudflareZones $cloudflare): void
    {
        $this->setSslMode('strict', $cloudflare);
    }

    public function setSslMode(string $mode, CloudflareZones $cloudflare): void
    {
        $zone = $this->zone();
        if ($zone === null || ! $zone->atCloudflare() || ! auth()->user()->is_admin || ! in_array($mode, ['off', 'flexible', 'full', 'strict'], true)) {
            return;
        }
        try {
            $cloudflare->setSsl($zone, $mode);
        } catch (CloudflareException $e) {
            $this->dispatch('toast', message: $e->getMessage());

            return;
        }
        $this->dispatch('toast', message: __('Cloudflare SSL mode: :mode.', ['mode' => self::sslLabel($mode)]));
    }

    public function setCloudflareDnssec(bool $on, CloudflareZones $cloudflare): void
    {
        $zone = $this->zone();
        if ($zone === null || ! $zone->atCloudflare() || ! auth()->user()->is_admin) {
            return;
        }
        try {
            $cloudflare->setDnssec($zone, $on);
        } catch (CloudflareException $e) {
            $this->dispatch('toast', message: $e->getMessage());

            return;
        }
        $this->dispatch('toast', message: $on ? __('Cloudflare is turning DNSSEC on. The DS record will appear below shortly; add it at your registrar.') : __('Cloudflare is turning DNSSEC off.'));
    }

    /**
     * 在已连接的账户中查找该区域，并将其记录与面板中的记录
     * 进行比较。
     */
    public function openConnect(CloudflareZones $cloudflare): void
    {
        $zone = $this->zone();
        if ($zone === null || $zone->atCloudflare() || ! auth()->user()->is_admin) {
            return;
        }
        $this->reset('connectPlan', 'connectChoices', 'connectError');
        $this->connecting = true;
        $found = $cloudflare->find($zone->name);
        if ($found === null || ($found['zone']['name'] ?? null) !== $zone->name) {
            $this->connectError = CloudflareAccount::where('status', CloudflareAccount::OK)->exists()
                ? __(':zone is not in the connected Cloudflare accounts. Add it at Cloudflare first, or connect an account that sees the domain.', ['zone' => $zone->name])
                : __('No Cloudflare account is connected. Connect one first on Domains & DNS → Cloudflare.');

            return;
        }
        try {
            $remote = CloudflareApi::for($found['account']->token)->records((string) $found['zone']['id']);
        } catch (CloudflareException $e) {
            $this->connectError = $e->getMessage();

            return;
        }
        $plan = $cloudflare->compare($zone->name, $zone->default_ttl, $zone->records->map(fn (DnsRecord $r) => $r->toRecord())->all(), $remote);
        $this->connectPlan = [
            'account_id' => $found['account']->id,
            'account' => $found['account']->name,
            'zone' => $found['zone'],
            ...$plan,
        ];
        $this->connectChoices = array_column($plan['rows'], 'choice', 'key');
    }

    public function connectCloudflare(CloudflareZones $cloudflare): void
    {
        $zone = $this->zone();
        $account = $this->connectPlan !== null ? CloudflareAccount::find($this->connectPlan['account_id']) : null;
        if ($zone === null || $zone->atCloudflare() || $account === null || ! auth()->user()->is_admin) {
            return;
        }
        try {
            $cloudflare->attach($zone, $account, $this->connectPlan['zone'], $this->connectChoices);
        } catch (CloudflareException $e) {
            $this->connectError = $e->getMessage();

            return;
        }
        $this->connecting = false;
        $this->connectPlan = null;
        $this->dispatch('toast', message: __(':zone DNS is connected to Cloudflare; records are being synced.', ['zone' => $zone->name]),
            source: $this->getId(), undo: ['method' => 'detachCloudflare', 'args' => []]);
    }

    /**
     * 再次从此服务器提供该区域。
     */
    public function detachCloudflare(CloudflareZones $cloudflare): void
    {
        $zone = $this->zone();
        if ($zone === null || ! $zone->atCloudflare() || ! auth()->user()->is_admin) {
            return;
        }
        $cloudflare->detach($zone);
        $this->confirmingDetach = false;
        $this->fillSettings();
        $this->dispatch('toast', message: __(':zone is on this server\'s DNS again. Set the name servers at the registrar to this server\'s; nothing was changed at Cloudflare.', ['zone' => $zone->name]));
    }

    public static function sslLabel(?string $mode): string
    {
        return match ($mode) {
            'strict' => __('Full (strict)'),
            'full' => __('Full'),
            'flexible' => __('Flexible'),
            'off' => __('Off'),
            default => '—',
        };
    }

    public function undo(string $token, Zones $zones): void
    {
        if ($zones->undo($token) === null) {
            $this->dispatch('toast', message: __('This change can no longer be undone.'));

            return;
        }
        $this->fillSettings();
        $this->dispatch('toast', message: __('Change undone.'));
    }

    public function export(): StreamedResponse
    {
        $zone = $this->zone() ?? abort(404);

        return response()->streamDownload(function () use ($zone) {
            echo $zone->zoneFile();
        }, $zone->name.'.zone', ['Content-Type' => 'text/dns']);
    }

    public function render(): View
    {
        $zone = $this->zone();
        if ($zone === null) {
            // 期间已被删除；refreshStatus() 会将浏览器送回列表。
            return view('livewire.sites.gone');
        }

        $term = mb_strtolower(trim($this->search));
        $records = $zone->records
            ->when($this->type !== '', fn ($c) => $c->where('type', $this->type))
            ->when($term !== '', fn ($c) => $c->filter(fn (DnsRecord $r) => str_contains(mb_strtolower(DnsRecords::fqdn($r->name, $zone->name).' '.$r->content), $term)))
            ->sortBy(fn (DnsRecord $r) => [$r->name === '@' ? '' : $r->name, array_search($r->type, self::TYPE_ORDER), $r->priority ?? 0, $r->id]);

        return view('livewire.dns.show', [
            'zone' => $zone,
            'records' => $records,
            'canConnect' => ! $zone->atCloudflare() && auth()->user()->is_admin && CloudflareAccount::where('status', CloudflareAccount::OK)->exists(),
            'certificate' => $zone->atCloudflare() ? $this->certificateOf($zone) : null,
        ])->title($zone->name.' · DNS · Cpx');
    }

    private function zone(): ?DnsZone
    {
        return DnsZone::visibleTo(auth()->user())->with(['records', 'site', 'cloudflareAccount'])->find($this->zoneId);
    }

    /**
     * 该区域所属站点的证书，用于 Cloudflare 摘要。
     */
    private function certificateOf(DnsZone $zone): ?Certificate
    {
        $site = $zone->site ?? Site::where('domain', $zone->name)->orWhere('domain', 'like', '%.'.$zone->name)->orderByRaw('length(domain)')->first();

        return $site?->certificate;
    }

    private function fillSettings(): void
    {
        $zone = $this->zone();
        if ($zone === null) {
            return;
        }
        $this->defaultTtl = $zone->default_ttl;
        $this->hostmaster = $zone->hostmasterEmail();
        $this->refresh = $zone->refresh;
        $this->retry = $zone->retry;
        $this->expire = $zone->expire;
        $this->minimum = $zone->minimum;
        $this->dnssec = $zone->dnssec;
    }

    private function originalName(): ?string
    {
        return $this->zone()?->records->find($this->recordKey)?->name;
    }

    /**
     * 当正在编辑的记录是区域唯一的顶点 NS 记录时为 true。
     */
    private function isLastApexNs(): bool
    {
        $record = $this->zone()?->records->find($this->recordKey);

        return $record !== null && $record->name === '@' && $record->type === 'NS'
            && DnsRecord::where('dns_zone_id', $record->dns_zone_id)->where('name', '@')->where('type', 'NS')->count() === 1;
    }
}
