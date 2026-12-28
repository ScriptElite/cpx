<?php

namespace App\Models;

use App\Enums\DeploymentStatus;
use App\Enums\LaravelAppStatus;
use App\Models\Concerns\HasGitRepository;
use Database\Factories\LaravelAppFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Str;

/**
 * 站点上的一个 Laravel 应用。Cpx 将其部署为 laravel/ 下的多个 release
 * （路径为 laravel/current），或在原位置管理站点上已发现的应用。
 */
#[Fillable(['site_id', 'path', 'status', 'source', 'package', 'repository', 'branch', 'frontend', 'package_manager', 'migrate', 'hooks',
    'health_path', 'auto_rollback', 'keep_releases', 'auto_deploy', 'deploy_key', 'laravel_version', 'php_requirement', 'current_release',
    'scheduler', 'skipped_tasks', 'maintenance_secret', 'maintenance_retry', 'saved_commands', 'processes_state', 'processes_error', 'last_error', 'install_env', 'installed_at',
    'preview_of_id', 'previews_enabled', 'preview_database', 'preview_seed', 'preview_env', 'preview_limit',
    'maintenance_mode', 'maintenance_on', 'maintenance_allow', 'maintenance_html',
    'backup_schedule', 'backup_time', 'backup_keep', 'backup_before_deploy', 'database_id', 'redis_port', 'redis_password', 'redis_memory_mb',
    'git_account_id', 'remote_repository', 'remote_key_id', 'remote_hook_id', 'app_template_id', 'template_version', 'template_setup', 'watch'])]
class LaravelApp extends Model
{
    /** @use HasFactory<LaravelAppFactory> */
    use HasFactory;

    use HasGitRepository;

    /** 由 Cpx 部署的应用的当前 release 所在位置。 */
    public const MANAGED_PATH = 'laravel/current';

    protected $hidden = ['install_env', 'deploy_key', 'webhook_token', 'redis_password', 'template_setup'];

    protected $attributes = [
        'status' => 'installing',
        'hooks' => '{}',
        'saved_commands' => '{}',
        'skipped_tasks' => '[]',
        'health_path' => '/up',
        'frontend' => true,
        'migrate' => true,
        'auto_rollback' => true,
        'keep_releases' => 5,
        'processes_state' => 'ok',
        'preview_database' => 'sqlite',
        'preview_seed' => true,
        'preview_limit' => 5,
        'maintenance_mode' => 'cpx',
        'backup_schedule' => 'off',
        'backup_time' => '03:00',
        'backup_keep' => 7,
    ];

    /** 访客看到的维护方式：在 Nginx 中（cpx、custom）或应用自身的页面。 */
    public const MAINTENANCE_MODES = [
        'cpx' => 'Cpx maintenance page',
        'custom' => 'Custom HTML',
        'app' => 'The application\'s own page',
    ];

    protected static function booted(): void
    {
        static::creating(function (LaravelApp $app) {
            $app->webhook_token ??= Str::random(40);
        });
    }

    protected function casts(): array
    {
        return [
            'status' => LaravelAppStatus::class,
            'hooks' => 'array',
            'saved_commands' => 'array',
            'frontend' => 'boolean',
            'migrate' => 'boolean',
            'auto_rollback' => 'boolean',
            'auto_deploy' => 'boolean',
            'scheduler' => 'boolean',
            'skipped_tasks' => 'array',
            'installed_at' => 'datetime',
            'install_env' => 'encrypted:array',
            'previews_enabled' => 'boolean',
            'preview_seed' => 'boolean',
            'maintenance_on' => 'boolean',
            'backup_before_deploy' => 'boolean',
            'redis_password' => 'encrypted',
            'template_setup' => 'encrypted:array',
            'watch' => 'array',
        ];
    }

    /**
     * @return BelongsTo<Site, $this>
     */
    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    /**
     * 挑选仓库时所用的已连接账户（若有）。
     *
     * @return BelongsTo<GitAccount, $this>
     */
    public function gitAccount(): BelongsTo
    {
        return $this->belongsTo(GitAccount::class);
    }

    /**
     * 其安装所依据的应用模板（若有）。
     *
     * @return BelongsTo<AppTemplate, $this>
     */
    public function template(): BelongsTo
    {
        return $this->belongsTo(AppTemplate::class, 'app_template_id');
    }

    /**
     * 当它从发布包安装时为 true：它自行更新，Cpx 从不会部署它。
     */
    public function isPackage(): bool
    {
        return $this->source === 'package';
    }

    /**
     * Cpx 为该应用创建的数据库（若有）。
     *
     * @return BelongsTo<Database, $this>
     */
    public function database(): BelongsTo
    {
        return $this->belongsTo(Database::class);
    }

    /**
     * @return HasMany<LaravelDeployment, $this>
     */
    public function deployments(): HasMany
    {
        return $this->hasMany(LaravelDeployment::class)->orderByDesc('number');
    }

    /**
     * @return HasOne<LaravelDeployment, $this>
     */
    public function latestDeployment(): HasOne
    {
        return $this->hasOne(LaravelDeployment::class)->latestOfMany('number');
    }

    /**
     * @return HasMany<LaravelWorker, $this>
     */
    public function workers(): HasMany
    {
        return $this->hasMany(LaravelWorker::class)->orderBy('name');
    }

    /**
     * @return HasMany<LaravelCommand, $this>
     */
    public function commands(): HasMany
    {
        return $this->hasMany(LaravelCommand::class)->latest('id');
    }

    /**
     * @return HasMany<LaravelEnvVersion, $this>
     */
    public function envVersions(): HasMany
    {
        return $this->hasMany(LaravelEnvVersion::class)->latest('id');
    }

    /**
     * @return HasMany<LaravelProcess, $this>
     */
    public function processes(): HasMany
    {
        return $this->hasMany(LaravelProcess::class)->orderBy('id');
    }

    /**
     * @return HasMany<LaravelPreview, $this>
     */
    public function previews(): HasMany
    {
        return $this->hasMany(LaravelPreview::class)->latest('id');
    }

    /**
     * @return HasMany<LaravelBackup, $this>
     */
    public function backups(): HasMany
    {
        return $this->hasMany(LaravelBackup::class)->latest('id');
    }

    /**
     * @return HasMany<LaravelAppMember, $this>
     */
    public function members(): HasMany
    {
        return $this->hasMany(LaravelAppMember::class);
    }

    /**
     * @return HasMany<LaravelApiToken, $this>
     */
    public function apiTokens(): HasMany
    {
        return $this->hasMany(LaravelApiToken::class)->latest('id');
    }

    /**
     * 预览环境所预览的应用。
     *
     * @return BelongsTo<LaravelApp, $this>
     */
    public function previewOf(): BelongsTo
    {
        return $this->belongsTo(LaravelApp::class, 'preview_of_id');
    }

    public function isPreview(): bool
    {
        return $this->preview_of_id !== null;
    }

    /**
     * 当 Nginx 显示维护页面（Cpx 的或自定义 HTML）而非 php artisan down
     * 时为 true。
     */
    public function nginxMaintenance(): bool
    {
        return $this->maintenance_on && $this->maintenance_mode !== 'app';
    }

    /**
     * 维护期间放行的 IP 地址和网段。
     *
     * @return list<string>
     */
    public function maintenanceAllowList(): array
    {
        return array_values(array_filter(array_map('trim', preg_split('/[\s,]+/', (string) $this->maintenance_allow) ?: [])));
    }

    /**
     * 需要关注的应用：安装或最近一次部署失败，或 worker 无法应用。
     * 显示在菜单项旁边。
     */
    public static function attentionCount(): int
    {
        return static::query()
            ->whereNull('preview_of_id')
            ->where(fn ($q) => $q->where('status', LaravelAppStatus::Failed)
                ->orWhere('processes_state', 'failed')
                ->orWhereHas('latestDeployment', fn ($d) => $d->whereIn('status', [DeploymentStatus::Failed, DeploymentStatus::RolledBack, DeploymentStatus::Unhealthy])))
            ->count();
    }

    /**
     * 当 Cpx 将该应用部署为多个 release 时为 true。
     */
    public function isManaged(): bool
    {
        return $this->path === self::MANAGED_PATH;
    }

    /**
     * 当可以部署新 release 时为 true：代码来自 Git。
     */
    public function canDeploy(): bool
    {
        return $this->repository !== null && ! $this->status->isBusy() && ! $this->hasRunningDeployment();
    }

    public function hasRunningDeployment(): bool
    {
        return $this->deployments()->whereIn('status', [DeploymentStatus::Queued, DeploymentStatus::Running])->exists();
    }

    /**
     * Nginx 应为该应用提供服务的站点目录。
     */
    public function webRoot(): string
    {
        return $this->path.'/public';
    }

    /**
     * 为 agent 的 laravel.* 方法指定站点的参数。
     *
     * @return array{domain: string, user: string, php_version: string, node?: string}
     */
    public function target(): array
    {
        return $this->site->toolTarget();
    }

    /**
     * target() 加上应用的目录。
     *
     * @return array{domain: string, user: string, php_version: string, node?: string, path: string}
     */
    public function agentApp(): array
    {
        return $this->target() + ['path' => $this->path];
    }

    /**
     * 应用在服务器上的绝对目录。
     */
    public function directory(): string
    {
        return '/home/'.$this->site->systemUser->name.'/web/'.$this->site->domain.'/'.$this->path;
    }

    public function webhookUrl(): string
    {
        return route('laravel.webhook', $this->webhook_token);
    }

    /**
     * 下一个部署编号。
     */
    public function nextNumber(): int
    {
        return (int) $this->deployments()->max('number') + 1;
    }

    /**
     * 客户的钩子脚本，包含所有阶段。
     *
     * @return array{before_build: string, before_activate: string, after_activate: string}
     */
    public function hookScripts(): array
    {
        $hooks = $this->hooks ?? [];

        return [
            'before_build' => (string) ($hooks['before_build'] ?? ''),
            'before_activate' => (string) ($hooks['before_activate'] ?? ''),
            'after_activate' => (string) ($hooks['after_activate'] ?? ''),
        ];
    }
}
