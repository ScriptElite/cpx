<?php

namespace App\Services\Sites;

use App\Enums\SiteStatus;
use App\Enums\WordPressOperationStatus;
use App\Jobs\RunWordPressOperation;
use App\Models\Database;
use App\Models\DatabaseUser;
use App\Models\Site;
use App\Models\User;
use App\Models\WordPressInstall;
use App\Models\WordPressOperation;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Services\Customers\Quotas;
use App\Services\Databases\Databases;
use App\Services\Databases\DatabaseServers;
use App\Support\ReadOnlyGuard;
use Illuminate\Support\Str;

/**
 * WordPress：站点上的 WordPress，由 agent 通过 WP-CLI 以站点账户
 * 身份运行。每个站点管理一个 WordPress：Cpx 安装到 Web 根目录的那
 * 一个，或在站点上找到的那一个。
 *
 * 安装、更新和回退到还原点均以带实时日志的排队操作运行；
 * 其余操作（登录链接、维护模式、插件开关、
 * 加固）会立即响应。
 */
class WordPressSites
{
    /** 加固规则，按 agent 中的顺序；推荐的排在前面。 */
    public const RULES = ['file_edit', 'config_perms', 'uploads_php', 'sensitive_files', 'xmlrpc'];

    public const RECOMMENDED = ['file_edit', 'config_perms', 'uploads_php', 'sensitive_files'];

    /** 位于站点 Nginx 片段中的规则。 */
    public const NGINX_RULES = ['uploads_php', 'sensitive_files', 'xmlrpc'];

    /** 核心自动更新策略（WP_AUTO_UPDATE_CORE）。 */
    public const AUTO_UPDATES = ['minor', 'all', 'off'];

    public function __construct(private readonly AgentClient $agent) {}

    /**
     * 此刻不能在站点上安装 WordPress 的原因；可以时为 null。
     */
    public function installRefusal(Site $site): ?string
    {
        return match (true) {
            $site->laravelApp()->exists() => __('This site has a Laravel application; install WordPress on a separate site.'),
            $site->isSuspended() => __('The site is suspended.'),
            $site->status !== SiteStatus::Active => __('The site is not ready yet.'),
            ! app(DatabaseServers::class)->isInstalled(DatabaseServers::MYSQL) => __('WordPress needs MySQL or MariaDB; install one from Databases first.'),
            default => app(Quotas::class)->refusal($site->customer(), 'databases'),
        };
    }

    /**
     * 在站点上找到的 WordPress 安装，来自 agent。
     *
     * @return list<array{path: string, version: string}>
     */
    public function scan(Site $site): array
    {
        $found = $this->agent->call('wordpress.scan', [
            'domain' => $site->domain,
            'user' => $site->systemUser->name,
            'php_version' => $site->php_version,
            'root' => $site->web_root ?? 'public_html',
        ], config('cpx.agent.job_timeout')) ?? [];

        return array_values(array_map(fn (array $f) => ['path' => (string) $f['path'], 'version' => (string) ($f['version'] ?? '')], $found));
    }

    /**
     * 管理在站点上找到的 WordPress。
     */
    public function adopt(Site $site, string $path): WordPressInstall
    {
        $install = WordPressInstall::create(['site_id' => $site->id, 'path' => $path, 'status' => WordPressInstall::ACTIVE]);
        $install->setRelation('site', $site);
        $this->refresh($install);

        return $install;
    }

    /**
     * 服务器上可用的数据库名称：coffee_wp、coffee_wp2…
     */
    public function databaseName(Site $site): string
    {
        $prefix = Databases::prefix($site->systemUser);
        for ($i = 1; ; $i++) {
            $name = $prefix.'wp'.($i > 1 ? $i : '');
            $user = Str::limit($name, Databases::MAX_USER, '');
            if (! Database::withTrashed()->where('server', DatabaseServers::MYSQL)->where('name', $name)->exists()
                && ! DatabaseUser::withTrashed()->where('server', DatabaseServers::MYSQL)->where('name', $user)->exists()) {
                return $name;
            }
        }
    }

    /**
     * 创建数据库并开始安装。密码只会出现在加密的
     * 任务中。
     *
     * @param  array{title: string, admin_user: string, admin_email: string, admin_password: string, locale: string, harden: bool}  $data
     *
     * @throws AgentException 无法创建数据库时抛出
     */
    public function install(Site $site, array $data, ?User $by): WordPressInstall
    {
        $name = $this->databaseName($site);
        $password = Databases::password();
        $user = Str::limit($name, Databases::MAX_USER, '');
        $database = app(Databases::class)->create($site, DatabaseServers::MYSQL, $name, $user, $password);

        WordPressInstall::where('site_id', $site->id)->where('status', WordPressInstall::FAILED)->delete();
        $install = WordPressInstall::create([
            'site_id' => $site->id,
            'path' => $site->web_root ?? 'public_html',
            'status' => WordPressInstall::INSTALLING,
            'database_id' => $database->id,
        ]);
        $operation = $this->operation($install, 'install', $by, ['locale' => $data['locale'], 'harden' => $data['harden']]);
        RunWordPressOperation::dispatch($operation, [
            // 访客最终使用的地址，使 WordPress 与 www.
            // 重定向不会把他们来回传送。
            'url' => ($site->hasHttps() ? 'https' : 'http').'://'.$site->primaryHost(),
            'title' => $data['title'],
            'admin_user' => $data['admin_user'],
            'admin_email' => $data['admin_email'],
            'admin_password' => $data['admin_password'],
            'locale' => $data['locale'],
            'harden' => $data['harden'],
            'apache' => $site->web_server === Site::APACHE,
            'db' => ['name' => $name, 'user' => $user, 'password' => $password, 'host' => 'localhost'],
        ]);

        return $install;
    }

    /**
     * 按名称启动 WordPress 自身以及插件和主题的更新
     * （['*'] 表示所有有更新的项）。
     *
     * @param  list<string>  $plugins
     * @param  list<string>  $themes
     */
    public function update(WordPressInstall $install, bool $core, array $plugins, array $themes, ?User $by): WordPressOperation
    {
        $operation = $this->operation($install, 'update', $by, ['core' => $core, 'plugins' => array_values($plugins), 'themes' => array_values($themes)]);
        RunWordPressOperation::dispatch($operation);

        return $operation;
    }

    /**
     * 恢复一次更新之前的还原点。
     */
    public function restore(WordPressInstall $install, WordPressOperation $update, ?User $by): WordPressOperation
    {
        $operation = $this->operation($install, 'restore', $by, ['operation' => $update->id]);
        $operation->update(['point' => $update->point]);
        RunWordPressOperation::dispatch($operation);

        return $operation;
    }

    private function operation(WordPressInstall $install, string $kind, ?User $by, array $request): WordPressOperation
    {
        return WordPressOperation::create([
            'wordpress_install_id' => $install->id,
            'kind' => $kind,
            'run' => 'wp-'.$kind.'-'.Str::lower(Str::random(10)),
            'request' => $request,
            'user_id' => $by?->id,
            'triggered_by' => $by?->name,
        ]);
    }

    /**
     * 从 agent 读取该安装的信息并保存结果。agent 无法读取时
     * 返回错误。
     */
    public function refresh(WordPressInstall $install): ?string
    {
        try {
            $state = (array) $this->agent->call('wordpress.status', $install->target(), config('cpx.agent.job_timeout'));
        } catch (AgentException $e) {
            return $e->reason ?: $e->getMessage();
        }
        $this->keep($install, $state);

        return null;
    }

    /**
     * 保存一份 wordpress.status 的结果。
     *
     * @param  array<string, mixed>  $state
     */
    public function keep(WordPressInstall $install, array $state): void
    {
        $updates = ($state['core_update'] ?? '') !== '' ? 1 : 0;
        foreach (['plugins', 'themes'] as $kind) {
            foreach ((array) ($state[$kind] ?? []) as $item) {
                $updates += ($item['update'] ?? '') !== '' ? 1 : 0;
            }
        }
        $values = [
            'version' => ($state['version'] ?? '') ?: null,
            'core_update' => ($state['core_update'] ?? '') ?: null,
            'update_count' => $updates,
            'maintenance' => (bool) ($state['maintenance'] ?? false),
            'problem' => ($state['problem'] ?? '') ?: null,
            'state' => $state,
            'checked_at' => now(),
        ];
        // 只读管理员可以看到结果，但不会被保存。
        $install->forceFill($values);
        if (! ReadOnlyGuard::active()) {
            $install->save();
        }
    }

    /**
     * 指向仪表盘的一次性登录链接，两分钟内有效。
     */
    public function loginUrl(WordPressInstall $install): string
    {
        return (string) $this->agent->call('wordpress.login', $install->target(), config('cpx.agent.job_timeout'))['url'];
    }

    public function maintenance(WordPressInstall $install, bool $on): void
    {
        $this->agent->call('wordpress.maintenance', $install->target() + ['on' => $on], config('cpx.agent.job_timeout'));
        $install->update(['maintenance' => $on, 'state' => ['maintenance' => $on] + (array) $install->state]);
    }

    /**
     * 启用或停用插件、启用主题或切换其自动更新；
     * 返回变更后的项目。
     *
     * @return array<string, mixed>
     */
    public function item(WordPressInstall $install, string $kind, string $name, string $action): array
    {
        $item = (array) $this->agent->call('wordpress.item', $install->target() + ['kind' => $kind, 'name' => $name, 'action' => $action], config('cpx.agent.job_timeout'));
        $this->refresh($install);

        return $item;
    }

    public function autoUpdate(WordPressInstall $install, string $policy): void
    {
        $this->agent->call('wordpress.autoupdate', $install->target() + ['core' => $policy], config('cpx.agent.job_timeout'));
        $install->update(['state' => ['auto_update_core' => $policy] + (array) $install->state]);
    }

    /**
     * 开启或关闭加固规则并保存新状态。
     *
     * @param  array<string, bool>  $rules
     */
    public function harden(WordPressInstall $install, array $rules): void
    {
        $state = (array) $this->agent->call('wordpress.harden', $install->target() + ['web_path' => $install->webPath() ?? '/', 'rules' => $rules], config('cpx.agent.job_timeout'));
        $install->update(['state' => ['hardening' => (array) ($state['hardening'] ?? [])] + (array) $install->state]);
    }

    /**
     * 停止管理该安装；WordPress 仍保留在站点上。
     */
    public function detach(WordPressInstall $install): void
    {
        $this->agent->call('wordpress.detach', $install->target(), config('cpx.agent.job_timeout'));
        $install->delete();
    }

    /**
     * 操作从 $offset 开始的日志，供 <x-run-log> 使用。
     *
     * @return array{data: string, offset: int, more: bool, done: bool, error?: string}|null
     */
    public function read(WordPressInstall $install, string $run, int $offset = 0): ?array
    {
        $operation = $install->operations()->where('run', $run)->first();
        if ($operation === null) {
            return null;
        }
        try {
            $chunk = $this->agent->call('wordpress.read', ['domain' => $install->site->domain, 'run' => $run, 'offset' => max(0, $offset)]);
        } catch (AgentException) {
            return ['data' => '', 'offset' => $offset, 'more' => false, 'done' => false, 'error' => __('The server agent cannot be reached.')];
        }
        $next = (int) ($chunk['offset'] ?? 0);

        return [
            'data' => (string) ($chunk['data'] ?? ''),
            'offset' => $next,
            'more' => $next < (int) ($chunk['size'] ?? 0),
            'done' => ! $operation->status->isBusy(),
        ];
    }

    /**
     * "撤销"所恢复的更新：最近一次更新，且其还原点仍在，
     * 此后没有其他操作运行。
     */
    public function restorable(WordPressInstall $install): ?WordPressOperation
    {
        $last = $install->operations()->whereIn('kind', ['update', 'restore'])
            ->whereNotIn('status', [WordPressOperationStatus::Failed, WordPressOperationStatus::RolledBack])->first();

        return $last?->canRestore() ? $last : null;
    }
}
