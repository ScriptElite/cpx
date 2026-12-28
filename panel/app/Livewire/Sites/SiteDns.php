<?php

namespace App\Livewire\Sites;

use App\Livewire\Attributes\ForCustomers;
use App\Models\DnsZone;
use App\Models\Site;
use App\Services\Dns\DnsSettings;
use App\Services\Dns\Zones;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * 站点内的 DNS 记录：保存站点域名的区域中的记录，或在其 DNS 托管在别处时
 * 在此处新建一个区域的方法。菜单中的 “Domains & DNS” 仍是所有区域的列表。
 */
#[Layout('components.layouts.app')]
#[ForCustomers(feature: 'dns')]
class SiteDns extends Component
{
    public int $siteId;

    public function mount(int $site): void
    {
        $this->siteId = Site::visibleTo(auth()->user())->findOrFail($site)->id;
    }

    public function createZone(Zones $zones): void
    {
        $site = $this->site();
        if ($this->zone($site) !== null) {
            return;
        }
        $foreign = $this->foreignZone($site);
        if ($foreign !== null) {
            // 该域名被其他账户的区域覆盖：为其单独创建一个区域，
            // 并从父区域委派。
            $this->createOwnZone($zones);

            return;
        }
        $zone = $zones->forSite($site);
        if ($zone === null) {
            // 期间域名的区域或父区域出现了；forSite() 已使用了它。
            return;
        }
        $this->dispatch('toast',
            message: __('DNS zone :name created.', ['name' => $zone->name]),
            source: $this->getId(),
            undo: ['method' => 'undoCreate', 'args' => [$zone->id]],
        );
    }

    public function createOwnZone(Zones $zones): void
    {
        $site = $this->site();
        $zone = $zones->delegate($site);
        $this->dispatch('toast',
            message: __('DNS zone :name created and delegated from its parent domain.', ['name' => $zone->name]),
            source: $this->getId(),
        );
    }

    public function undoCreate(int $id, Zones $zones): void
    {
        $zone = DnsZone::visibleTo(auth()->user())->where('site_id', $this->siteId)->find($id);
        if ($zone !== null) {
            $zones->delete($zone);
        }
    }

    public function render(DnsSettings $settings): View
    {
        $site = $this->site();
        $zone = $this->zone($site);
        $foreign = $zone === null ? $this->foreignZone($site) : null;

        // 无论域名 DNS 保存在何处，它所需要的记录。
        $needed = [];
        $names = $site->wwwPair() !== null ? ['@', 'www'] : ['@'];
        foreach ($names as $name) {
            foreach (['A' => $settings->ipv4(), 'AAAA' => $settings->ipv6()] as $type => $ip) {
                if ($ip !== null) {
                    $needed[] = [$name === '@' ? $site->domain : 'www.'.$site->domain, $type, $ip];
                }
            }
        }

        return view('livewire.sites.dns', [
            'site' => $site,
            'zone' => $zone,
            'foreignZone' => $foreign,
            'foreignRecords' => $foreign === null ? [] : $this->foreignRecords($site, $foreign),
            'needed' => $needed,
        ])->title(__(':domain · DNS · Cpx', ['domain' => $site->domain]));
    }

    /**
     * 站点记录所在的区域：它自己的区域（也包括站点被关联到的区域），
     * 或在本地保存的父域名的区域。
     */
    private function zone(Site $site): ?DnsZone
    {
        $zone = DnsZone::visibleTo(auth()->user())
            ->where(fn ($q) => $q->where('name', $site->domain)->orWhere('site_id', $site->id))
            ->orderByRaw('name = ? desc', [$site->domain])
            ->first();
        if ($zone !== null) {
            return $zone;
        }
        $parent = app(Zones::class)->holding($site->domain);

        return $parent === null ? null : DnsZone::visibleTo(auth()->user())->find($parent->id);
    }

    /**
     * 保存站点记录但属于其他账户的区域：它的 DNS 在这里，
     * 只是无法从此面板更改。
     */
    private function foreignZone(Site $site): ?DnsZone
    {
        $zone = app(Zones::class)->holding($site->domain);
        if ($zone === null) {
            return null;
        }

        return DnsZone::visibleTo(auth()->user())->whereKey($zone->id)->exists() ? null : $zone;
    }

    /**
     * 站点各名称在另一个账户的区域中的记录。
     *
     * @return list<array{0: string, 1: string, 2: string}>
     */
    private function foreignRecords(Site $site, DnsZone $zone): array
    {
        $names = [$site->domain, ...($site->aliases ?? []), ...$site->subdomains()->pluck('name')->all()];

        $labels = [];
        foreach ($names as $name) {
            if ($name === $zone->name) {
                $labels[] = '@';
            } elseif (str_ends_with($name, '.'.$zone->name)) {
                $labels[] = substr($name, 0, -strlen('.'.$zone->name));
            }
        }
        if ($labels === []) {
            return [];
        }

        return $zone->records()
            ->whereIn('name', array_values(array_unique($labels)))
            ->get(['name', 'type', 'content'])
            ->map(fn ($record) => [
                $record->name === '@' ? $zone->name : $record->name.'.'.$zone->name,
                $record->type,
                (string) $record->content,
            ])
            ->all();
    }

    private function site(): Site
    {
        return Site::visibleTo(auth()->user())->with('systemUser.customer.package', 'certificate')->findOrFail($this->siteId);
    }
}
