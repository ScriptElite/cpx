<?php

namespace App\Livewire\Dns;

use App\Models\DnsZone;
use App\Models\Setting;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Services\Dns\DnsSettings;
use App\Services\Dns\NameserverIps;
use App\Services\Dns\Secondaries;
use App\Services\Dns\Zones;
use App\Services\Dns\ZoneTemplate;
use App\Support\DnsRecords;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * 服务器范围的 DNS 设置：名称服务器、地址和新区域的 SOA 默认值，
 * 每个新区域初始包含的记录，以及复制每个区域的
 * 辅助名称服务器。
 */
#[Layout('components.layouts.app')]
#[Title('Server DNS settings · Cpx')]
class DnsSettingsPage extends Component
{
    use EditsRecords;

    /** 在校验某一行时用于替代占位符的值。 */
    private const SAMPLE = ['<domain>' => 'cpx-template.invalid', '<ip4>' => '192.0.2.254', '<ip6>' => '2001:db8::fe'];

    public string $nameservers = '';

    public bool $applyToZones = false;

    /**
     * 上方的每个名称服务器及其 IPv4 地址；服务器自身的地址则为空。
     *
     * @var list<array{host: string, ip: string}>
     */
    public array $nameserverIps = [];

    public string $ipv4 = '';

    public string $ipv6 = '';

    public int $defaultTtl = 3600;

    public string $hostmaster = '';

    public int $refresh = 10800;

    public int $retry = 3600;

    public int $expire = 604800;

    public int $minimum = 3600;

    /** @var array{ipv4: list<string>, ipv6: list<string>} */
    public array $detected = ['ipv4' => [], 'ipv6' => []];

    /** 辅助名称服务器的地址，每行一个。 */
    public string $secondaries = '';

    /**
     * 代理为辅助服务器报告的内容；DNS 服务器无法应答时为 null。
     *
     * @var array{addresses: list<string>, notify: list<string>, catalog: string, zones: int}|null
     */
    public ?array $secondaryState = null;

    public function mount(DnsSettings $settings, ZoneTemplate $template, AgentClient $agent, Secondaries $secondaries): void
    {
        $this->useSecondaries($secondaries->get());
        $template->detectAddresses();
        $this->nameservers = implode(', ', $settings->nameservers());
        $this->nameserverIps = $this->ipRows($settings->nameserverIps());
        $this->ipv4 = (string) $settings->ipv4();
        $this->ipv6 = (string) $settings->ipv6();
        $this->defaultTtl = $settings->defaultTtl();
        $this->hostmaster = (string) $settings->hostmaster();
        ['refresh' => $this->refresh, 'retry' => $this->retry, 'expire' => $this->expire, 'minimum' => $this->minimum] = $settings->soa();
        try {
            $found = $agent->call('system.addresses');
            $this->detected = ['ipv4' => $found['ipv4'] ?? [], 'ipv6' => $found['ipv6'] ?? []];
        } catch (AgentException) {
            // 仅为建议；这些字段仍然可用。
        }
    }

    /**
     * 地址行跟随上方输入的名称。
     */
    public function updatedNameservers(): void
    {
        $this->nameserverIps = $this->ipRows(array_column($this->nameserverIps, 'ip', 'host'));
    }

    public function save(DnsSettings $settings, ZoneTemplate $template, Zones $zones, NameserverIps $ips): void
    {
        $this->ipv4 = trim($this->ipv4);
        $this->ipv6 = trim($this->ipv6);
        $this->hostmaster = trim($this->hostmaster);
        $hosts = $this->hosts();
        $this->nameserverIps = $this->ipRows(array_column($this->nameserverIps, 'ip', 'host'));

        $this->validate([
            'ipv4' => ['nullable', 'ipv4'],
            'ipv6' => ['nullable', 'ipv6'],
            'defaultTtl' => ['required', 'integer', 'min:'.DnsRecords::MIN_TTL, 'max:'.DnsRecords::MAX_TTL],
            'hostmaster' => ['nullable', 'email:rfc'],
            'refresh' => ['required', 'integer', 'min:1200', 'max:2419200'],
            'retry' => ['required', 'integer', 'min:180', 'max:2419200'],
            'expire' => ['required', 'integer', 'min:3600', 'max:4838400'],
            'minimum' => ['required', 'integer', 'min:60', 'max:86400'],
            'nameserverIps.*.ip' => ['nullable', 'ipv4'],
        ], [], [
            'ipv4' => __('IPv4 address'),
            'ipv6' => __('IPv6 address'),
            'defaultTtl' => __('default TTL'),
            'hostmaster' => __('administrator email'),
            'refresh' => 'yenileme',
            'retry' => __('retry'),
            'expire' => __('expire'),
            'minimum' => __('negative TTL'),
            'nameserverIps.*.ip' => __('name server\'s IP address'),
        ]);
        foreach ($hosts as $h) {
            if (DnsRecords::hostname($h, 'invalid') === null || ! str_contains($h, '.')) {
                $this->addError('nameservers', __('":h" is not a valid name server; write the full name, for example ns1.example.com.', ['h' => $h]));

                return;
            }
        }
        if (count($hosts) === 1) {
            $this->addError('nameservers', __('Write at least two name servers or leave the field empty.'));

            return;
        }

        // 更改前每个区域的名称服务器，用于更新仍在使用它们的区域。
        $before = $this->applyToZones
            ? DnsZone::all()->mapWithKeys(fn (DnsZone $z) => [$z->id => $template->nameservers($z->name)])
            : collect();

        $settings->save([
            'nameservers' => $hosts,
            'ipv4' => $this->ipv4 ?: null,
            'ipv6' => $this->ipv6 ?: null,
            'default_ttl' => $this->defaultTtl,
            'hostmaster' => $this->hostmaster ?: null,
            'soa' => ['refresh' => $this->refresh, 'retry' => $this->retry, 'expire' => $this->expire, 'minimum' => $this->minimum],
        ]);
        $this->nameservers = implode(', ', $hosts);
        $moved = $ips->save(array_column($this->nameserverIps, 'ip', 'host'));
        $this->nameserverIps = $this->ipRows($settings->nameserverIps());

        $updated = 0;
        foreach ($before as $id => $old) {
            $zone = DnsZone::with('records')->find($id);
            $new = $template->nameservers($zone->name);
            $current = $zone->nameservers();
            sort($current);
            sort($old);
            if ($current !== $old || $old === $new) {
                continue;
            }
            $zones->change($zone, function (DnsZone $zone) use ($new) {
                $ns = $zone->records()->where('name', '@')->where('type', 'NS');
                $ttl = (clone $ns)->value('ttl') ?? $zone->default_ttl;
                $ns->delete();
                foreach ($new as $host) {
                    $zone->records()->create(['name' => '@', 'type' => 'NS', 'content' => $host, 'ttl' => $ttl]);
                }
            });
            $updated++;
        }
        $this->applyToZones = false;

        $this->dispatch('toast', message: __('DNS settings saved.')
            .($updated ? ' '.trans_choice('Name servers updated for :count zone.|Name servers updated for :count zones.', $updated) : '')
            .($moved ? ' '.trans_choice('Name server A record moved to the new address in :count zone.|Name server A records moved to the new address in :count zones.', $moved) : ''));
    }

    public function saveSecondaries(Secondaries $secondaries): void
    {
        $list = Secondaries::lines($this->secondaries);
        if (count($list) > Secondaries::MAX) {
            $this->addError('secondaries', __('At most :max addresses can be entered.', ['max' => Secondaries::MAX]));

            return;
        }
        foreach ($list as $address) {
            if (! Secondaries::isAddress($address)) {
                $this->addError('secondaries', __(':address is not an IP address or network.', ['address' => $address]));

                return;
            }
        }
        $before = $this->secondaryState['addresses'] ?? [];
        $result = $secondaries->set($list);
        if (is_string($result)) {
            $this->addError('secondaries', __('Not saved; the DNS server runs with its previous settings: :result', ['result' => $result]));

            return;
        }
        if ($result['addresses'] === $before) {
            $this->useSecondaries($result);
            $this->dispatch('toast', message: __('No changes.'));

            return;
        }
        $this->useSecondaries($result);
        $this->dispatch('toast',
            message: $result['addresses'] === []
                ? __('Secondary name servers removed; zones are no longer transferred.')
                : trans_choice(':count zone is open to the secondary name servers, and they were notified.|:count zones are open to the secondary name servers, and they were notified.', $result['zones']),
            source: $this->getId(),
            undo: ['method' => 'undoSecondaries', 'args' => [$before]],
        );
    }

    /**
     * @param  list<string>  $addresses
     */
    public function undoSecondaries(array $addresses, Secondaries $secondaries): void
    {
        $result = $secondaries->set(array_values(array_filter($addresses, 'is_string')));
        if (is_string($result)) {
            $this->addError('secondaries', __('The previous settings could not be restored: :result', ['result' => $result]));

            return;
        }
        $this->useSecondaries($result);
        $this->dispatch('toast', message: __('Change undone.'));
    }

    public function openAdd(): void
    {
        $this->openRecordForm(defaultTtl: $this->defaultTtl);
    }

    public function openEdit(int $index, DnsSettings $settings): void
    {
        $row = $settings->template()[$index] ?? null;
        if ($row !== null) {
            $this->openRecordForm($index, [...$row, 'ttl' => $row['ttl'] ?? $settings->defaultTtl()]);
        }
    }

    public function saveRecord(DnsSettings $settings): void
    {
        $rows = $settings->template();
        if ($this->recordKey !== null) {
            if (! isset($rows[$this->recordKey])) {
                return;
            }
            $this->recordType = $rows[$this->recordKey]['type'];
        }

        $typed = $this->recordValue;
        $this->recordValue = strtr($typed, self::SAMPLE);
        $record = $this->validatedRecord(self::SAMPLE['<domain>']);
        $this->recordValue = $typed;
        if ($record === null) {
            return;
        }
        $record['content'] = strtr($record['content'], array_flip(self::SAMPLE));
        if ($record['type'] === 'NS' && $record['name'] === '@') {
            $this->addError('recordName', __('The domain\'s NS records come from the name server setting above.'));

            return;
        }
        $others = array_filter($rows, fn ($k) => $k !== $this->recordKey, ARRAY_FILTER_USE_KEY);
        if ($this->conflictsWith($record, $others)) {
            return;
        }

        $previous = $rows;
        if ($this->recordKey === null) {
            $rows[] = $record;
        } else {
            $rows[$this->recordKey] = $record;
        }
        $settings->save(['template' => array_values($rows)]);
        $this->editingRecord = false;
        $this->toastWithUndo($this->recordKey === null ? __('Record added to the template.') : __('Template record updated.'), $previous);
    }

    public function deleteRow(int $index, DnsSettings $settings): void
    {
        $rows = $settings->template();
        if (! isset($rows[$index])) {
            return;
        }
        $previous = $rows;
        unset($rows[$index]);
        $settings->save(['template' => array_values($rows)]);
        $this->toastWithUndo(__('Template record deleted.'), $previous);
    }

    public function restoreDefaults(DnsSettings $settings): void
    {
        $previous = $settings->template();
        $settings->save(['template' => DnsSettings::DEFAULT_TEMPLATE]);
        $this->toastWithUndo(__('The template is back to its defaults.'), $previous);
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     */
    public function undoTemplate(array $rows, DnsSettings $settings): void
    {
        $settings->save(['template' => array_values($rows)]);
        $this->dispatch('toast', message: __('Change undone.'));
    }

    public function render(DnsSettings $settings, ZoneTemplate $template): View
    {
        return view('livewire.dns.settings', [
            'rows' => $settings->template(),
            'example' => $template->nameservers('example.com'),
            'server' => Setting::get('dns.server', []),
        ]);
    }

    /**
     * @param  array{addresses: list<string>, notify: list<string>, catalog: string, zones: int}|null  $state
     */
    private function useSecondaries(?array $state): void
    {
        $this->secondaryState = $state;
        $this->secondaries = implode("\n", $state['addresses'] ?? []);
        $this->resetErrorBag('secondaries');
    }

    /**
     * 字段中输入的名称服务器，转换为小写的普通名称。
     *
     * @return list<string>
     */
    private function hosts(): array
    {
        return array_values(array_unique(array_filter(array_map(
            fn ($h) => rtrim(mb_strtolower(trim($h)), '.'),
            preg_split('/[\s,]+/', $this->nameservers) ?: [],
        ))));
    }

    /**
     * @param  array<string, string>  $ips
     * @return list<array{host: string, ip: string}>
     */
    private function ipRows(array $ips): array
    {
        return array_map(fn ($host) => ['host' => $host, 'ip' => (string) ($ips[$host] ?? '')], $this->hosts());
    }

    /**
     * @param  list<array<string, mixed>>  $previous
     */
    private function toastWithUndo(string $message, array $previous): void
    {
        $this->dispatch('toast', message: $message, source: $this->getId(), undo: ['method' => 'undoTemplate', 'args' => [$previous]]);
    }
}
