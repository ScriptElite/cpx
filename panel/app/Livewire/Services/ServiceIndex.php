<?php

namespace App\Livewire\Services;

use App\Jobs\ApplySitePhp;
use App\Livewire\Components\ShowsComponentOperations;
use App\Models\ComponentOperation;
use App\Models\Setting;
use App\Models\Site;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Services\Agent\AgentUnavailableException;
use App\Services\Components\Components;
use App\Services\Php\PhpVersions;
use App\Services\System\SystemServices;
use App\Services\Tuning\Optimization;
use Carbon\CarbonInterface;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * 服务（仅限管理员）：服务器的系统服务及其状态、
 * 运行时长和资源使用情况，可从列表中启动、停止和重启
 * （会中断站点的停止或重启会先询问）；以及
 * PHP 版本，像在“软件”中那样安装和移除，还有
 * 新站点的默认版本，以及客户站点禁止运行的函数。
 */
#[Layout('components.layouts.app')]
#[Title('Services · Cpx')]
class ServiceIndex extends Component
{
    use ShowsComponentOperations;

    public const TABS = ['services' => 'Services', 'php' => 'PHP versions', 'optimization' => 'Optimization'];

    #[Url(except: 'services')]
    public string $tab = 'services';

    /** @var array{unit?: string, id?: string, action: string}|null 等待确认的操作 */
    public ?array $confirming = null;

    /** 上次操作无法完成的原因。 */
    public ?string $refused = null;

    public string $defaultVersion = '';

    public string $disabledFunctions = '';

    public function mount(PhpVersions $php): void
    {
        if (! array_key_exists($this->tab, self::TABS)) {
            $this->tab = 'services';
        }
        $this->defaultVersion = (string) $php->default();
        $this->disabledFunctions = implode(', ', $php->disabledFunctions());
        $this->operationId = ComponentOperation::running()->where('component', 'like', 'php%')->latest('id')->value('id');
    }

    /**
     * 列表中的服务操作：当它会中断客户正在使用的内容时，
     * 会先询问。
     */
    public function act(string $unit, string $action, SystemServices $services): void
    {
        $this->refused = null;
        if (! in_array($action, ['start', 'stop', 'restart'], true)) {
            return;
        }
        if ($action === 'stop' || ($action === 'restart' && $services->affects($unit) !== null)) {
            $this->confirming = ['unit' => $unit, 'action' => $action];

            return;
        }
        $this->run($unit, $action, $services);
    }

    public function confirm(SystemServices $services, Components $components): void
    {
        $ask = $this->confirming;
        $this->confirming = null;
        if ($ask === null) {
            return;
        }
        if (isset($ask['id'])) {
            $result = $components->start($ask['id'], $ask['action'], auth()->user());
            if (is_string($result)) {
                $this->refused = $result;

                return;
            }
            $this->operationId = $result->id;

            return;
        }
        $this->run($ask['unit'], $ask['action'], $services);
    }

    public function undo(string $unit, string $action, SystemServices $services): void
    {
        if (in_array($action, ['start', 'stop'], true)) {
            $this->run($unit, $action, $services, false);
        }
    }

    /**
     * 打开安装、更新或移除某个 PHP 版本的
     * 确认对话框。
     */
    public function askPhp(string $id, string $action, Components $components): void
    {
        if (! preg_match('/^php\d\.\d$/', $id) || ! in_array($action, ['install', 'update', 'remove'], true) || ! $components->operable($id)) {
            return;
        }
        $this->refused = null;
        $this->confirming = ['id' => $id, 'action' => $action];
    }

    /**
     * 刷新软件包列表，以便表格显示哪些 PHP 版本
     * 有更新的补丁版本。
     */
    public function check(AgentClient $agent): void
    {
        $this->refused = null;
        try {
            $agent->call('component.check', [], 300);
        } catch (AgentException $e) {
            $this->refused = $e instanceof AgentUnavailableException ? __('The server agent cannot be reached.') : __('Updates could not be checked: :reason', ['reason' => $e->reason]);

            return;
        }
        $this->dispatch('toast', message: __('Package lists refreshed.'));
    }

    public function saveDefaults(PhpVersions $php): void
    {
        $this->resetErrorBag();
        $installed = $php->installed() ?? [];
        $functions = array_values(array_unique(array_filter(array_map('trim', preg_split('/[\s,]+/', strtolower($this->disabledFunctions)) ?: []))));
        $this->validate([
            'defaultVersion' => ['required', Rule::in($installed)],
        ], [], ['defaultVersion' => __('default PHP version')]);
        foreach ($functions as $f) {
            if (! preg_match('/^[a-z_][a-z0-9_]{0,63}$/', $f)) {
                $this->addError('disabledFunctions', __('":f" is not a PHP function name.', ['f' => $f]));

                return;
            }
        }
        if (count($functions) > 100) {
            $this->addError('disabledFunctions', __('At most 100 functions can be disabled.'));

            return;
        }
        $before = [$php->default(), $php->disabledFunctions()];
        Setting::put('php.default_version', $this->defaultVersion);
        $changed = $functions !== $before[1];
        Setting::put('php.disabled_functions', $functions);
        $this->disabledFunctions = implode(', ', $functions);
        if ($changed) {
            ApplySitePhp::forCustomers();
        }
        $this->dispatch('toast',
            message: __('New sites will open with PHP :version.', ['version' => $this->defaultVersion]).($changed ? ' '.__('Updating the disabled functions of customer sites.') : ''),
            source: $this->getId(),
            undo: ['method' => 'undoDefaults', 'args' => [(string) $before[0], $before[1]]],
        );
    }

    /**
     * @param  list<string>  $functions
     */
    public function undoDefaults(string $version, array $functions, PhpVersions $php): void
    {
        if (in_array($version, $php->installed() ?? [], true)) {
            Setting::put('php.default_version', $version);
            $this->defaultVersion = $version;
        }
        $functions = array_values(array_filter($functions, fn ($f) => is_string($f) && preg_match('/^[a-z_][a-z0-9_]{0,63}$/', $f)));
        if ($functions !== $php->disabledFunctions()) {
            Setting::put('php.disabled_functions', $functions);
            ApplySitePhp::forCustomers();
        }
        $this->disabledFunctions = implode(', ', $functions);
        $this->dispatch('toast', message: __('The previous settings were restored.'));
    }

    public function render(SystemServices $services, PhpVersions $php, Components $components): View
    {
        $error = null;
        $groups = [];
        $phpRows = [];
        if ($this->tab === 'services') {
            $list = $services->list($error);
            $groups = $list === null ? null : $services->grouped($list);
        } elseif ($this->tab === 'php') {
            $phpRows = $php->rows($error);
        }
        $failed = ($this->tab === 'services' ? $groups : $phpRows) === null;
        $tuningCount = 0;
        $optimization = app(Optimization::class);
        foreach ($this->tab === 'optimization' ? [] : $optimization->servers() as $server) {
            $tuningCount += $optimization->count($server['unit']);
        }
        $operation = $this->operationId ? ComponentOperation::find($this->operationId) : null;
        $blocker = $components->blocker();
        $distribution = 'Ubuntu';
        $release = @file_get_contents('/etc/os-release');
        if ($release !== false && preg_match('/^ID="?([^"\n]+)"?$/m', $release, $m)) {
            $distribution = strtolower($m[1]) === 'debian' ? 'Debian' : 'Ubuntu';
        }

        return view('livewire.services.index', [
            'groups' => $groups ?? [],
            'phpRows' => $phpRows ?? [],
            'agentError' => $failed ? ($error ? __('The server agent returned an error: :error', ['error' => $error]) : __('The server agent cannot be reached. Check it on the server with "systemctl status cpx-agent".')) : null,
            'busy' => $blocker !== null,
            'blocker' => $blocker,
            'checkedAt' => $php->checkedAt(),
            'distribution' => $distribution,
            'operation' => $operation,
            'operationName' => $operation ? $components->operationName($operation) : null,
            'confirm' => $this->confirming ? $this->confirmText($services, $components) : null,
            'installed' => array_values(array_map(fn ($r) => $r['number'], array_filter($phpRows ?? [], fn ($r) => $r['installed']))),
            'tuningCount' => $tuningCount,
        ]);
    }

    /**
     * 服务处于当前状态多长时间，例如 "3 days 4 hours"。
     */
    public static function uptime(?string $since): string
    {
        if ($since === null) {
            return '—';
        }

        return Carbon::parse($since)->diffForHumans(null, CarbonInterface::DIFF_ABSOLUTE, false, 2);
    }

    private function run(string $unit, string $action, SystemServices $services, bool $offerUndo = true): void
    {
        $result = $services->act($unit, $action);
        if (is_string($result)) {
            $this->refused = $result;

            return;
        }
        $name = $result['name'] ?? $unit;
        $message = match ($action) {
            'start' => __(':name started.', ['name' => $name]),
            'stop' => __(':name stopped.', ['name' => $name]),
            default => __(':name restarted.', ['name' => $name]),
        };
        if (in_array($action, ['start', 'restart'], true) && ($result['state'] ?? '') !== 'active') {
            $this->refused = __(':name is not running; see its log for details.', ['name' => $name]);
        }
        $undo = $offerUndo ? ['start' => 'stop', 'stop' => 'start'][$action] ?? null : null;
        $this->dispatch('toast',
            message: $message,
            source: $this->getId(),
            undo: $undo ? ['method' => 'undo', 'args' => [$unit, $undo]] : null,
        );
    }

    /**
     * 确认对话框的标题、正文和按钮。
     *
     * @return array{title: string, text: string, button: string, danger: bool, candidate?: array{version: ?string, source: ?string}|null}
     */
    private function confirmText(SystemServices $services, Components $components): array
    {
        $ask = $this->confirming;
        if (isset($ask['id'])) {
            $name = $components->name($ask['id']);
            $version = substr($ask['id'], 3);
            $sites = Site::where('php_version', $version)->count();

            return match ($ask['action']) {
                'install' => ['title' => __('Install :name?', ['name' => $name]), 'text' => __('PHP-FPM, the command line and common extensions are installed; versions not in Ubuntu come from the ondrej/php repository. Cpx\'s php.ini defaults are written. If a step fails, what was done is undone.'), 'button' => __('Install'), 'danger' => false, 'candidate' => $components->candidate($ask['id'])],
                'update' => ['title' => __('Update :name?', ['name' => $name]), 'text' => $sites ? __('The new version is installed and PHP-FPM restarts; :sites site using this version may not answer for a few seconds.|The new version is installed and PHP-FPM restarts; :sites sites using this version may not answer for a few seconds.', ['sites' => $sites]) : __('The new version is installed and PHP-FPM restarts.'), 'button' => __('Update'), 'danger' => false],
                default => ['title' => __('Uninstall :name?', ['name' => $name]), 'text' => __('The packages are removed; the configuration is first backed up under /var/lib/cpx/backups/components.'), 'button' => __('Remove'), 'danger' => true],
            };
        }

        return $services->confirmation($services->find($ask['unit']) ?? ['unit' => $ask['unit']], $ask['action']);
    }
}
