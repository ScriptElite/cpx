<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * 管理员自己的 Laravel 应用，只需描述一次，即可安装到任意站点：来自
 * Git 仓库（由 Cpx 部署并在之后更新）或来自发布包（仅安装一次；应用
 * 从自己的管理面板自行更新）。模板只存放在本面板的数据库中。
 */
#[Fillable(['name', 'description', 'source', 'provider', 'git_account_id', 'repository', 'remote_repository', 'private', 'ref_type', 'ref',
    'package_asset', 'package_url', 'latest_version', 'latest_commit', 'latest_package', 'checked_at', 'check_error',
    'php_version', 'database', 'frontend', 'package_manager', 'worker', 'scheduler', 'env_template', 'fields', 'setup_commands',
    'create_admin', 'admin_command', 'migrate', 'hooks', 'update_maintenance', 'update_backup', 'update_rollback',
    'customers_can_install', 'health_path', 'version_file'])]
class AppTemplate extends Model
{
    public const SOURCES = ['git', 'package'];

    /** 模板所需的数据库：在服务器上新建一个、SQLite 或无需。 */
    public const DATABASES = ['mysql' => 'New MySQL', 'postgresql' => 'New PostgreSQL', 'sqlite' => 'SQLite', 'none' => 'None'];

    /** 代码来源：带 API 的主机，或手动输入的地址。 */
    public const PROVIDERS = ['github' => 'GitHub', 'gitlab' => 'GitLab', 'bitbucket' => 'Bitbucket', 'other' => 'Another address'];

    /** 安装时最多询问的问题数量。 */
    public const MAX_FIELDS = 10;

    protected $hidden = ['env_template'];

    protected $attributes = [
        'source' => 'git',
        'provider' => 'github',
        'ref_type' => 'branch',
        'database' => 'mysql',
        'frontend' => true,
        'worker' => true,
        'scheduler' => true,
        'migrate' => true,
        'update_maintenance' => true,
        'update_backup' => true,
        'update_rollback' => true,
        'customers_can_install' => false,
        'health_path' => '/up',
        'version_file' => 'VERSION',
        'fields' => '[]',
        'hooks' => '{}',
    ];

    protected function casts(): array
    {
        return [
            'private' => 'boolean',
            'latest_package' => 'array',
            'checked_at' => 'datetime',
            'frontend' => 'boolean',
            'worker' => 'boolean',
            'scheduler' => 'boolean',
            'env_template' => 'encrypted',
            'fields' => 'array',
            'create_admin' => 'boolean',
            'migrate' => 'boolean',
            'hooks' => 'array',
            'update_maintenance' => 'boolean',
            'update_backup' => 'boolean',
            'update_rollback' => 'boolean',
            'customers_can_install' => 'boolean',
        ];
    }

    /**
     * 挑选仓库时所用的已连接账户；它读取版本信息，并为每次安装添加
     * 部署密钥。
     *
     * @return BelongsTo<GitAccount, $this>
     */
    public function gitAccount(): BelongsTo
    {
        return $this->belongsTo(GitAccount::class);
    }

    /**
     * 从该模板安装的应用。
     *
     * @return HasMany<LaravelApp, $this>
     */
    public function apps(): HasMany
    {
        return $this->hasMany(LaravelApp::class)->whereNull('preview_of_id');
    }

    public function isPackage(): bool
    {
        return $this->source === 'package';
    }

    /**
     * 某用户可安装的模板：管理员可安装全部，客户只能安装向客户开放的
     * 模板。
     *
     * @param  Builder<AppTemplate>  $query
     */
    public function scopeInstallableBy($query, User $user): void
    {
        if (! $user->is_admin) {
            $query->where('customers_can_install', true);
        }
    }

    /**
     * 安装时询问的问题，每项包含 key、label、default、required、
     * secret 和 type（text 或 file）。
     *
     * @return list<array{key: string, label: string, default: string, required: bool, secret: bool, type: string}>
     */
    public function questions(): array
    {
        return array_values(array_map(fn (array $f) => [
            'key' => (string) ($f['key'] ?? ''),
            'label' => (string) ($f['label'] ?? ''),
            'default' => (string) ($f['default'] ?? ''),
            'required' => (bool) ($f['required'] ?? false),
            'secret' => (bool) ($f['secret'] ?? false),
            'type' => ($f['type'] ?? 'text') === 'file' ? 'file' : 'text',
        ], $this->fields ?? []));
    }

    /**
     * 新安装所获得的版本：一个 tag、分支的最新提交，或最新的发布包；
     * 尚未读取时为 null。
     */
    public function versionLabel(): ?string
    {
        if ($this->isPackage()) {
            return $this->latest_version;
        }
        if ($this->ref_type === 'tag') {
            return $this->ref;
        }

        return $this->latest_commit !== null ? substr($this->latest_commit, 0, 7) : null;
    }

    /**
     * 当该模板的某个应用运行的版本比新安装所获得的版本更旧时为 true。
     * 未知版本不计入。
     */
    public function isBehind(LaravelApp $app): bool
    {
        $latest = $this->versionLabel();

        return $latest !== null && $app->template_version !== null && $app->template_version !== $latest;
    }

    /**
     * 每次安装和更新写入应用的钩子脚本。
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

    /**
     * 新数据库在账户前缀之后获得的名称："shop"。
     */
    public function databaseSuffix(): string
    {
        $slug = Str::limit(trim((string) preg_replace('/[^a-z0-9]+/', '_', Str::ascii(mb_strtolower($this->name))), '_'), 20, '');

        return $slug !== '' ? $slug : 'app';
    }

    /**
     * 应用在其站点中的位置：Git 方式为 laravel/ 下的 releases，发布包
     * 方式为普通的 app/ 目录（其自带更新器会重命名该目录）。
     */
    public function appPath(): string
    {
        return $this->isPackage() ? 'app' : LaravelApp::MANAGED_PATH;
    }

    /**
     * 仓库的网页地址，用于生成链接。
     */
    public function webUrl(): ?string
    {
        $repo = (string) ($this->remote_repository ?: $this->repository);
        if ($repo === '') {
            return null;
        }
        if (preg_match('~^https://~', $repo)) {
            return preg_replace('~\.git$~', '', $repo);
        }
        if (preg_match('~^git@([^:]+):(.+?)(\.git)?$~', $repo, $m)) {
            return "https://{$m[1]}/{$m[2]}";
        }
        $host = ['github' => 'github.com', 'gitlab' => 'gitlab.com', 'bitbucket' => 'bitbucket.org'][$this->provider] ?? null;

        return $host ? "https://{$host}/{$repo}" : null;
    }

    /**
     * 列表中显示的 "owner/name"。
     */
    public function repositoryLabel(): string
    {
        if ($this->remote_repository) {
            return $this->remote_repository;
        }
        if ($this->isPackage() && $this->package_url && ! $this->repository) {
            return (string) parse_url($this->package_url, PHP_URL_HOST).(string) parse_url($this->package_url, PHP_URL_PATH);
        }
        $repo = (string) $this->repository;

        return (string) preg_replace(['~^(https://[^/]+/|git@[^:]+:)~', '~\.git$~'], '', $repo);
    }
}
