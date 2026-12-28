<?php

namespace App\Livewire\Settings;

use App\Models\ApiKey;
use App\Services\Settings\ApiKeys;
use Illuminate\Contracts\View\View;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;
use Symfony\Component\HttpFoundation\IpUtils;

/**
 * 设置 → API 密钥：用于面板 API 的密钥，仅显示
 * 一次，可撤销并支持恢复。
 */
#[Layout('components.layouts.app')]
#[Title('API keys · Cpx')]
class ApiKeyIndex extends Component
{
    /** 有效期选项：天数 => 标签（"" 表示永不过期）。 */
    public const EXPIRY = ['30' => '30 days', '90' => '90 days', '365' => '1 year', '' => 'No expiry'];

    public bool $creating = false;

    public string $name = '';

    public string $scope = 'read';

    public string $expires = '365';

    public string $ips = '';

    public ?int $revokingId = null;

    /** @var array{name: string, key: string}|null 新密钥，仅显示一次 */
    public ?array $created = null;

    public function openCreate(): void
    {
        $this->resetValidation();
        $this->name = $this->ips = '';
        $this->scope = 'read';
        $this->expires = '365';
        $this->creating = true;
    }

    public function create(ApiKeys $keys): void
    {
        $this->name = trim($this->name);
        $this->validate([
            'name' => ['required', 'string', 'max:80'],
            'scope' => ['required', Rule::in(array_keys(ApiKey::SCOPES))],
            'expires' => [Rule::in(array_keys(self::EXPIRY))],
        ], [], ['name' => 'name', 'scope' => 'rights', 'expires' => __('validity')]);
        $ips = array_values(array_unique(array_filter(array_map('trim', preg_split('/[\s,;]+/', $this->ips) ?: []))));
        foreach ($ips as $ip) {
            if (! $this->validRange($ip)) {
                $this->addError('ips', __(':ip is not a valid IP address or range.', ['ip' => $ip]));

                return;
            }
        }
        if (count($ips) > 20) {
            $this->addError('ips', __('Enter 20 addresses at most.'));

            return;
        }
        [$key, $plain] = $keys->create(auth()->user(), $this->name, $this->scope, $ips,
            $this->expires === '' ? null : now()->addDays((int) $this->expires));
        $this->creating = false;
        $this->created = ['name' => $key->name, 'key' => $plain];
        $this->dispatch('toast', message: __('API key :name created.', ['name' => $key->name]), source: $this->getId(), undo: ['method' => 'revokeNow', 'args' => [$key->id]]);
    }

    /**
     * 撤销“创建密钥”：该密钥立即失效。
     */
    public function revokeNow(ApiKeys $keys, int $id): void
    {
        $key = ApiKey::where('kind', ApiKey::PANEL)->whereNull('revoked_at')->find($id);
        if ($key === null) {
            return;
        }
        $keys->revoke($key);
        $this->dispatch('toast', message: __('API key :name taken back.', ['name' => $key->name]));
    }

    public function confirmRevoke(int $id): void
    {
        $this->revokingId = ApiKey::where('kind', ApiKey::PANEL)->whereNull('revoked_at')->find($id)?->id;
    }

    public function revoke(ApiKeys $keys): void
    {
        $key = $this->revokingId ? ApiKey::where('kind', ApiKey::PANEL)->whereNull('revoked_at')->find($this->revokingId) : null;
        $this->revokingId = null;
        if ($key === null) {
            return;
        }
        $keys->revoke($key);
        $this->dispatch('toast', message: __('API key :name revoked.', ['name' => $key->name]), source: $this->getId(), undo: ['method' => 'restore', 'args' => [$key->id]]);
    }

    public function restore(ApiKeys $keys, int $id): void
    {
        $key = ApiKey::where('kind', ApiKey::PANEL)->find($id);
        if ($key !== null && $keys->restore($key)) {
            $this->dispatch('toast', message: __('API key :name is valid again.', ['name' => $key->name]));
        }
    }

    public function render(): View
    {
        return view('livewire.settings.api-keys', [
            // 命令行密钥属于各自的用户（账户安全）。
            'keys' => ApiKey::with('user')->where('kind', ApiKey::PANEL)
                ->where(fn ($q) => $q->whereNull('revoked_at')->orWhere('revoked_at', '>', now()->subDays(30)))
                ->orderByRaw('revoked_at is not null')->latest()->get(),
            'baseUrl' => url('/api/v1'),
            'installUrl' => route('cli.install'),
        ]);
    }

    private function validRange(string $value): bool
    {
        [$ip, $bits] = array_pad(explode('/', $value, 2), 2, null);
        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return false;
        }
        if ($bits === null) {
            return true;
        }
        $max = str_contains($ip, ':') ? 128 : 32;

        return ctype_digit($bits) && (int) $bits >= 8 && (int) $bits <= $max && IpUtils::checkIp($ip, $value);
    }
}
