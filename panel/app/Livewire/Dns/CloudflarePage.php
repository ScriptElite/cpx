<?php

namespace App\Livewire\Dns;

use App\Jobs\SyncDnsZone;
use App\Models\CloudflareAccount;
use App\Models\Setting;
use App\Services\Cloudflare\CloudflareException;
use App\Services\Cloudflare\CloudflareSettings;
use App\Services\Cloudflare\CloudflareZones;
use App\Services\Dns\Zones;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * Cloudflare 账户（API 令牌）以及 Cpx 为 DNS 托管在 Cloudflare 的
 * 区域所做的选择。
 */
#[Layout('components.layouts.app')]
#[Title('Cloudflare · Cpx')]
class CloudflarePage extends Component
{
    public bool $editing = false;

    /** 正在编辑的账户；连接新账户时为 null。 */
    public ?int $accountId = null;

    public string $name = '';

    public string $token = '';

    /**
     * 令牌检查所发现的内容，在保存前显示。
     *
     * @var array{account: ?string, zones: int, checks: array<string, bool>}|null
     */
    public ?array $checked = null;

    public bool $proxySites = true;

    public bool $strictSsl = true;

    public bool $purgeAfterDeploy = false;

    public function mount(CloudflareSettings $settings): void
    {
        $this->proxySites = $settings->proxySites();
        $this->strictSsl = $settings->strictSsl();
        $this->purgeAfterDeploy = $settings->purgeAfterDeploy();
    }

    public function connect(): void
    {
        $this->reset('accountId', 'name', 'token', 'checked');
        $this->resetValidation();
        $this->editing = true;
    }

    public function edit(int $id): void
    {
        $account = CloudflareAccount::findOrFail($id);
        $this->reset('token', 'checked');
        $this->resetValidation();
        $this->accountId = $account->id;
        $this->name = $account->name;
        $this->editing = true;
    }

    public function updatedToken(): void
    {
        $this->checked = null;
    }

    /**
     * 试用令牌并显示它可以做什么。
     */
    public function test(CloudflareZones $zones): bool
    {
        $this->validate(['token' => ['required', 'string', 'min:20', 'max:200', 'regex:/^[A-Za-z0-9_-]+$/']], [
            'token.regex' => __('A token has only letters, digits, - and _; copy it from Cloudflare as it is.'),
            'token.min' => __('The token looks incomplete; copy it from Cloudflare as it is.'),
        ], ['token' => __('API key')]);
        $probe = new CloudflareAccount(['name' => 'probe', 'token' => trim($this->token)]);
        try {
            $zones->check($probe);
        } catch (CloudflareException $e) {
            $this->checked = null;
            $this->addError('token', $e->getMessage());

            return false;
        }
        $this->checked = ['account' => $probe->account_name, 'zones' => $probe->zones_count, 'checks' => $probe->checks ?? []];

        return true;
    }

    public function save(CloudflareZones $zones): void
    {
        $this->name = trim($this->name);
        $this->validate(['name' => ['required', 'string', 'max:60']], [], ['name' => __('name')]);
        $account = $this->accountId !== null ? CloudflareAccount::findOrFail($this->accountId) : new CloudflareAccount;
        if ($account->exists && trim($this->token) === '') {
            $account->update(['name' => $this->name]);
            $this->editing = false;
            $this->dispatch('toast', message: __('Account saved.'));

            return;
        }
        if (! $this->test($zones)) {
            return;
        }
        $account->fill(['name' => $this->name, 'token' => trim($this->token)]);
        $zones->check($account);
        $account->save();
        $this->editing = false;
        $this->reset('token', 'checked');

        // 为区域同步失败的账户提供了新令牌：重新同步它们。
        foreach ($account->zones as $zone) {
            SyncDnsZone::dispatch($zone);
        }
        $this->dispatch('toast', message: __(':name connected; :count domains visible.', ['name' => $account->name, 'count' => $account->zones_count]));
    }

    public function refresh(int $id, CloudflareZones $zones): void
    {
        $account = CloudflareAccount::findOrFail($id);
        try {
            $zones->check($account);
        } catch (CloudflareException $e) {
            $this->dispatch('toast', message: $e->getMessage());

            return;
        }
        $this->dispatch('toast', message: __(':name checked; :count domains visible.', ['name' => $account->name, 'count' => $account->zones_count]));
    }

    public function remove(int $id): void
    {
        $account = CloudflareAccount::withCount('zones as panel_zones')->findOrFail($id);
        if ($account->panel_zones > 0) {
            $this->dispatch('toast', message: trans_choice('{1} One zone uses this account; move it back to this server first.|[2,*] :count zones use this account; move them back to this server first.', $account->panel_zones, ['count' => $account->panel_zones]));

            return;
        }
        $token = Str::random(24);
        $saved = $account->only(['name', 'account_id', 'account_name', 'zones_count', 'checks', 'status', 'last_error']);
        $saved['token'] = Crypt::encryptString($account->token);
        Cache::put('cloudflare-account-undo:'.$token, $saved, Zones::UNDO_SECONDS);
        $account->delete();
        $this->dispatch('toast', message: __(':name removed.', ['name' => $saved['name']]), source: $this->getId(), undo: ['method' => 'undoRemove', 'args' => [$token]]);
    }

    public function undoRemove(string $token): void
    {
        $saved = Cache::pull('cloudflare-account-undo:'.$token);
        if (! is_array($saved)) {
            return;
        }
        $saved['token'] = Crypt::decryptString($saved['token']);
        CloudflareAccount::create($saved);
        $this->dispatch('toast', message: __(':name restored.', ['name' => $saved['name']]));
    }

    public function saveDefaults(CloudflareSettings $settings): void
    {
        $settings->save(['proxy_sites' => $this->proxySites, 'strict_ssl' => $this->strictSsl, 'purge_after_deploy' => $this->purgeAfterDeploy]);
        $this->dispatch('toast', message: __('Cloudflare settings saved.'));
    }

    public function render(): View
    {
        return view('livewire.dns.cloudflare', [
            'accounts' => CloudflareAccount::withCount('zones as panel_zones')->orderBy('name')->get(),
            'ipsUpdated' => Setting::get('cloudflare.ips_updated_at'),
        ]);
    }
}
