<?php

namespace App\Livewire\Services;

use App\Livewire\Components\ShowsComponentOperations;
use App\Models\ComponentOperation;
use App\Models\Site;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Services\Components\Components;
use App\Services\Php\PhpVersions;
use App\Services\System\SystemServices;
use App\Services\Tuning\Optimization;
use App\Services\Tuning\PhpAdvisor;
use App\Services\Tuning\TuningSettings;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * 单个 PHP 版本（仅限管理员）：其站点起始所用的服务器级
 * php.ini 默认值，以及启用或禁用的扩展，可选扩展
 * 的安装或移除。每项更改都可以撤销。
 */
#[Layout('components.layouts.app')]
class PhpVersionShow extends Component
{
    use ShowsComponentOperations;

    public const TABS = ['settings' => 'php.ini defaults', 'extensions' => 'Extensions'];

    public string $version;

    #[Url(except: 'settings')]
    public string $tab = 'settings';

    /** @var array<string, string> 表单，按 field() 索引 */
    public array $values = [];

    /** @var array<string, string> 服务器当前的值 */
    public array $current = [];

    /** @var array<string, string> Cpx 的默认值 */
    public array $defaults = [];

    public bool $managed = true;

    /** @var list<array{name: string, enabled: bool, optional?: bool, installed: bool}> */
    public array $extensions = [];

    /** @var array{name: string, action: string}|null */
    public ?array $confirming = null;

    public ?string $agentError = null;

    public ?string $refused = null;

    public function mount(string $version, PhpVersions $php): void
    {
        $this->version = $version;
        if (! array_key_exists($this->tab, self::TABS)) {
            $this->tab = 'settings';
        }
        $installed = $php->installed();
        if ($installed !== null && ! in_array($version, $installed, true)) {
            abort(404);
        }
        $this->operationId = ComponentOperation::running()->where('component', 'php'.$version)->latest('id')->value('id');
        $this->load($php);
    }

    public function save(AgentClient $agent, PhpVersions $php): void
    {
        $this->refused = null;
        $this->resetErrorBag();
        $values = [];
        foreach (PhpVersions::INI as $key => [$label, $type]) {
            $value = trim((string) ($this->values[self::field($key)] ?? ''));
            $error = match (true) {
                $value === '' => __('Cannot be empty.'),
                $type === 'size' && ! preg_match(PhpVersions::SIZE_PATTERN, $value) => __('Enter a value like 128M, 1G or -1.'),
                in_array($type, ['seconds', 'int'], true) && ! preg_match('/^\d{1,7}$/', $value) => __('Enter a number.'),
                $type === 'onoff' && ! in_array($value, ['On', 'Off'], true) => __('Choose On or Off.'),
                $type === 'flag' && ! in_array($value, ['0', '1'], true) => __('Choose on or off.'),
                $type === 'text' && ! preg_match(PhpVersions::VALUE_PATTERN, $value) => __('Invalid character.'),
                default => null,
            };
            if ($error !== null) {
                $this->addError('values.'.self::field($key), $error);
            }
            $values[$key] = $type === 'size' ? strtoupper($value) : $value;
        }
        if ($this->getErrorBag()->isNotEmpty()) {
            return;
        }
        if (($post = PhpVersions::megabytes($values['post_max_size'])) !== null && ($upload = PhpVersions::megabytes($values['upload_max_filesize'])) !== null && $upload > $post) {
            $this->addError('values.post_max_size', __('The form submission limit cannot be smaller than the file upload limit.'));

            return;
        }
        if ($values === $this->current && $this->managed) {
            $this->dispatch('toast', message: __('No changes.'));

            return;
        }
        $before = $this->current;
        if (! $this->apply($agent, $php, $values)) {
            return;
        }
        // 手动设置的 OPcache 值不会被优化功能改动。
        foreach (PhpAdvisor::INI_KEYS as $ini => $key) {
            if (($values[$ini] ?? null) !== ($before[$ini] ?? null)) {
                app(TuningSettings::class)->lock('php'.$this->version.'-fpm', $key, auth()->user());
            }
        }
        $this->dispatch('toast',
            message: __('PHP :version is running with the new defaults.', ['version' => $this->version]),
            source: $this->getId(),
            undo: ['method' => 'undoSettings', 'args' => [$before]],
        );
    }

    /**
     * 用 Cpx 的默认值填充表单；保存后应用。
     */
    public function resetToDefaults(): void
    {
        foreach (PhpVersions::INI as $key => $_) {
            if (isset($this->defaults[$key])) {
                $this->values[self::field($key)] = $this->defaults[$key];
            }
        }
        $this->resetValidation();
    }

    /**
     * @param  array<string, string>  $before
     */
    public function undoSettings(array $before, AgentClient $agent, PhpVersions $php): void
    {
        $values = array_intersect_key(array_map('strval', $before), PhpVersions::INI);
        if ($this->apply($agent, $php, $values)) {
            $this->dispatch('toast', message: __('The previous settings were restored.'));
        }
    }

    /**
     * 启用或禁用已安装的扩展；当有站点使用此版本时，
     * 禁用它之前会先询问。
     */
    public function toggle(string $name, AgentClient $agent, PhpVersions $php): void
    {
        $ext = collect($this->extensions)->firstWhere('name', $name);
        if ($ext === null || ! $ext['installed']) {
            return;
        }
        if ($ext['enabled'] && Site::where('php_version', $this->version)->exists()) {
            $this->confirming = ['name' => $name, 'action' => 'disable'];

            return;
        }
        $this->setExtension($name, ! $ext['enabled'], $agent, $php);
    }

    /**
     * 安装或移除可选扩展之前先询问。
     */
    public function askExtension(string $name, string $action): void
    {
        $ext = collect($this->extensions)->firstWhere('name', $name);
        if ($ext === null || ! ($ext['optional'] ?? false) || ! in_array($action, ['install', 'remove'], true)) {
            return;
        }
        $this->confirming = ['name' => $name, 'action' => $action];
    }

    public function confirm(AgentClient $agent, PhpVersions $php): void
    {
        $ask = $this->confirming;
        $this->confirming = null;
        $this->refused = null;
        if ($ask === null) {
            return;
        }
        if ($ask['action'] === 'disable') {
            $this->setExtension($ask['name'], false, $agent, $php);

            return;
        }
        $result = $php->startExtension($this->version, $ask['name'], $ask['action'] === 'remove', auth()->user());
        if (is_string($result)) {
            $this->refused = $result;

            return;
        }
        $this->operationId = $result->id;
    }

    public function undoExtension(string $name, bool $enabled, AgentClient $agent, PhpVersions $php): void
    {
        $this->setExtension($name, $enabled, $agent, $php, false);
    }

    public function closeOperation(): void
    {
        $this->operationId = null;
        $this->load(app(PhpVersions::class));
    }

    public function render(Components $components, SystemServices $services): View
    {
        $operation = $this->operationId ? ComponentOperation::find($this->operationId) : null;
        $nginx = $this->tab === 'settings' ? $services->settings('nginx', 'nginx') : null;
        $bodyLimit = is_array($nginx) ? ($nginx['client_max_body_mb'] ?? null) : null;
        $post = PhpVersions::megabytes($this->current['post_max_size'] ?? null);

        return view('livewire.services.php', [
            'sites' => Site::where('php_version', $this->version)->orderBy('domain')->pluck('domain')->all(),
            'operation' => $operation,
            'operationName' => $operation ? $components->operationName($operation) : null,
            'busy' => ComponentOperation::running()->exists(),
            'bodyLimit' => $bodyLimit !== null && $post !== null && $post > $bodyLimit ? (int) $bodyLimit : null,
            'confirm' => $this->confirming ? $this->confirmText() : null,
            'tuningCount' => app(Optimization::class)->count('php'.$this->version.'-fpm'),
        ])->title(__('PHP :version · Services · Cpx', ['version' => $this->version]));
    }

    private function load(PhpVersions $php): void
    {
        try {
            $info = $php->info($this->version);
        } catch (AgentException $e) {
            $this->agentError = SystemServices::message($e);

            return;
        }
        $this->agentError = null;
        $php->remember($info);
        $this->useInfo($info);
    }

    /**
     * INI 设置对应的表单字段：Livewire 会把
     * date.timezone 中的点解析成嵌套数组。
     */
    public static function field(string $key): string
    {
        return str_replace('.', '_', $key);
    }

    /**
     * @param  array<string, mixed>  $info
     */
    private function useInfo(array $info): void
    {
        $values = (array) ($info['values'] ?? []);
        $this->current = [];
        foreach (PhpVersions::INI as $key => $_) {
            $this->current[$key] = (string) ($values[$key] ?? ($info['defaults'][$key] ?? ''));
        }
        $this->values = [];
        foreach ($this->current as $key => $value) {
            $this->values[self::field($key)] = $value;
        }
        $this->defaults = array_map('strval', (array) ($info['defaults'] ?? []));
        $this->managed = (bool) ($info['managed'] ?? false);
        $this->extensions = array_values((array) ($info['extensions'] ?? []));
    }

    /**
     * @param  array<string, string>  $values
     */
    private function apply(AgentClient $agent, PhpVersions $php, array $values): bool
    {
        try {
            $info = (array) $agent->call('php.settings.apply', ['version' => $this->version, 'values' => $values], 120);
        } catch (AgentException $e) {
            $this->refused = __('The settings could not be applied; PHP is running with its previous settings: :value', ['value' => SystemServices::message($e)]);

            return false;
        }
        $php->remember($info);
        $this->useInfo($info);

        return true;
    }

    private function setExtension(string $name, bool $enabled, AgentClient $agent, PhpVersions $php, bool $offerUndo = true): void
    {
        try {
            $info = (array) $agent->call('php.extension.set', ['version' => $this->version, 'name' => $name, 'enabled' => $enabled], 120);
        } catch (AgentException $e) {
            $this->refused = ($enabled ? __('The extension could not be turned on: ') : __('The extension could not be turned off: ')).SystemServices::message($e);

            return;
        }
        $this->useInfo($info);
        $this->dispatch('toast',
            message: $enabled ? __('Extension :name turned on for PHP :version.', ['name' => $name, 'version' => $this->version]) : __('Extension :name turned off for PHP :version.', ['name' => $name, 'version' => $this->version]),
            source: $this->getId(),
            undo: $offerUndo ? ['method' => 'undoExtension', 'args' => [$name, ! $enabled]] : null,
        );
    }

    /**
     * @return array{title: string, text: string, button: string, danger: bool}
     */
    private function confirmText(): array
    {
        $name = $this->confirming['name'];
        $sites = Site::where('php_version', $this->version)->count();

        return match ($this->confirming['action']) {
            'disable' => ['title' => __('Turn off :name?', ['name' => $name]), 'text' => __(':sites site using PHP :version will run without this extension; pages that need it may fail. PHP-FPM reloads without downtime.|:sites sites using PHP :version will run without this extension; pages that need it may fail. PHP-FPM reloads without downtime.', ['version' => $this->version, 'sites' => $sites]), 'button' => __('Turn off'), 'danger' => true],
            'install' => ['title' => __('Install :name?', ['name' => $name]), 'text' => __('The php:version-:name package is installed, the extension is turned on and PHP-FPM reloads. If a step fails, it is rolled back.', ['version' => $this->version, 'name' => $name]), 'button' => __('Install'), 'danger' => false],
            default => ['title' => __('Uninstall :name?', ['name' => $name]), 'text' => $sites ? __('The php:version-:name package is removed; :sites site using PHP :version will run without this extension.|The php:version-:name package is removed; :sites sites using PHP :version will run without this extension.', ['version' => $this->version, 'name' => $name, 'sites' => $sites]) : __('The php:version-:name package is removed.', ['version' => $this->version, 'name' => $name]), 'button' => __('Remove'), 'danger' => true],
        };
    }
}
