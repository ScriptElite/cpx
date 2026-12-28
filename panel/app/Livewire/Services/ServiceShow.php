<?php

namespace App\Livewire\Services;

use App\Models\TuningChange;
use App\Services\System\SystemServices;
use App\Services\Tuning\Optimization;
use App\Services\Tuning\Tuner;
use App\Services\Tuning\TuningSettings;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * 单个系统服务（仅限管理员）：它的状态、列表中的操作外加
 * 重新加载和开机设置、它最新的日志行，以及对于 Nginx、Apache、
 * 数据库服务器、Postfix 和 PowerDNS，值得调整的设置。
 * 每项更改都可以从其提示中撤销。
 */
#[Layout('components.layouts.app')]
class ServiceShow extends Component
{
    public const TABS = ['recs' => 'Suggestions', 'log' => 'Log', 'settings' => 'Settings'];

    public string $unit;

    #[Url(except: 'log')]
    public string $tab = 'log';

    public int $lines = 100;

    /** @var array<string, string|bool> 设置表单 */
    public array $settings = [];

    /** @var array<string, mixed> 服务器当前的设置值 */
    public array $current = [];

    public ?string $confirming = null;

    public ?string $refused = null;

    public ?string $settingsError = null;

    public function mount(string $unit, SystemServices $services): void
    {
        $this->unit = $unit;
        $error = null;
        $service = $services->find($unit, $error);
        if ($service === null && $services->list() !== null) {
            abort(404);
        }
        $optimized = Optimization::supports($unit);
        if (! request()->has('tab') && $optimized) {
            // 数据库服务器或 PHP 版本默认打开其建议页。
            $this->tab = 'recs';
        }
        if (! array_key_exists($this->tab, self::TABS) || ($this->tab === 'settings' && empty($service['settings'])) || ($this->tab === 'recs' && ! $optimized)) {
            $this->tab = 'log';
        }
        if (! empty($service['settings'])) {
            $this->loadSettings($services, $service['settings']);
        }
    }

    /**
     * 启动、停止、重启、重新加载或开机设置；会中断客户
     * 正在使用的内容的停止或重启会先询问。
     */
    public function act(string $action, SystemServices $services): void
    {
        $this->refused = null;
        if (! in_array($action, ['start', 'stop', 'restart', 'reload', 'enable', 'disable'], true)) {
            return;
        }
        if ($action === 'stop' || ($action === 'restart' && $services->affects($this->unit) !== null)) {
            $this->confirming = $action;

            return;
        }
        $this->run($action, $services);
    }

    public function confirm(SystemServices $services): void
    {
        $action = $this->confirming;
        $this->confirming = null;
        if ($action !== null) {
            $this->run($action, $services);
        }
    }

    public function undo(string $action, SystemServices $services): void
    {
        if (in_array($action, ['start', 'stop', 'enable', 'disable'], true)) {
            $this->run($action, $services, false);
        }
    }

    public function moreLines(): void
    {
        $this->lines = min(1000, $this->lines * 2);
    }

    public function saveSettings(SystemServices $services): void
    {
        $service = $services->find($this->unit);
        $section = $service['settings'] ?? null;
        if ($section === null || ! isset(SystemServices::SETTINGS[$section])) {
            return;
        }
        $values = [];
        $rules = [];
        $names = [];
        foreach (SystemServices::SETTINGS[$section] as $key => $field) {
            [$label, , $min, $max] = $field;
            if (($field[5] ?? null) === 'link') {
                continue;
            }
            $rules["settings.{$key}"] = match (true) {
                $key === 'worker_processes' => ['required', 'regex:/^(auto|[1-9]\d{0,2})$/'],
                ($field[5] ?? null) === 'switch' => ['boolean'],
                default => ['required', 'integer', "between:{$min},{$max}"],
            };
            $names["settings.{$key}"] = mb_strtolower($label);
        }
        $this->validate($rules, ['settings.worker_processes.regex' => __('Enter "auto" or a number from 1 to 999.')], $names);
        foreach (SystemServices::SETTINGS[$section] as $key => $field) {
            $values[$key] = match (true) {
                $key === 'worker_processes' => trim($this->settings[$key]),
                ($field[5] ?? null) === 'switch' => (bool) $this->settings[$key],
                // 在其自己的页面上更改；按原样回传。
                ($field[5] ?? null) === 'link' => $this->current[$key] ?? [],
                default => (int) $this->settings[$key],
            };
        }
        $before = $this->current;
        if ($values == array_intersect_key($before, $values)) {
            $this->dispatch('toast', message: __('No changes.'));

            return;
        }
        $result = $services->applySettings($this->unit, $section, $values);
        if (is_string($result)) {
            $this->settingsError = __('The settings could not be applied; the service is running with its previous settings: :result', ['result' => $result]);

            return;
        }
        $this->settingsError = null;
        // 手动设置的值不会被优化功能改动。
        foreach (Optimization::fields($this->unit) as $key => $field) {
            if (array_key_exists($field, $values) && $values[$field] != ($before[$field] ?? null)) {
                app(TuningSettings::class)->lock($this->unit, $key, auth()->user());
            }
        }
        $this->useSettings($result);
        $this->dispatch('toast',
            message: __(':name is running with the new settings.', ['name' => __($service['name'] ?? $this->unit)]),
            source: $this->getId(),
            undo: ['method' => 'undoSettings', 'args' => [$before]],
        );
    }

    /**
     * @param  array<string, mixed>  $before
     */
    public function undoSettings(array $before, SystemServices $services): void
    {
        $section = $services->find($this->unit)['settings'] ?? null;
        if ($section === null || ! isset(SystemServices::SETTINGS[$section])) {
            return;
        }
        $result = $services->applySettings($this->unit, $section, array_intersect_key($before, SystemServices::SETTINGS[$section]));
        if (is_string($result)) {
            $this->settingsError = __('The previous settings could not be restored: :result', ['result' => $result]);

            return;
        }
        $this->useSettings($result);
        $this->dispatch('toast', message: __('The previous settings were restored.'));
    }

    public function lockTuning(string $key, TuningSettings $settings): void
    {
        if (isset(Optimization::fields($this->unit)[$key])) {
            $settings->lock($this->unit, $key, auth()->user());
            $this->dispatch('toast', message: __('Setting locked; optimization will make no suggestions for it.'));
        }
    }

    public function unlockTuning(string $key, TuningSettings $settings): void
    {
        $settings->unlock($this->unit, $key);
        $this->dispatch('toast', message: __('Setting handed back to optimization.'));
    }

    public function undoTuning(int $id, Tuner $tuner, SystemServices $services): void
    {
        $error = $tuner->undo(TuningChange::where('unit', $this->unit)->findOrFail($id));
        if ($error !== null) {
            $this->settingsError = $error;

            return;
        }
        $this->loadSettings($services, (string) ($services->find($this->unit)['settings'] ?? 'database'));
        $this->dispatch('toast', message: __('Previous value restored.'));
    }

    /**
     * 每个可优化设置最后一次由谁设置：一个锁定，或来自
     * 仍可撤销的建议的更改。
     *
     * @return array<string, array{locked?: array{0: string, 1: string}, change?: TuningChange}>
     */
    private function tuningNotes(?array $service): array
    {
        $fields = Optimization::fields($this->unit);
        if (empty($service['settings']) || $fields === []) {
            return [];
        }
        $locked = app(TuningSettings::class)->locked($this->unit);
        $tuner = app(Tuner::class);
        $out = [];
        foreach ($fields as $key => $field) {
            if (isset($locked[$key])) {
                $out[$field] = ['key' => $key, 'locked' => $locked[$key]];

                continue;
            }
            $change = TuningChange::where('unit', $this->unit)->where('key', $key)->whereIn('status', TuningChange::IN_FORCE)->latest('applied_at')->first();
            $out[$field] = ['key' => $key, 'change' => $change && $tuner->canUndo($change) ? $change : null];
        }

        return $out;
    }

    public function render(SystemServices $services): View
    {
        $error = null;
        $service = $services->find($this->unit, $error);
        $logs = null;
        if ($service !== null && $this->tab === 'log') {
            $logs = $services->logs($this->unit, $this->lines);
        }

        return view('livewire.services.show', [
            'service' => $service,
            'agentError' => $service === null ? ($error ? __('The server agent returned an error: :error', ['error' => $error]) : __('The server agent cannot be reached. Check it on the server with "systemctl status cpx-agent".')) : null,
            'logs' => $logs,
            'affects' => $services->affects($this->unit),
            'fields' => SystemServices::SETTINGS[$service['settings'] ?? ''] ?? [],
            'tabs' => match (true) {
                Optimization::supports($this->unit) && ! empty($service['settings']) => ['recs' => __('Suggestions'), 'settings' => __('Settings'), 'log' => __('Log')],
                Optimization::supports($this->unit) => ['recs' => __('Suggestions'), 'log' => __('Log')],
                empty($service['settings']) => [],
                default => ['log' => __('Log'), 'settings' => __('Settings')],
            },
            'tuningCount' => $this->tab !== 'recs' && Optimization::supports($this->unit) ? app(Optimization::class)->count($this->unit) : null,
            'tuningNotes' => $this->tab === 'settings' ? $this->tuningNotes($service) : [],
            'confirm' => $this->confirming && $service ? $services->confirmation($service, $this->confirming) : null,
        ])->title(__(':name · Services · Cpx', ['name' => __($service['name'] ?? $this->unit)]));
    }

    private function loadSettings(SystemServices $services, string $section): void
    {
        $values = $services->settings($this->unit, $section);
        if (is_string($values)) {
            $this->settingsError = $values;

            return;
        }
        $this->useSettings($values);
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function useSettings(array $values): void
    {
        $this->current = $values;
        $this->settings = array_map(fn ($v) => match (true) {
            is_bool($v) => $v,
            is_array($v) => implode("\n", $v),
            default => (string) $v,
        }, $values);
    }

    private function run(string $action, SystemServices $services, bool $offerUndo = true): void
    {
        $result = $services->act($this->unit, $action);
        if (is_string($result)) {
            $this->refused = $result;

            return;
        }
        $name = $result['name'] ?? $this->unit;
        $message = match ($action) {
            'start' => __(':name started.', ['name' => $name]),
            'stop' => __(':name stopped.', ['name' => $name]),
            'reload' => __(':name reloaded its settings.', ['name' => $name]),
            'enable' => __(':name will start when the server boots.', ['name' => $name]),
            'disable' => __(':name will not start when the server boots.', ['name' => $name]),
            default => __(':name restarted.', ['name' => $name]),
        };
        if (in_array($action, ['start', 'restart'], true) && ($result['state'] ?? '') !== 'active') {
            $this->refused = __(':name is not running; the details are in the log below.', ['name' => $name]);
        }
        $undo = $offerUndo ? ['start' => 'stop', 'stop' => 'start', 'enable' => 'disable', 'disable' => 'enable'][$action] ?? null : null;
        $this->dispatch('toast',
            message: $message,
            source: $this->getId(),
            undo: $undo ? ['method' => 'undo', 'args' => [$undo]] : null,
        );
    }
}
