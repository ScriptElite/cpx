<?php

namespace App\Livewire\Components;

use App\Jobs\SetupMailServer;
use App\Models\ComponentOperation;
use App\Models\Database;
use App\Models\Setting;
use App\Models\Site;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Services\Agent\AgentUnavailableException;
use App\Services\Components\Components;
use App\Services\Components\SystemPackages;
use App\Services\Databases\DatabaseServers;
use App\Services\Mail\MailSettings;
use Illuminate\Contracts\View\View;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * 软件（仅限管理员）：安装、更新和移除 Web 服务器、PHP 版本、
 * 数据库服务器及其他软件，操作前先确认，并在运行时显示代理的各个步骤。
 * 安装失败会由代理回滚；正在使用的组件无法移除，
 * 页面会说明它在被谁使用。数据库服务器可以升级到 Cpx 允许的
 * 下一个主版本；旧版本会保留一周，并可在此处移除。
 *
 * Ubuntu 更新列出 Ubuntu 自身有更新的软件包：完整管理员
 * 可升级全部或选定的少数几个，开启或关闭自动安全更新，
 * 并在升级要求时重启服务器。
 */
#[Layout('components.layouts.app')]
#[Title('Software · Cpx')]
class ComponentIndex extends Component
{
    use ShowsComponentOperations;

    #[Url(except: 'web')]
    public string $tab = 'web';

    /** @var array{id: string, action: string, to?: ?string}|null 请求确认的操作 */
    public ?array $confirming = null;

    /** 数据库服务器要安装的主版本（确认时的选择）。 */
    public ?string $installVersion = null;

    public string $defaultStack = Site::NGINX;

    public bool $configuring = false;

    public string $modsecMode = 'detect';

    public int $modsecParanoia = 1;

    public ?string $agentError = null;

    /** 上一次操作无法完成的原因。 */
    public ?string $refused = null;

    /** @var list<string> 在 Ubuntu 更新标签页中勾选的 Ubuntu 软件包 */
    public array $selected = [];

    /** all 或 security：表格显示哪些 Ubuntu 更新。 */
    public string $packageFilter = 'all';

    public function mount(Components $components): void
    {
        if (! array_key_exists($this->tab, Components::TABS)) {
            $this->tab = 'web';
        }
        $this->defaultStack = $components->defaultStack();
        // 在安装进行期间回到页面：显示其进度。
        $this->operationId = ComponentOperation::running()->latest('id')->value('id');
    }

    /**
     * 打开安装、更新、移除、升级或删除旧版本的确认。
     */
    public function ask(string $id, string $action, Components $components): void
    {
        if ((! $components->operable($id) && ! array_key_exists($id, MailSettings::WEBMAIL_APPS)) || ! in_array($action, ['install', 'update', 'remove', 'upgrade', 'remove-old'], true)) {
            return;
        }
        $this->confirming = ['id' => $id, 'action' => $action];
        if ($action === 'upgrade') {
            // 确认的版本就是升级到的版本，即便期间出现了
            // 更新的版本。
            $this->confirming['to'] = $components->statuses()[$id]['upgrade']['to'] ?? null;
        }
        $choices = $action === 'install' ? ($components->candidate($id)['choices'] ?? []) : [];
        $this->installVersion = collect($choices)->firstWhere('default', true)['major'] ?? ($choices[0]['major'] ?? null);
    }

    /**
     * 打开升级 Ubuntu 软件包的确认：全部更新
     * （all）、勾选的（selected）或某一个（$name）。
     */
    public function askPackages(string $scope, ?string $name = null): void
    {
        $packages = match ($scope) {
            'one' => $name !== null ? [$name] : [],
            'selected' => array_values(array_filter($this->selected, 'is_string')),
            default => null,
        };
        if ($packages === []) {
            return;
        }
        $this->confirming = ['id' => SystemPackages::COMPONENT, 'action' => SystemPackages::ACTION, 'packages' => $packages];
    }

    public function askReboot(): void
    {
        $this->confirming = ['id' => SystemPackages::COMPONENT, 'action' => 'reboot'];
    }

    public function confirm(Components $components, MailSettings $mail, SystemPackages $packages, AgentClient $agent): void
    {
        $ask = $this->confirming;
        $this->confirming = null;
        $this->refused = null;
        if ($ask === null) {
            return;
        }
        if ($ask['id'] === SystemPackages::COMPONENT) {
            $ask['action'] === 'reboot' ? $this->reboot($agent, $packages) : $this->upgradePackages($ask['packages'] ?? null, $packages);

            return;
        }
        if (array_key_exists($ask['id'], MailSettings::WEBMAIL_APPS)) {
            $this->webmail($ask['id'], $ask['action'], $mail);

            return;
        }
        $version = match ($ask['action']) {
            'install' => $this->installVersion,
            'upgrade' => $ask['to'] ?? null,
            default => null,
        };
        $result = $components->start($ask['id'], $ask['action'], auth()->user(), $version);
        if (is_string($result)) {
            $this->refused = $result;

            return;
        }
        $this->operationId = $result->id;
    }

    /**
     * 刷新软件包列表以显示哪些更新可用。
     */
    public function check(AgentClient $agent, MailSettings $mail, SystemPackages $packages): void
    {
        $this->refused = null;
        try {
            $agent->call('component.check', [], 300);
            $packages->forget();
            $mail->checkWebmailUpdate($agent);
        } catch (AgentException $e) {
            $this->refused = $e instanceof AgentUnavailableException ? __('The server agent cannot be reached.') : __('Updates could not be checked: :reason', ['reason' => $e->reason]);

            return;
        }
        $this->dispatch('toast', message: __('Package lists refreshed.'));
    }

    /**
     * 勾选所有可单独选择的 Ubuntu 更新，或全部取消。
     */
    public function selectAllPackages(bool $all, SystemPackages $packages): void
    {
        $this->selected = $all ? collect($packages->rows())->where('selectable', true)->when($this->packageFilter === 'security', fn ($c) => $c->where('security', true))->pluck('name')->all() : [];
    }

    /**
     * 开启或关闭 Ubuntu 的自动安全更新（撤销会恢复原状）。
     */
    public function setAutoUpdates(bool $on, AgentClient $agent, SystemPackages $packages): void
    {
        $this->refused = null;
        if (! auth()->user()?->isFullAdmin()) {
            $this->refused = __('Only full administrators can change automatic updates.');

            return;
        }
        try {
            $agent->call('packages.auto', ['enabled' => $on], 300);
        } catch (AgentException $e) {
            $this->refused = $e instanceof AgentUnavailableException ? __('The server agent cannot be reached.') : __('Automatic updates could not be changed: :reason', ['reason' => $e->reason]);

            return;
        }
        $packages->forget();
        $this->dispatch('toast',
            message: $on ? __('Security updates will be installed automatically every day.') : __('Security updates will no longer be installed automatically.'),
            source: $this->getId(),
            undo: ['method' => 'setAutoUpdates', 'args' => [! $on]],
        );
    }

    /**
     * 停止从此页面启动的重启（提示中的撤销）。
     */
    public function abortReboot(AgentClient $agent, SystemPackages $packages): void
    {
        $this->refused = null;
        if (! auth()->user()?->isFullAdmin()) {
            return;
        }
        try {
            $agent->call('system.reboot', ['cancel' => true], 30);
        } catch (AgentException $e) {
            $this->refused = $e instanceof AgentUnavailableException ? __('The server agent cannot be reached.') : __('The restart could not be stopped: :reason', ['reason' => $e->reason]);

            return;
        }
        $packages->forget();
        $this->dispatch('toast', message: __('The server restart was cancelled.'));
    }

    public function saveDefault(Components $components): void
    {
        $this->validate(['defaultStack' => ['required', Rule::in(array_keys(Site::STACKS))]]);
        if ($this->defaultStack === Site::APACHE && ! $components->isInstalled('apache')) {
            $this->addError('defaultStack', __('Install Apache first.'));

            return;
        }
        $previous = $components->defaultStack();
        Setting::put('web.default_stack', $this->defaultStack);
        $this->dispatch('toast',
            message: __('New sites will open with :stacks.', ['stacks' => Site::STACKS[$this->defaultStack]]),
            source: $this->getId(),
            undo: ['method' => 'undoDefault', 'args' => [$previous]],
        );
    }

    public function undoDefault(string $previous): void
    {
        if (array_key_exists($previous, Site::STACKS)) {
            Setting::put('web.default_stack', $previous);
            $this->defaultStack = $previous;
        }
    }

    public function openSettings(Components $components): void
    {
        $settings = $components->statuses()['modsecurity']['settings'] ?? [];
        $this->modsecMode = $settings['mode'] ?? 'detect';
        $this->modsecParanoia = (int) ($settings['paranoia'] ?? 1);
        $this->resetValidation();
        $this->configuring = true;
    }

    public function saveSettings(AgentClient $agent, Components $components): void
    {
        $this->validate([
            'modsecMode' => ['required', Rule::in(['detect', 'block'])],
            'modsecParanoia' => ['required', 'integer', 'between:1,4'],
        ]);
        $previous = $components->statuses()['modsecurity']['settings'] ?? ['mode' => 'detect', 'paranoia' => 1];
        if (! $this->configureModsec($agent, $this->modsecMode, $this->modsecParanoia)) {
            return;
        }
        $this->configuring = false;
        $this->dispatch('toast',
            message: $this->modsecMode === 'block' ? __('ModSecurity will block attacks.') : __('ModSecurity will only log.'),
            source: $this->getId(),
            undo: ['method' => 'undoSettings', 'args' => [$previous['mode'] ?? 'detect', (int) ($previous['paranoia'] ?? 1)]],
        );
    }

    public function undoSettings(string $mode, int $paranoia, AgentClient $agent): void
    {
        if (in_array($mode, ['detect', 'block'], true) && $paranoia >= 1 && $paranoia <= 4) {
            $this->configureModsec($agent, $mode, $paranoia);
        }
    }

    public function render(Components $components, DatabaseServers $databases, SystemPackages $packages): View
    {
        $error = null;
        $groups = $components->rows($this->tab, $error);
        $system = null;
        if ($this->tab === 'packages' && $groups !== null) {
            $packageError = null;
            $list = $packages->list($packageError);
            $rows = $list === null ? [] : $packages->rows();
            $this->selected = array_values(array_intersect($this->selected, array_column(array_filter($rows, fn ($r) => $r['selectable']), 'name')));
            $system = [
                'error' => $list === null ? ($packageError ? __('The package list could not be read: :error', ['error' => $packageError]) : __('The server agent cannot be reached.')) : null,
                'rows' => $this->packageFilter === 'security' ? array_values(array_filter($rows, fn ($r) => $r['security'])) : $rows,
                'counts' => [
                    'all' => count($rows),
                    'security' => count(array_filter($rows, fn ($r) => $r['security'])),
                    'upgradable' => count(array_filter($rows, fn ($r) => $r['selectable'] && ! $r['kept_back'])),
                    'new' => count(array_filter($rows, fn ($r) => $r['new'])),
                ],
                'reboot' => $list['reboot'] ?? ['required' => false],
                'auto' => $list['auto'] ?? null,
                'checked_at' => $list['checked_at'] ?? null,
                'can' => (bool) auth()->user()?->isFullAdmin(),
            ];
        }
        $this->agentError = $groups === null ? ($error ? __('The server agent returned an error: :error', ['error' => $error]) : __('The server agent cannot be reached. Check it on the server with "systemctl status cpx-agent".')) : null;
        $operation = $this->operationId ? ComponentOperation::find($this->operationId) : null;
        $blocker = $components->blocker();
        $manager = null;
        if ($this->tab === 'databases' && $groups !== null) {
            $manager = $databases->status()['manager'] ?? null;
        }

        return view('livewire.components.index', [
            'groups' => $groups ?? [],
            'operation' => $operation,
            'operationName' => $operation ? $components->operationName($operation) : null,
            'blocker' => $blocker,
            'busy' => $blocker !== null || collect($groups ?? [])->flatten(1)->contains(fn ($r) => $r['busy'] !== null),
            'checkedAt' => $system['checked_at'] ?? $components->checkedAt(),
            'system' => $system,
            'apacheInstalled' => $components->isInstalled('apache'),
            'manager' => $manager,
            'managerPort' => $databases->managerPort(),
            'confirm' => $this->confirming ? $this->confirmText($components, $this->confirming['id'], $this->confirming['action']) : null,
        ]);
    }

    /**
     * 升级确认：会发生什么、客户需要等待多久以及保留哪些内容。
     *
     * @param  array<string, mixed>  $row
     * @return array{title: string, text: string, button: string, danger: bool, upgrade: array<string, mixed>}
     */
    private function upgradeText(string $id, array $row): array
    {
        $upgrade = $row['upgrade'] ?? ['from' => '', 'to' => '', 'name' => ''];
        $server = $id === 'postgresql' ? DatabaseServers::POSTGRESQL : DatabaseServers::MYSQL;
        $databases = Database::where('server', $server)->count();

        return [
            'title' => __('Upgrade to :name?', ['name' => $upgrade['name']]),
            'text' => __('Cpx first checks there is enough free disk, puts the server into maintenance mode and writes a full dump of every database to the backup folder. Then it installs the new version, moves the data and compares every database, user and table row count with what it was before. If a step fails the old version is put back and no data is lost.'),
            'button' => __('Upgrade'),
            'danger' => false,
            'upgrade' => [
                'from' => Components::releaseName($id, $upgrade['from']),
                'to' => $upgrade['name'],
                'databases' => $databases,
                'downtime' => $id === 'postgresql'
                    ? __('Sites cannot reach their databases during the upgrade. How long depends on the data: usually a few minutes for a few GB.')
                    : __('Databases are read-only while they are dumped and unreachable while the new version is installed. How long depends on the data: usually a few minutes for a few GB.'),
                'kept' => ($id === 'postgresql'
                    ? __('The old cluster is kept, stopped, for 7 days and then deleted by itself; you can remove it earlier on this page.')
                    : __('The copy of the old data directory and the old packages are kept for 7 days and then deleted by themselves; you can remove them earlier on this page.'))
                    .' '.__('The dump taken before the upgrade is kept for 30 days.'),
            ],
        ];
    }

    private function configureModsec(AgentClient $agent, string $mode, int $paranoia): bool
    {
        try {
            $agent->call('component.configure', ['id' => 'modsecurity', 'settings' => ['modsecurity_mode' => $mode, 'modsecurity_paranoia' => $paranoia]], config('cpx.agent.job_timeout'));
        } catch (AgentException $e) {
            $this->addError('modsecMode', $e instanceof AgentUnavailableException ? __('The server agent cannot be reached.') : __('The settings could not be applied; the previous settings were kept: :reason', ['reason' => $e->reason]));

            return false;
        }

        return true;
    }

    /**
     * 提供 Webmail 应用（install）、关闭 Webmail（remove），或将
     * SnappyMail 更新到代理的版本（update）；之后会重新设置邮件服务器。
     */
    private function webmail(string $id, string $action, MailSettings $mail): void
    {
        if (! $mail->isSetUp() || ($mail->server()['state'] ?? null) === 'installing' || ! in_array($action, ['install', 'update', 'remove'], true)) {
            return;
        }
        if ($action === 'install') {
            $mail->save(['webmail' => true, 'webmail_app' => $id]);
        } elseif ($action === 'remove') {
            if ($mail->servedWebmailApp() !== $id) {
                return;
            }
            $mail->save(['webmail' => false]);
        }
        $mail->saveServer(['state' => 'installing', 'error' => null]);
        SetupMailServer::dispatch();
        $name = MailSettings::WEBMAIL_APPS[$id];
        $this->dispatch('toast', message: match ($action) {
            'install' => __('Turning on :name.', ['name' => $name]),
            'update' => __(':name is being updated.', ['name' => $name]),
            default => __('Turning :name off.', ['name' => $name]),
        });
    }

    /**
     * 确认框的标题、文本和按钮。
     *
     * @return array{title: string, text: string, button: string, danger: bool, candidate?: array{version: ?string, source: ?string}|null}
     */
    private function confirmText(Components $components, string $id, string $action): array
    {
        if ($id === SystemPackages::COMPONENT) {
            return $this->systemConfirmText($action, $this->confirming['packages'] ?? null, app(SystemPackages::class));
        }
        $name = $components->name($id);
        $row = collect($components->rows($components->meta($id)[2]) ?? [])->flatten(1)->firstWhere('id', $id) ?? [];
        $version = $row['latest'] ?? $row['version'] ?? null;

        return match ($action) {
            'upgrade' => $this->upgradeText($id, $row),
            'remove-old' => [
                'title' => __('Delete :name?', ['name' => $row['kept']['name'] ?? $name]),
                'text' => ($id === 'postgresql'
                    ? __('The stopped old cluster left by the upgrade is deleted. The panel\'s own PostgreSQL and the packages it uses are not affected.')
                    : __('The copy of the old data directory and the saved old packages left by the upgrade are deleted.'))
                    .' '.__('After this there is no way back to the old version. The dump taken before the upgrade is kept for 30 days after the upgrade.'),
                'button' => __('Remove old version'),
                'danger' => true,
            ],
            'install' => [
                'title' => __('Install :name?', ['name' => $name]),
                'text' => match (true) {
                    $id === 'roundcube' || $id === 'snappymail' => $this->webmailInstallText($id, $components),
                    $id === 'clamav' => __('Cpx Agent installs the packages from the Ubuntu repositories (it uses about 1 GB of memory), downloads the virus signatures and connects them to mail scanning. Sites keep running meanwhile.'),
                    str_starts_with($id, 'node') => __('Cpx Agent downloads Node.js from nodejs.org and checks its signature. Sites keep running meanwhile.'),
                    $id === 'composer' => __('Cpx Agent downloads Composer from getcomposer.org and checks its signature.'),
                    default => __('Cpx Agent installs the packages, writes their settings, then starts and tests the service. If a step fails, what was done is undone. Sites keep running meanwhile.'),
                },
                'button' => __('Install'),
                'danger' => false,
                'candidate' => $components->candidate($id),
            ],
            'update' => [
                'title' => __('Update :name?', ['name' => $name]),
                'text' => $id === 'snappymail'
                    ? __('Cpx Agent downloads SnappyMail :version from GitHub, checks its signature and serves it at the webmail address. Contacts and settings are kept; if a step fails, the previous version keeps running.', ['version' => $version ?? ''])
                    : __('Version :version is installed and the service restarts; there may be a few seconds of downtime. If the new version does not work, the settings are rolled back.', ['version' => ($version ? " ({$version})" : '')]),
                'button' => __('Update'),
                'danger' => false,
            ],
            default => [
                'title' => __('Uninstall :name?', ['name' => $name]),
                'text' => match (true) {
                    $id === 'roundcube' || $id === 'snappymail' => __('Users cannot reach their mail from the browser; mail apps keep working.'),
                    $id === 'modsecurity' => __('Sites run without the firewall.'),
                    $id === 'fail2ban' => __('Brute-force attacks are not blocked automatically. Live Monitor blocks keep working.'),
                    $id === 'clamav' => __('Mail virus scanning turns off.'),
                    in_array($id, ['mysql', 'mariadb'], true) => __('The packages are removed; the data folder is not deleted but moved to the backup folder.'),
                    $id === 'postgresql' => __('The customer cluster is stopped and deleted. The panel\'s own PostgreSQL is not affected.'),
                    default => __('Nothing uses this component.'),
                }.' '.__('Before removal its configuration is backed up under /var/lib/cpx/backups/components.'),
                'button' => __('Remove'),
                'danger' => true,
            ],
        };
    }

    /**
     * 开始升级 Ubuntu 软件包；进度窗口会显示它。
     *
     * @param  list<string>|null  $names
     */
    private function upgradePackages(?array $names, SystemPackages $packages): void
    {
        $result = $packages->start($names, auth()->user());
        if (is_string($result)) {
            $this->refused = $result;

            return;
        }
        $this->operationId = $result->id;
        $this->selected = [];
        $this->dispatch('toast', message: $names === null
            ? __('Updating all system packages.')
            : trans_choice('Updating :count system package: :names|Updating :count system packages: :names', count($names), ['names' => implode(', ', array_slice($names, 0, 5)).(count($names) > 5 ? '…' : '')]));
    }

    /**
     * 在一分钟后重启服务器；提示中的撤销会停止它。
     */
    private function reboot(AgentClient $agent, SystemPackages $packages): void
    {
        if (! auth()->user()?->isFullAdmin()) {
            $this->refused = __('Only full administrators can restart the server.');

            return;
        }
        try {
            $agent->call('system.reboot', [], 30);
        } catch (AgentException $e) {
            $this->refused = match (true) {
                $e instanceof AgentUnavailableException => __('The server agent cannot be reached.'),
                $e->getCode() === -32005 => __('A software operation is running. Try again when it has finished.'),
                default => __('The server could not be restarted: :reason', ['reason' => $e->reason]),
            };

            return;
        }
        $packages->forget();
        $this->dispatch('toast',
            message: __('The server will restart in 1 minute.'),
            source: $this->getId(),
            undo: ['method' => 'abortReboot', 'args' => []],
        );
    }

    /**
     * Ubuntu 软件包升级或重启的确认。
     *
     * @param  list<string>|null  $names
     * @return array{title: string, text: string, button: string, danger: bool, packages?: array<string, mixed>}
     */
    private function systemConfirmText(string $action, ?array $names, SystemPackages $packages): array
    {
        if ($action === 'reboot') {
            $reboot = $packages->list()['reboot'] ?? [];

            return [
                'title' => __('Restart the server?'),
                'text' => __('The server restarts in 1 minute. Sites, mail and the panel will be unreachable for a few minutes; services start again on their own. Within that minute you can still change your mind with Undo in the notification.'),
                'button' => __('Restart'),
                'danger' => true,
                'packages' => ['reboot' => $reboot['packages'] ?? []],
            ];
        }
        $rows = collect($packages->rows())->keyBy('name');
        $chosen = $names === null
            ? $rows->filter(fn ($r) => $r['selectable'] && ! $r['kept_back'])
            : $rows->only($names);
        $count = $names === null ? $chosen->count() : count($names);
        $components = $chosen->pluck('component_name')->filter()->unique()->values()->all();

        return [
            'title' => $names === null
                ? trans_choice('Update :count system package?|Update :count system packages?', $count)
                : ($count === 1 ? __('Update :name?', ['name' => $names[0]]) : trans_choice('Update :count system package?|Update :count system packages?', $count)),
            'text' => __('Cpx Agent installs the new versions with apt. No package is removed, configuration files changed on the server are kept and updated services restart on their own; there may be a few seconds of interruption. Updated packages cannot be rolled back.'),
            'button' => __('Update'),
            'danger' => false,
            'packages' => [
                'count' => $count,
                'security' => $chosen->where('security', true)->count(),
                'new' => $names === null ? $rows->where('new', true)->count() : 0,
                'components' => $components,
                'list' => $names ?? [],
            ],
        ];
    }

    /**
     * 开启某个 Webmail 应用会做什么，包括替换另一个应用时的情况。
     */
    private function webmailInstallText(string $id, Components $components): string
    {
        $mail = app(MailSettings::class);
        $served = $mail->servedWebmailApp();
        $text = $id === 'snappymail'
            ? __('Cpx Agent downloads SnappyMail from GitHub, checks its signature and serves it at the webmail address. The mail server is set up again.')
            : __('The mail server is set up again and the webmail address opens.');
        if ($served !== null && $served !== $id) {
            $text .= ' '.__(':other is turned off. Contacts and settings are not carried over; :other\'s stay on the server and are there again if you switch back.', ['other' => MailSettings::WEBMAIL_APPS[$served]]);
        }

        return $text;
    }
}
