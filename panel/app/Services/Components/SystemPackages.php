<?php

namespace App\Services\Components;

use App\Jobs\RunComponentOperation;
use App\Models\ComponentOperation;
use App\Models\PanelUpdate;
use App\Models\User;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Services\Agent\AgentUnavailableException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Ubuntu 自带的软件包（Software → Ubuntu updates）：哪些有更新、
 * 全部升级或只升级选定的若干、Ubuntu 的自动安全更新以及新内核要求
 * 的重启。由 agent 执行 apt；升级是一个 "system" 组件的 ComponentOperation，
 * 因此与其他软件共享同一时间只运行一个的规则和进度窗口。
 *
 * 仅完整管理员可以在此做任何更改。
 */
class SystemPackages
{
    /** 升级操作所属的 ComponentOperation 组件和动作。 */
    public const COMPONENT = 'system';

    public const ACTION = 'packages';

    /** 仪表盘摘要的存放位置，位于两次 agent 调用之间。 */
    public const SUMMARY_KEY = 'cpx.packages.summary';

    /** @var array<string, mixed>|null packages.list，每个请求只取一次 */
    private ?array $list = null;

    public function __construct(
        private readonly AgentClient $agent,
        private readonly Components $components,
    ) {}

    /**
     * packages.list：有更新的软件包、重启提示和
     * 自动更新。无法连接 agent 时为 null；提供 $error 时会设置原因。
     *
     * @return array<string, mixed>|null
     */
    public function list(?string &$error = null, float $timeout = 120): ?array
    {
        if ($this->list !== null) {
            return $this->list;
        }
        try {
            $this->list = (array) $this->agent->call('packages.list', [], $timeout);
        } catch (AgentException $e) {
            $error = $e instanceof AgentUnavailableException ? null : $e->reason;

            return null;
        }
        Cache::put(self::SUMMARY_KEY, $this->summarize($this->list), now()->addMinutes(10));

        return $this->list;
    }

    /**
     * 供 Overview 使用的计数，最多每十分钟向 agent 请求一次：
     * 更新、安全更新和重启提示。agent 无法判断时为 null。
     *
     * @return array{updates: int, security: int, reboot: bool, reboot_packages: list<string>, since: ?string, auto: bool}|null
     */
    public function summary(): ?array
    {
        $cached = Cache::get(self::SUMMARY_KEY);
        if (is_array($cached)) {
            return $cached;
        }
        // 仪表盘不会为 apt 等待太久。
        $list = $this->list(timeout: 20);

        return $list === null ? null : $this->summarize($list);
    }

    public function forget(): void
    {
        $this->list = null;
        Cache::forget(self::SUMMARY_KEY);
    }

    /**
     * 表格的各行：安全更新在前，然后按名称排序。
     *
     * @return list<array<string, mixed>>
     */
    public function rows(): array
    {
        $rows = [];
        foreach ($this->list()['packages'] ?? [] as $p) {
            $component = $p['component'] ?? null;
            $rows[] = [
                'name' => (string) $p['name'],
                'installed' => $p['installed'] ?? null,
                'version' => (string) ($p['version'] ?? ''),
                'security' => (bool) ($p['security'] ?? false),
                'source' => self::origin($p['origin'] ?? null),
                'new' => (bool) ($p['new'] ?? false),
                'held' => (bool) ($p['held'] ?? false),
                'kept_back' => (bool) ($p['kept_back'] ?? false),
                'phased' => (bool) ($p['phased'] ?? false),
                'component' => $component,
                'component_name' => $component ? $this->components->name($component) : null,
                'selectable' => ! ($p['new'] ?? false) && ! ($p['held'] ?? false) && ! ($p['phased'] ?? false),
            ];
        }
        usort($rows, fn ($a, $b) => [! $a['security'], $a['name']] <=> [! $b['security'], $b['name']]);

        return $rows;
    }

    /**
     * 在后台开始升级 $packages（null：即“全部升级”所包含的所有包）。
     * 返回该操作，或无法启动的原因。
     *
     * @param  list<string>|null  $packages
     */
    public function start(?array $packages, ?User $user): ComponentOperation|string
    {
        if (! $user?->isFullAdmin()) {
            return __('Only full administrators can update system packages.');
        }
        // 先读取：它也会关闭任务已消失的操作。
        $statuses = $this->components->statuses($error);
        if (ComponentOperation::running()->exists() || $this->components->databaseSetupRunning()) {
            return __('Another installation is running. Try again when it finishes.');
        }
        if (PanelUpdate::running()->exists()) {
            return __('Cpx is updating. Try again when it finishes.');
        }
        if ($statuses === null) {
            return $error ? __('The server agent returned an error: :error', ['error' => $error]) : __('The server agent cannot be reached.');
        }
        $rows = collect($this->rows())->keyBy('name');
        if ($packages !== null) {
            $packages = array_values(array_unique($packages));
            if ($packages === []) {
                return __('Choose the packages to update.');
            }
            foreach ($packages as $name) {
                $row = $rows->get($name);
                if ($row === null) {
                    return __('There is no update for :name.', ['name' => $name]);
                }
                if (! $row['selectable']) {
                    return __(':name cannot be updated on its own.', ['name' => $name]);
                }
            }
        } elseif ($rows->doesntContain(fn ($r) => $r['selectable'] && ! $r['kept_back'])) {
            return __('There are no packages to update.');
        }

        $operation = ComponentOperation::create([
            'component' => self::COMPONENT,
            'action' => self::ACTION,
            'packages' => $packages,
            'run' => 'p'.Str::lower(Str::random(23)),
            'user_id' => $user->id,
        ]);
        RunComponentOperation::dispatch($operation);

        return $operation;
    }

    /**
     * 软件包的来源，供人查看：agent 给出归档的标签
     * （"Ubuntu"、"LP-PPA-ondrej-php"）或其主机和路径。
     */
    public static function origin(?string $origin): ?string
    {
        if ($origin === null || $origin === '') {
            return null;
        }

        return match (true) {
            $origin === 'Ubuntu' || str_ends_with(Str::before($origin, '/'), 'ubuntu.com') => 'Ubuntu',
            str_contains($origin, 'ondrej-php') || str_contains($origin, '/ondrej/php') || str_contains($origin, 'sury.org') => 'packages.sury.org',
            str_contains($origin, 'postgresql.org') => 'apt.postgresql.org',
            str_contains($origin, 'mysql') => 'repo.mysql.com',
            str_contains($origin, 'mariadb') => 'dlm.mariadb.com',
            default => Str::before($origin, '/'),
        };
    }

    /**
     * @param  array<string, mixed>  $list
     * @return array{updates: int, security: int, reboot: bool, reboot_packages: list<string>, since: ?string, auto: bool}
     */
    private function summarize(array $list): array
    {
        $waiting = collect($list['packages'] ?? [])->reject(fn ($p) => ($p['new'] ?? false) || ($p['held'] ?? false));

        return [
            'updates' => $waiting->count(),
            'security' => $waiting->where('security', true)->count(),
            'reboot' => (bool) ($list['reboot']['required'] ?? false),
            'reboot_packages' => array_values($list['reboot']['packages'] ?? []),
            'since' => $list['reboot']['since'] ?? null,
            'auto' => (bool) ($list['auto']['enabled'] ?? false),
        ];
    }
}
