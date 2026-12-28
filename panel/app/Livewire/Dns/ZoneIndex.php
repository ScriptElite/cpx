<?php

namespace App\Livewire\Dns;

use App\Enums\ZoneStatus;
use App\Jobs\SetupDnsServer;
use App\Livewire\Attributes\ForCustomers;
use App\Models\DnsZone;
use App\Models\Setting;
use App\Models\Site;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Services\Agent\AgentUnavailableException;
use App\Services\Dns\Zones;
use App\Support\Hostnames;
use Illuminate\Contracts\View\View;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

#[Layout('components.layouts.app')]
#[Title('Domains & DNS · Cpx')]
#[ForCustomers(feature: 'dns', except: ['setupServer', 'openCreate', 'create', 'undoCreate', 'confirmDelete', 'deleteSelected', 'undoDelete'])]
class ZoneIndex extends Component
{
    use WithPagination;

    #[Url(as: 'q', except: '')]
    public string $search = '';

    /** 为空字符串表示所有区域，"problem" 表示需要关注的区域。 */
    #[Url(as: 'status', except: '')]
    public string $filter = '';

    /** @var list<int> */
    public array $selected = [];

    public bool $creating = false;

    public string $domain = '';

    /** "template" 或 "empty"。 */
    public string $start = 'template';

    public bool $confirmingDelete = false;

    /**
     * 代理对 PowerDNS 的说明：状态为 ready、missing、
     * stopped、installing、failed 或 offline 之一。
     *
     * @var array{state: string, version?: ?string, error?: ?string}
     */
    public array $server = ['state' => 'ready'];

    public function mount(AgentClient $agent): void
    {
        $this->refreshServer($agent);
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function updatedFilter(): void
    {
        $this->resetPage();
    }

    /**
     * 在 PowerDNS 安装期间进行轮询。
     */
    public function refreshServer(AgentClient $agent): void
    {
        $setup = Setting::get('dns.server', []);
        if (($setup['state'] ?? null) === 'installing') {
            $this->server = ['state' => 'installing'];

            return;
        }
        try {
            $status = $agent->call('dns.status');
        } catch (AgentException $e) {
            $this->server = ['state' => 'offline', 'error' => $e instanceof AgentUnavailableException ? null : $e->reason];

            return;
        }
        $this->server = match (true) {
            (bool) ($status['running'] ?? false) => ['state' => 'ready', 'version' => $status['version'] ?? null],
            ($setup['state'] ?? null) === 'failed' => ['state' => 'failed', 'error' => $setup['error'] ?? null],
            (bool) ($status['configured'] ?? false) => ['state' => 'stopped', 'error' => $status['error'] ?? null],
            default => ['state' => 'missing'],
        };
    }

    /**
     * 在后台安装（或修复）PowerDNS。
     */
    public function setupServer(): void
    {
        Setting::put('dns.server', ['state' => 'installing', 'at' => now()->toIso8601String()]);
        $this->server = ['state' => 'installing'];
        SetupDnsServer::dispatch();
    }

    public function openCreate(): void
    {
        $this->reset('domain', 'start');
        $this->resetValidation();
        $this->creating = true;
    }

    public function create(Zones $zones): void
    {
        $this->domain = Hostnames::normalize($this->domain);
        $this->validate([
            'domain' => [
                'required',
                fn ($attr, $value, $fail) => Hostnames::isValidDomain($value) ? null : $fail(__('Enter a valid domain, for example example.com.')),
                Rule::unique('dns_zones', 'name'),
            ],
            'start' => ['required', Rule::in(['template', 'empty'])],
        ], [
            'domain.unique' => __('This domain already has a DNS zone.'),
        ], [
            'domain' => __('domain'),
        ]);

        // 已被某个区域占用的名称会在那里保留其记录：第二个
        // 嵌套区域永远不会被查询。
        $held = $zones->holding($this->domain);
        if ($held !== null && ! auth()->user()->is_admin) {
            $visible = DnsZone::visibleTo(auth()->user())->whereKey($held->id)->exists();
            $this->addError('domain', $visible
                ? __('The :zone zone already covers this domain; add its records there.', ['zone' => $held->name])
                : __('This domain is kept in the :zone zone of another account.', ['zone' => $held->name]));

            return;
        }

        $zone = $zones->create($this->domain, empty: $this->start === 'empty');
        $this->creating = false;
        $this->dispatch('toast',
            message: __(':name added.', ['name' => $zone->name]),
            source: $this->getId(),
            undo: ['method' => 'undoCreate', 'args' => [$zone->id]],
        );
    }

    public function undoCreate(int $id, Zones $zones): void
    {
        $zone = DnsZone::find($id);
        if ($zone !== null) {
            $zones->delete($zone);
        }
    }

    public function confirmDelete(): void
    {
        if ($this->selected !== []) {
            $this->confirmingDelete = true;
        }
    }

    public function deleteSelected(Zones $zones): void
    {
        $list = DnsZone::whereKey($this->selected)->get();
        $tokens = $zones->delete(...$list->all());
        $this->selected = [];
        $this->confirmingDelete = false;
        if ($tokens === []) {
            return;
        }
        $this->dispatch('toast',
            message: count($tokens) === 1 ? __('Deleting :name.', ['name' => $list->firstWhere('id', array_key_first($tokens))->name]) : __('Deleting :tokens DNS zone.|Deleting :tokens DNS zones.', ['tokens' => count($tokens)]),
            source: $this->getId(),
            undo: ['method' => 'undoDelete', 'args' => [array_values($tokens)]],
        );
    }

    /**
     * @param  list<string>  $tokens
     */
    public function undoDelete(array $tokens, Zones $zones): void
    {
        $restored = array_filter(array_map(fn ($t) => $zones->undo((string) $t), $tokens));
        $this->dispatch('toast', message: count($restored) === count($tokens)
            ? __('Deletion undone.')
            : __('Some zones could not be brought back; a new zone with the same name may have been added.'));
    }

    public function render(): View
    {
        $zones = DnsZone::visibleTo(auth()->user())
            ->with('site', 'cloudflareAccount')
            ->withCount('records')
            ->when($this->search !== '', function ($q) {
                $term = '%'.str_replace(['%', '_'], ['\%', '\_'], mb_strtolower($this->search)).'%';
                $q->where('name', 'like', $term);
            })
            ->when($this->filter === 'problem', fn ($q) => $q->where('status', ZoneStatus::Failed))
            ->orderBy('name')
            ->paginate(25);

        $selectedZones = $this->confirmingDelete ? DnsZone::visibleTo(auth()->user())->whereKey($this->selected)->orderBy('name')->get() : collect();

        // DNS 保存在其他账户的区域中的站点：其记录存在于此，
        // 但不在下方列表中。
        $foreignSites = collect();
        if (! auth()->user()->is_admin) {
            $owned = DnsZone::visibleTo(auth()->user())->whereNotNull('site_id')->pluck('site_id')->all();
            $foreignSites = Site::visibleTo(auth()->user())
                ->whereNotIn('id', $owned)
                ->get()
                ->map(fn (Site $site) => ['site' => $site, 'zone' => app(Zones::class)->holding($site->domain)])
                ->filter(fn (array $row) => $row['zone'] !== null)
                ->values();
        }

        return view('livewire.dns.index', [
            'zones' => $zones,
            'busy' => $zones->getCollection()->contains(fn (DnsZone $z) => $z->status->isBusy()),
            'selectedZones' => $selectedZones,
            'foreignSites' => $foreignSites,
        ]);
    }
}
