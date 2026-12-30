<?php

namespace App\Models;

use App\Enums\CertificateStatus;
use App\Enums\SiteStatus;
use App\Models\Concerns\SyncsMailSenders;
use App\Services\Php\PhpVersions;
use App\Services\Settings\Notifications;
use App\Services\Sites\SiteCache;
use App\Services\Sites\SiteDomains;
use App\Support\CertificateState;
use Database\Factories\SiteFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

#[Fillable(['system_user_id', 'domain', 'aliases', 'php_version', 'document_root', 'web_root', 'certificate_id', 'https_redirect', 'web_server', 'status', 'last_error', 'suspended_at', 'suspend_reason', 'suspended_by', 'provisioned_at', 'waf_mode', 'denied_paths', 'scan_whitelist', 'php_settings', 'error_pages', 'nginx_directives', 'apache_directives', 'disk_bytes', 'preferred_host', 'copy_of_id', 'noindex', 'copy_blocks_mail', 'copy_blocks_cron', 'cache', 'node_version', 'failed_action', 'redis_port', 'redis_password',
    'uptime_enabled', 'uptime_path', 'uptime_state', 'uptime_failures', 'uptime_checked_at', 'uptime_since', 'uptime_ms', 'uptime_error', 'uptime_cause'])]
class Site extends Model
{
    /** @use HasFactory<SiteFactory> */
    use HasFactory;

    use SyncsMailSenders;

    /** 对这些字段的更改会改变该站点可以发信的域名。 */
    protected const SENDER_FIELDS = ['domain', 'aliases', 'system_user_id'];

    protected $attributes = [
        'aliases' => '[]',
        'status' => 'provisioning',
        'https_redirect' => true,
        'web_server' => self::NGINX,
        'preferred_host' => self::PREFER_NONE,
    ];

    /** Web 服务器栈：仅 Nginx，或 Nginx 位于 Apache 之前（.htaccess）。 */
    public const NGINX = 'nginx';

    public const APACHE = 'apache';

    /** 站点的主文档根目录，位于其文件夹内。 */
    public const PUBLIC_HTML = 'public_html';

    public const STACKS = [
        self::NGINX => 'Nginx + PHP-FPM',
        self::APACHE => 'Nginx + Apache + PHP-FPM',
    ];

    /**
     * 首选地址：访客最终停留在裸域名或其 www. 名称上，另一个以 301
     * 响应；或者两者都能打开站点。
     */
    public const PREFER_BARE = 'bare';

    public const PREFER_WWW = 'www';

    public const PREFER_NONE = 'none';

    public const PREFERRED = [self::PREFER_BARE, self::PREFER_WWW, self::PREFER_NONE];

    protected function casts(): array
    {
        return [
            'aliases' => 'array',
            'php_settings' => 'array',
            'status' => SiteStatus::class,
            'provisioned_at' => 'datetime',
            'suspended_at' => 'datetime',
            'https_redirect' => 'boolean',
            'denied_paths' => 'array',
            'scan_whitelist' => 'array',
            'error_pages' => 'array',
            'noindex' => 'boolean',
            'copy_blocks_mail' => 'boolean',
            'copy_blocks_cron' => 'boolean',
            'cache' => 'array',
            'uptime_enabled' => 'boolean',
            'uptime_checked_at' => 'datetime',
            'uptime_since' => 'datetime',
        ];
    }

    /** 未完成的删除操作的 failed_action。 */
    public const FAILED_DELETE = 'delete';

    protected static function booted(): void
    {
        // 站点继续前进后，失败的信息即被遗忘。
        static::saving(function (Site $site) {
            if ($site->isDirty('status') && $site->status !== SiteStatus::Failed) {
                $site->failed_action = null;
            }
        });
    }

    /**
     * 安全扫描白名单：每行一个是相对站点目录的匹配模式，
     * 命中的文件不会被扫描报告（例如对外下载的 zip、sql）。
     *
     * @return list<string>
     */
    public function scanWhitelist(): array
    {
        return array_values(array_filter(array_map(
            fn ($pattern) => ltrim(trim((string) $pattern), '/'),
            (array) ($this->scan_whitelist ?? []),
        ), fn (string $pattern) => $pattern !== ''));
    }

    /**
     * 本站点是其暂存副本的源站点（复制站点）。
     *
     * @return BelongsTo<Site, $this>
     */
    public function copyOf(): BelongsTo
    {
        return $this->belongsTo(Site::class, 'copy_of_id');
    }

    /**
     * 基于此站点制作的暂存副本。
     *
     * @return HasMany<Site, $this>
     */
    public function copies(): HasMany
    {
        return $this->hasMany(Site::class, 'copy_of_id');
    }

    /**
     * 此站点暂存副本的创建、刷新和发布记录。
     *
     * @return HasMany<SiteCopy, $this>
     */
    public function copyRuns(): HasMany
    {
        return $this->hasMany(SiteCopy::class, 'source_id')->latest('id');
    }

    /**
     * 在站点上运行的 Composer 和 Node.js 命令。
     *
     * @return HasMany<SiteCommand, $this>
     */
    public function commands(): HasMany
    {
        return $this->hasMany(SiteCommand::class)->latest('id');
    }

    /**
     * 用于 agent 的 laravel.* 和 site.tool.* 方法中标识该站点的参数，
     * 包含其命令使用的 Node.js 版本行。
     *
     * @return array{domain: string, user: string, php_version: string, node?: string}
     */
    public function toolTarget(): array
    {
        $target = [
            'domain' => $this->domain,
            'user' => $this->systemUser->name,
            'php_version' => $this->php_version,
        ];
        if (filled($this->node_version)) {
            $target['node'] = $this->node_version;
        }

        return $target;
    }

    /**
     * @return BelongsTo<SystemUser, $this>
     */
    public function systemUser(): BelongsTo
    {
        return $this->belongsTo(SystemUser::class);
    }

    /**
     * 通过其账户拥有该站点的客户。
     */
    public function customer(): ?Customer
    {
        return $this->systemUser?->customer;
    }

    /**
     * 当站点响应域名 www. 对中的另一个名称（www.<domain>，或去掉
     * www. 的域名）时，返回该名称。
     */
    public function wwwPair(): ?string
    {
        $other = str_starts_with($this->domain, 'www.') ? substr($this->domain, 4) : 'www.'.$this->domain;

        return in_array($other, $this->aliases ?? [], true) ? $other : null;
    }

    /**
     * 访客最终应停留的配对名称；当两个名称都能打开站点时为 null
     * （没有 www. 名称，或没有偏好）。
     */
    public function preferredName(): ?string
    {
        $other = $this->wwwPair();
        if ($other === null || ! in_array($this->preferred_host, [self::PREFER_BARE, self::PREFER_WWW], true)) {
            return null;
        }
        $www = str_starts_with($this->domain, 'www.') ? $this->domain : $other;

        return $this->preferred_host === self::PREFER_WWW ? $www : ($www === $this->domain ? $other : $this->domain);
    }

    /**
     * 站点的已知地址：其首选名称，或其域名。
     */
    public function primaryHost(): string
    {
        return $this->preferredName() ?? $this->domain;
    }

    /**
     * 当另一个名称当前被发送到首选名称时为 true。在 HTTPS 下，首选
     * 名称必须包含在证书中；没有证书时，只有域名本身才被信任指向此处。
     */
    public function redirectsToPreferred(): bool
    {
        $name = $this->preferredName();
        if ($name === null || $this->isSuspended()) {
            return false;
        }
        if ($this->hasHttps()) {
            $names = $this->certificate->domains ?? [];

            return $names === [] || SiteDomains::covers($names, $name);
        }

        return $name === $this->domain;
    }

    /**
     * 当站点自己被暂停，或所有者的账户被暂停时为 true：站点显示暂停页面。
     */
    public function isSuspended(): bool
    {
        return $this->suspendedBySite() || $this->customerSuspended();
    }

    /** 当站点自己的暂停开关被打开时为 true。 */
    public function suspendedBySite(): bool
    {
        return $this->suspended_at !== null;
    }

    /** 当所有者的账户被暂停时为 true（账户下的所有站点都受影响）。 */
    public function customerSuspended(): bool
    {
        return (bool) $this->customer()?->isSuspended();
    }

    /**
     * 该用户可以看到的站点：管理员可以看到全部，客户只能看到自己的，
     * 其他任何人都看不到。
     *
     * @param  Builder<Site>  $query
     */
    public function scopeVisibleTo(Builder $query, User $user): void
    {
        if ($user->is_admin) {
            return;
        }
        if ($user->customer_id === null) {
            $query->whereRaw('false');

            return;
        }
        $query->whereHas('systemUser', fn ($u) => $u->where('customer_id', $user->customer_id));
    }

    /**
     * 站点用于提供 HTTPS 的证书。
     *
     * @return BelongsTo<Certificate, $this>
     */
    public function certificate(): BelongsTo
    {
        return $this->belongsTo(Certificate::class);
    }

    /**
     * @return HasMany<CronJob, $this>
     */
    public function cronJobs(): HasMany
    {
        return $this->hasMany(CronJob::class);
    }

    /**
     * @return HasMany<SiteOutage, $this>
     */
    public function outages(): HasMany
    {
        return $this->hasMany(SiteOutage::class);
    }

    /**
     * 当 cpx:uptime 发现站点无响应时为 true。
     */
    public function isDown(): bool
    {
        return $this->uptime_state === 'down';
    }

    /**
     * 为该站点获取或上传的所有证书，无论是否在用。
     *
     * @return HasMany<Certificate, $this>
     */
    public function certificates(): HasMany
    {
        return $this->hasMany(Certificate::class);
    }

    /**
     * @return HasMany<Subdomain, $this>
     */
    public function subdomains(): HasMany
    {
        return $this->hasMany(Subdomain::class)->orderBy('name');
    }

    /**
     * @return HasMany<SiteRedirect, $this>
     */
    public function redirects(): HasMany
    {
        return $this->hasMany(SiteRedirect::class)->orderBy('id');
    }

    /**
     * 除 www.<domain> 之外的别名，每个站点都可以拥有：这些别名会计入
     * 套餐。
     *
     * @return list<string>
     */
    public function extraAliases(): array
    {
        return array_values(array_filter($this->aliases ?? [], fn (string $a) => $a !== 'www.'.$this->domain));
    }

    /**
     * @return HasMany<WafExclusion, $this>
     */
    public function wafExclusions(): HasMany
    {
        return $this->hasMany(WafExclusion::class);
    }

    /**
     * @return HasMany<ProtectedDirectory, $this>
     */
    public function protectedDirectories(): HasMany
    {
        return $this->hasMany(ProtectedDirectory::class);
    }

    /**
     * @return HasMany<SecurityFinding, $this>
     */
    public function securityFindings(): HasMany
    {
        return $this->hasMany(SecurityFinding::class);
    }

    /**
     * 站点上的 Laravel 应用（如果有）。
     *
     * @return HasOne<LaravelApp, $this>
     */
    public function laravelApp(): HasOne
    {
        return $this->hasOne(LaravelApp::class);
    }

    /**
     * 站点文件夹所部署自的 Git 仓库（如果有）。
     *
     * @return HasOne<GitRepository, $this>
     */
    public function gitRepository(): HasOne
    {
        return $this->hasOne(GitRepository::class);
    }

    /**
     * 站点的 WordPress，当 Cpx 管理一个时。
     *
     * @return HasOne<WordPressInstall, $this>
     */
    public function wordpress(): HasOne
    {
        return $this->hasOne(WordPressInstall::class);
    }

    /**
     * 站点的邮件域名，当启用邮件时。
     *
     * @return HasOne<MailDomain, $this>
     */
    public function mailDomain(): HasOne
    {
        return $this->hasOne(MailDomain::class);
    }

    /**
     * 此站点所对应的预览环境（如果有）。
     *
     * @return HasOne<LaravelPreview, $this>
     */
    public function preview(): HasOne
    {
        return $this->hasOne(LaravelPreview::class);
    }

    /**
     * 施加于该站点的临时资源限制，包括过去和现在的。
     *
     * @return HasMany<ResourceLimit, $this>
     */
    public function resourceLimits(): HasMany
    {
        return $this->hasMany(ResourceLimit::class);
    }

    /**
     * 当前生效的限制（如果有）。
     */
    public function activeLimit(): ?ResourceLimit
    {
        return $this->resourceLimits()->active()->latest('id')->first();
    }

    /**
     * 站点响应的主机名：其域名、别名、子域名以及它重定向的域名。
     * 其证书覆盖所有这些。
     *
     * @return list<string>
     */
    public function hostnames(): array
    {
        $names = [$this->domain, ...array_values($this->aliases ?? [])];
        if ($this->exists) {
            $names = [...$names, ...$this->subdomains->pluck('name')];
            foreach ($this->redirects as $redirect) {
                $names = [...$names, ...$redirect->hosts()];
            }
        }

        return array_values(array_unique($names));
    }

    /**
     * 当站点通过 HTTPS 提供服务时为 true。
     */
    public function hasHttps(): bool
    {
        return $this->certificate !== null && $this->certificate->isInstalled();
    }

    /**
     * 尚未生成站点证书的一次 Let's Encrypt 请求：正在签发、等待 DNS
     * 或已失败。
     */
    public function pendingCertificate(): ?Certificate
    {
        return $this->certificates
            ->where('id', '!=', $this->certificate_id)
            ->where('status', '!=', CertificateStatus::Active)
            ->sortByDesc('id')
            ->first();
    }

    /**
     * 用于列表的站点 HTTPS 状态：证书的状态、待处理请求的状态，
     * 或“无证书”。
     */
    public function sslState(): CertificateState
    {
        if ($this->certificate !== null) {
            return $this->certificate->state();
        }

        return $this->pendingCertificate()?->state() ?? new CertificateState(__('No certificate'), 'muted');
    }

    /**
     * “Nginx + PHP-FPM”或“Nginx + Apache + PHP-FPM”。
     */
    public function stackLabel(): string
    {
        return self::STACKS[$this->web_server] ?? self::STACKS[self::NGINX];
    }

    /**
     * agent 的 site.apply 方法所需的参数。
     *
     * @return array<string, mixed>
     */
    public function agentSpec(): array
    {
        $spec = [
            'domain' => $this->domain,
            'user' => $this->systemUser->name,
            'php_version' => $this->php_version,
            'aliases' => array_values($this->aliases ?? []),
        ];
        // 新文档根目录默认页面上的登录按钮；
        // 只能通过 IP 地址访问的面板不会出现在页面上。
        if (filled(Setting::get('panel.hostname'))) {
            $spec['panel_url'] = app(Notifications::class)->panelUrl().'/';
        }
        if ($this->web_server === self::APACHE) {
            $spec['web_server'] = self::APACHE;
        }
        if ($this->web_root !== null) {
            $spec['web_root'] = $this->web_root;
        }
        if ($this->hasHttps()) {
            $spec['tls'] = ['certificate' => $this->certificate->name, 'redirect' => $this->https_redirect];
        }
        if (($php = app(PhpVersions::class)->siteSpec($this)) !== null) {
            $spec['php'] = $php;
        }
        if ($this->subdomains->isNotEmpty()) {
            $spec['subdomains'] = $this->subdomains->map(fn (Subdomain $s) => ['name' => $s->name, 'web_root' => $s->web_root])->all();
        }
        if ($this->noindex) {
            $spec['noindex'] = true;
        }
        if ($this->isSuspended()) {
            // 子域名也会显示暂停页面；重定向和管理员的
            // 指令会等待账户恢复。
            $spec['suspended'] = true;
            if (filled($this->suspend_reason)) {
                // 站点自己的暂停原因显示在暂停页上；账户暂停时没有原因。
                $spec['suspend_reason'] = $this->suspend_reason;
            }

            return $spec;
        }
        if ($this->redirectsToPreferred()) {
            $spec['preferred_host'] = $this->preferredName();
        }
        if ($this->redirects->isNotEmpty()) {
            $spec['redirects'] = $this->redirects->map(fn (SiteRedirect $r) => $r->agentSpec())->all();
        }
        if ($this->error_pages) {
            $spec['error_pages'] = $this->error_pages;
        }
        if (filled($this->nginx_directives)) {
            $spec['nginx_directives'] = $this->nginx_directives;
        }
        if ($this->web_server === self::APACHE && filled($this->apache_directives)) {
            $spec['apache_directives'] = $this->apache_directives;
        }
        if (($cache = SiteCache::spec($this)) !== null) {
            $spec['cache'] = $cache;
        }

        return $spec + $this->laravelWeb();
    }

    /**
     * 站点的 Laravel 应用对 Nginx 的要求：代理后面的 Octane、
     * Reverb 的 WebSocket，以及维护页面。
     *
     * @return array<string, mixed>
     */
    private function laravelWeb(): array
    {
        $app = $this->laravelApp;
        if ($app === null || $this->web_root === null || $this->web_root !== $app->webRoot()) {
            return [];
        }
        $web = [];
        foreach ($app->processes->where('enabled', true) as $process) {
            if ($process->kind === 'octane' && $process->port) {
                $web['proxy'] = ['port' => $process->port];
            }
            if ($process->kind === 'reverb' && $process->port) {
                // 客户端连接到 /app/<key>；应用的
                // 广播发往 /apps/<id>/events。
                $web['websockets'] = [['path' => '/app/', 'port' => $process->port], ['path' => '/apps/', 'port' => $process->port]];
            }
        }
        if ($app->nginxMaintenance()) {
            $web['maintenance'] = [
                'allow' => $app->maintenanceAllowList(),
                'secret' => (string) $app->maintenance_secret,
                'retry' => $app->maintenance_retry,
                'html' => $app->maintenance_mode === 'custom' ? (string) $app->maintenance_html : '',
            ];
        }

        return $web;
    }
}
