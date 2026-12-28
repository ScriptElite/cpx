<?php

namespace App\Livewire\Settings;

use App\Jobs\EnableDiskQuotas;
use App\Models\Setting;
use App\Services\Agent\AgentException;
use App\Services\Customers\DiskQuotas;
use App\Services\Settings\PanelSettings;
use Illuminate\Contracts\View\View;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * 设置 → 服务器：服务器名称（hostnamectl）、轮转日志
 * 保留多久、是否强制执行客户的磁盘限制
 * （DiskQuotas），以及其地址、操作系统和硬件。
 */
#[Layout('components.layouts.app')]
#[Title('Server · Cpx')]
class ServerSettings extends Component
{
    /** 轮转日志可以保留的天数。 */
    public const LOG_DAYS = [7, 14, 30, 60, 90, 180, 365];

    public string $hostname = '';

    public int $logDays = 14;

    public ?string $agentError = null;

    public bool $confirmingQuota = false;

    public function mount(PanelSettings $settings, DiskQuotas $quotas): void
    {
        try {
            $quotas->refreshStatus();
        } catch (AgentException) {
            // 显示最近已知的状态。
        }
        try {
            $this->hostname = (string) ($settings->server()['hostname'] ?? '');
            $this->logDays = $settings->logKeepDays();
        } catch (AgentException $e) {
            $this->agentError = __('The server agent could not be reached: :reason', ['reason' => $e->reason]);
        }
    }

    public function save(PanelSettings $settings): void
    {
        $this->hostname = strtolower(trim($this->hostname));
        $this->validate([
            'hostname' => ['required', 'max:253', 'regex:/^(?=.{1,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)(\.[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)*$/'],
        ], ['hostname.regex' => __('Enter a valid server name, for example srv-sh-01 or srv-sh-01.example.com.')], ['hostname' => __('server name')]);
        try {
            $previous = (string) ($settings->server()['hostname'] ?? '');
            $previousDays = $settings->logKeepDays();
        } catch (AgentException $e) {
            $this->addError('hostname', __('The server agent could not be reached: :reason', ['reason' => $e->reason]));

            return;
        }
        // 通过其他方式设置的值可以保留；新值则从列表中选择。
        if ($this->logDays !== $previousDays) {
            $this->validate(['logDays' => ['required', 'integer', Rule::in(self::LOG_DAYS)]], [], ['logDays' => __('retention period')]);
        }
        if ($previous === $this->hostname && $previousDays === $this->logDays) {
            $this->dispatch('toast', message: __('No changes.'));

            return;
        }
        if ($previous !== $this->hostname) {
            try {
                $settings->setHostname($this->hostname);
            } catch (AgentException $e) {
                $this->addError('hostname', __('The server name could not be changed: :reason', ['reason' => $e->reason]));

                return;
            }
            $this->dispatch('toast', message: __('The server is now named :hostname.', ['hostname' => $this->hostname]), source: $this->getId(), undo: ['method' => 'undoHostname', 'args' => [$previous]]);
        }
        if ($previousDays !== $this->logDays) {
            try {
                $settings->setLogKeepDays($this->logDays);
            } catch (AgentException $e) {
                $this->addError('logDays', __('The retention period could not be changed: :reason', ['reason' => $e->reason]));

                return;
            }
            $this->dispatch('toast', message: __('Logs will now be kept for :days days.', ['days' => $this->logDays]), source: $this->getId(), undo: ['method' => 'undoLogDays', 'args' => [$previousDays]]);
        }
    }

    public function undoHostname(PanelSettings $settings, string $previous): void
    {
        $previous = strtolower(trim($previous));
        if ($previous === '' || ! preg_match('/^[a-z0-9.-]{1,253}$/', $previous)) {
            return;
        }
        try {
            $settings->setHostname($previous);
        } catch (AgentException $e) {
            $this->dispatch('toast', message: __('The server name could not be changed back: :reason', ['reason' => $e->reason]));

            return;
        }
        $this->hostname = $previous;
        $this->resetValidation();
        $this->dispatch('toast', message: __('The server is named :previous again.', ['previous' => $previous]));
    }

    public function undoLogDays(PanelSettings $settings, int $previous): void
    {
        if ($previous < 1 || $previous > 365) {
            return;
        }
        try {
            $settings->setLogKeepDays($previous);
        } catch (AgentException $e) {
            $this->dispatch('toast', message: __('The retention period could not be restored: :reason', ['reason' => $e->reason]));

            return;
        }
        $this->logDays = $previous;
        $this->resetValidation();
        $this->dispatch('toast', message: __('Logs will be kept for :days days again.', ['days' => $previous]));
    }

    public function openQuota(): void
    {
        $this->confirmingQuota = true;
    }

    /**
     * 在后台开启磁盘配额（安装软件包、fstab、统计）。
     */
    public function enableQuota(DiskQuotas $quotas): void
    {
        $this->confirmingQuota = false;
        if ($quotas->enabling()) {
            return;
        }
        Setting::put(DiskQuotas::ENABLING, now()->toIso8601String());
        Setting::put(DiskQuotas::ERROR, null);
        EnableDiskQuotas::dispatch();
    }

    /**
     * 强制执行磁盘限制（true）或仅将其作为警告。
     */
    public function enforceQuota(DiskQuotas $quotas, bool $enforce): void
    {
        try {
            $quotas->setWanted($enforce);
        } catch (AgentException $e) {
            $this->dispatch('toast', message: __('Disk limits could not be changed: :reason', ['reason' => $e->reason]));

            return;
        }
        $this->dispatch('toast', message: $enforce ? __('Disk limits are now enforced.') : __('The disk limit is now only a warning.'), source: $this->getId(),
            undo: ['method' => 'enforceQuota', 'args' => [! $enforce]]);
    }

    public function checkQuota(DiskQuotas $quotas): void
    {
        try {
            $quotas->refreshStatus();
        } catch (AgentException $e) {
            $this->dispatch('toast', message: __('The server agent could not be reached: :reason', ['reason' => $e->reason]));
        }
    }

    public function render(PanelSettings $settings): View
    {
        try {
            $server = $settings->server();
        } catch (AgentException) {
            $server = null;
        }

        // 通过其他方式设置的值会保留在选项中。
        $options = self::LOG_DAYS;
        if (! in_array($this->logDays, $options, true) && $this->logDays >= 1 && $this->logDays <= 365) {
            $options[] = $this->logDays;
            sort($options);
        }

        $quotas = app(DiskQuotas::class);

        return view('livewire.settings.server', ['server' => $server, 'logDayOptions' => $options, 'quota' => [
            'status' => $quotas->status(),
            'wanted' => $quotas->wanted(),
            'enabling' => $quotas->enabling(),
            'broken' => $quotas->broken(),
            'error' => Setting::get(DiskQuotas::ERROR),
        ]]);
    }
}
