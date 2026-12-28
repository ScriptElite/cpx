<?php

namespace App\Models;

use App\Enums\GitDeploymentStatus;
use App\Models\Concerns\HasGitRepository;
use App\Models\Concerns\OwnedThroughSite;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * 站点文件夹（通常为 public_html）所部署自的 Git 仓库（Git 部署）。
 * Laravel 应用通过 LaravelApp 部署。
 */
#[Fillable(['site_id', 'repository', 'branch', 'path', 'token', 'commands', 'auto_deploy', 'deploy_key', 'live_commit', 'git_account_id', 'remote_repository', 'remote_key_id', 'remote_hook_id'])]
class GitRepository extends Model
{
    use HasGitRepository;
    use OwnedThroughSite;

    protected $hidden = ['token', 'deploy_key', 'webhook_token'];

    protected $attributes = [
        'branch' => 'main',
        'path' => 'public_html',
        'auto_deploy' => false,
    ];

    protected static function booted(): void
    {
        static::creating(function (GitRepository $repo) {
            $repo->webhook_token ??= Str::random(40);
        });
    }

    protected function casts(): array
    {
        return [
            'token' => 'encrypted',
            'auto_deploy' => 'boolean',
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
     * @return HasMany<GitDeployment, $this>
     */
    public function deployments(): HasMany
    {
        return $this->hasMany(GitDeployment::class)->orderByDesc('number');
    }

    public function hasRunningDeployment(): bool
    {
        return $this->deployments()->whereIn('status', [GitDeploymentStatus::Queued, GitDeploymentStatus::Running])->exists();
    }

    public function nextNumber(): int
    {
        return (int) $this->deployments()->max('number') + 1;
    }

    /**
     * 对于 SSH 地址为 true，站点的部署密钥可打开它。
     */
    public function usesKey(): bool
    {
        return ! str_starts_with($this->repository, 'https://');
    }

    /**
     * 与 Laravel 应用部署钩子相同的地址；通过令牌区分它们。
     */
    public function webhookUrl(): string
    {
        return route('laravel.webhook', $this->webhook_token);
    }

    /**
     * 按 agent 的 site.git 方法所需形式表示的站点。
     *
     * @return array{domain: string, user: string, php_version: string}
     */
    public function target(): array
    {
        return [
            'domain' => $this->site->domain,
            'user' => $this->site->systemUser->name,
            'php_version' => $this->site->php_version,
        ];
    }
}
