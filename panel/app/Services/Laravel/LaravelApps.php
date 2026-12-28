<?php

namespace App\Services\Laravel;

use App\Enums\DeploymentStatus;
use App\Enums\LaravelAppStatus;
use App\Jobs\DeployLaravelApp;
use App\Jobs\InstallFromTemplate;
use App\Jobs\ProvisionSite;
use App\Jobs\RemoveLaravelApp;
use App\Jobs\RollbackLaravelApp;
use App\Jobs\RunLaravelCommand;
use App\Jobs\SyncLaravelProcesses;
use App\Models\LaravelApp;
use App\Models\LaravelCommand;
use App\Models\LaravelDeployment;
use App\Models\Site;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * 安装、接管、部署和移除 Laravel 应用，然后排队执行让服务器
 * 与之同步的 agent 任务。
 */
class LaravelApps
{
    /**
     * 向导接受的仓库地址：已知主机上的 owner/name、
     * https://、ssh:// 或类似 scp 的 git@host:path。
     */
    public const REPOSITORY_PATTERN = '#^([\w.-]+/[\w.-]+|https://[A-Za-z0-9.-]+(:\d+)?/[\w.~/-]+|ssh://[\w.-]+@[A-Za-z0-9.-]+(:\d+)?/[\w.~/-]+|[\w.-]+@[A-Za-z0-9.-]+:[\w.~/-]+)$#';

    /** 为新项目提供的脚手架，即 Composer 包。 */
    public const STARTER_KITS = [
        '' => ['None', 'laravel/laravel'],
        'react' => ['React', 'laravel/react-starter-kit'],
        'vue' => ['Vue', 'laravel/vue-starter-kit'],
        'livewire' => ['Livewire', 'laravel/livewire-starter-kit'],
    ];

    public const PACKAGE_MANAGERS = ['npm', 'pnpm', 'yarn', 'bun'];

    /** 现有数据库连接的数据库驱动。 */
    public const DB_DRIVERS = ['mysql' => 'MySQL', 'mariadb' => 'MariaDB', 'pgsql' => 'PostgreSQL'];

    /**
     * 在站点上安装新应用：一个新项目（create），或
     * Git 仓库的代码（git）。
     *
     * @param array{
     *     source: 'create'|'git',
     *     kit?: string,
     *     repository?: string,
     *     branch?: string,
     *     php_version?: string,
     *     database: 'sqlite'|'existing'|'none',
     *     db?: array{driver: string, host: string, port: string, database: string, username: string, password: string},
     *     frontend: bool,
     *     package_manager?: string,
     *     worker: bool,
     *     scheduler: bool,
     * } $options
     */
    public function install(Site $site, array $options, ?User $user = null): LaravelApp
    {
        return DB::transaction(function () use ($site, $options, $user) {
            if (! empty($options['php_version']) && $options['php_version'] !== $site->php_version) {
                // 首个版本上线后，与 Web 根目录一同生效。
                $site->update(['php_version' => $options['php_version']]);
            }
            $git = $options['source'] === 'git';
            $app = LaravelApp::create([
                'site_id' => $site->id,
                'path' => LaravelApp::MANAGED_PATH,
                'status' => LaravelAppStatus::Installing,
                'source' => $git ? 'git' : 'create',
                'package' => $git ? null : (self::STARTER_KITS[$options['kit'] ?? ''][1] ?? 'laravel/laravel'),
                'repository' => $git ? $options['repository'] : null,
                'branch' => $git ? ($options['branch'] ?: null) : null,
                'frontend' => $options['frontend'],
                'package_manager' => $options['package_manager'] ?? null,
                'migrate' => $options['database'] !== 'none',
                'scheduler' => $options['scheduler'],
                'install_env' => $this->installEnv($site, $options),
            ]);
            if ($options['worker']) {
                $app->workers()->create(['name' => 'default']);
            }
            $deployment = $this->newDeployment($app, 'install', $app->branch, $user, $app->migrate, $app->frontend);
            DeployLaravelApp::dispatch($deployment)->afterCommit();

            return $app;
        });
    }

    /**
     * 使用相同的选择重试失败的安装。
     */
    public function retryInstall(LaravelApp $app, ?User $user = null): LaravelDeployment
    {
        $app->update(['status' => LaravelAppStatus::Installing, 'last_error' => null]);
        $deployment = $this->newDeployment($app, 'install', $app->branch, $user, $app->migrate, $app->frontend);
        // 模板安装（其数据库、答案和配置）会从中断处
        // 重新开始。
        if ($app->app_template_id !== null && ($app->template_setup !== null || $app->isPackage())) {
            InstallFromTemplate::dispatch($deployment);
        } else {
            DeployLaravelApp::dispatch($deployment);
        }

        return $deployment;
    }

    /**
     * 接管站点上找到的现有应用。站点将开始
     * 提供其 public/ 目录。
     *
     * @param  array{path: string, laravel?: string, php_requirement?: string, package_manager?: string}  $found
     */
    public function adopt(Site $site, array $found): LaravelApp
    {
        $app = LaravelApp::create([
            'site_id' => $site->id,
            'path' => $found['path'],
            'status' => LaravelAppStatus::Active,
            'source' => 'existing',
            'frontend' => ($found['package_manager'] ?? '') !== '',
            'package_manager' => ($found['package_manager'] ?? '') ?: null,
            'laravel_version' => ($found['laravel'] ?? '') ?: null,
            'php_requirement' => ($found['php_requirement'] ?? '') ?: null,
            'installed_at' => now(),
        ]);
        $this->serveFrom($site, $app->webRoot());

        return $app;
    }

    /**
     * 接管后立即停止管理该应用（撤销）：
     * 站点恢复为此前所提供的目录。
     */
    public function forget(LaravelApp $app, ?string $webRoot): void
    {
        $site = $app->site;
        $app->delete();
        $this->serveFrom($site, $webRoot);
    }

    /**
     * 从仓库部署一个新版本。
     */
    public function deploy(LaravelApp $app, ?string $ref, ?User $user = null, ?bool $migrate = null, ?bool $frontend = null, ?string $triggeredBy = null): LaravelDeployment
    {
        $deployment = $this->newDeployment($app, 'deploy', $ref ?: $app->branch, $user, $migrate ?? $app->migrate, $frontend ?? $app->frontend, $triggeredBy);
        DeployLaravelApp::dispatch($deployment);

        return $deployment;
    }

    /**
     * 一个新版本的部署记录，但不排队：由调用方执行。
     */
    public function newDeploy(LaravelApp $app, ?string $ref, ?string $triggeredBy): LaravelDeployment
    {
        return $this->newDeployment($app, 'deploy', $ref ?: $app->branch, null, $app->migrate, $app->frontend, $triggeredBy);
    }

    /**
     * 将较早的版本重新上线。
     */
    public function rollback(LaravelApp $app, LaravelDeployment $to, ?User $user = null): LaravelDeployment
    {
        $deployment = LaravelDeployment::create([
            'laravel_app_id' => $app->id,
            'number' => $app->nextNumber(),
            'kind' => 'rollback',
            'status' => DeploymentStatus::Queued,
            'ref' => $to->ref,
            'commit' => $to->commit,
            'message' => $to->message,
            'release' => $to->release,
            'triggered_by' => $user?->name,
            'run' => 'rollback-'.Str::lower(Str::random(12)),
            'migrate' => false,
            'frontend' => false,
        ]);
        RollbackLaravelApp::dispatch($deployment);

        return $deployment;
    }

    /**
     * 在后台运行 Artisan、Composer 或 Node.js 命令；其输出会实时写入
     * 该命令的运行日志。
     */
    public function runCommand(LaravelApp $app, string $tool, string $command, ?User $user = null): LaravelCommand
    {
        $command = $app->commands()->create([
            'user_id' => $user?->id,
            'tool' => $tool,
            'command' => $command,
            'run' => 'cmd-'.Str::lower(Str::random(12)),
            'status' => 'queued',
        ]);
        RunLaravelCommand::dispatch($command);

        return $command;
    }

    /**
     * 在服务器上应用该应用的队列 worker、调度器和进程；
     * 使用 $web 时也一并应用其 Nginx 配置。
     */
    public function syncProcesses(LaravelApp $app, bool $web = false): void
    {
        $app->update(['processes_state' => 'syncing', 'processes_error' => null]);
        SyncLaravelProcesses::dispatch($app, $web);
    }

    /**
     * 从站点移除该应用。站点恢复提供 public_html；
     * 当 $removeFiles 为真时，laravel/ 下的代码也会一并删除。
     */
    public function remove(LaravelApp $app, bool $removeFiles): void
    {
        $app->update(['status' => LaravelAppStatus::Removing]);
        RemoveLaravelApp::dispatch($app, $removeFiles);
    }

    /**
     * 将站点的 Web 服务器指向 $webRoot（为 null 时指向 public_html）。
     */
    public function serveFrom(Site $site, ?string $webRoot): void
    {
        if ($site->web_root === $webRoot) {
            return;
        }
        $site->update(['web_root' => $webRoot]);
        ProvisionSite::dispatch($site);
    }

    /**
     * 在 .env.example 之上写入首个 .env 的值。
     *
     * @param  array<string, mixed>  $options
     * @return array<string, string>
     */
    public function installEnv(Site $site, array $options): array
    {
        $env = [
            'APP_NAME' => $site->domain,
            'APP_ENV' => 'production',
            'APP_DEBUG' => 'false',
            'APP_URL' => ($site->hasHttps() ? 'https://' : 'http://').$site->primaryHost(),
            // 按日分文件，保留两周；日志页面会列出这些文件。
            'LOG_STACK' => 'daily',
            'LOG_DAILY_DAYS' => '14',
        ];
        $base = '/home/'.$site->systemUser->name.'/web/'.$site->domain.'/laravel';

        return $env + match ($options['database']) {
            // 放在 shared/ 中，使每个版本都使用同一个文件。
            'sqlite' => ['DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => $base.'/shared/database/database.sqlite'],
            'existing' => [
                'DB_CONNECTION' => $options['db']['driver'],
                'DB_HOST' => $options['db']['host'],
                'DB_PORT' => $options['db']['port'],
                'DB_DATABASE' => $options['db']['database'],
                'DB_USERNAME' => $options['db']['username'],
                'DB_PASSWORD' => $options['db']['password'],
            ],
            // 没有数据库时，会话、缓存和任务都不能依赖数据库。
            default => ['SESSION_DRIVER' => 'file', 'CACHE_STORE' => 'file', 'QUEUE_CONNECTION' => 'sync'],
        };
    }

    private function newDeployment(LaravelApp $app, string $kind, ?string $ref, ?User $user, bool $migrate, bool $frontend, ?string $triggeredBy = null): LaravelDeployment
    {
        return LaravelDeployment::create([
            'laravel_app_id' => $app->id,
            'number' => $app->nextNumber(),
            'kind' => $kind,
            'status' => DeploymentStatus::Queued,
            'ref' => $ref,
            'triggered_by' => $triggeredBy ?? $user?->name,
            'run' => $kind.'-'.Str::lower(Str::random(12)),
            'migrate' => $migrate,
            'frontend' => $frontend,
        ]);
    }
}
