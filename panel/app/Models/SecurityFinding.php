<?php

namespace App\Models;

use App\Support\Badge;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * 安全扫描发现的问题：位于某个站点（site_id）中，或位于服务器及面板
 * 自身设置中（无站点）。同一问题在多次扫描中保留同一行
 * （fingerprint）；在修复、忽略或不再发现之前一直处于打开状态。
 */
#[Fillable(['scan_id', 'site_id', 'check', 'code', 'severity', 'path', 'url', 'detail', 'fixes', 'count', 'fingerprint',
    'status', 'fix_action', 'fix_data', 'resolved_by', 'resolved_at'])]
class SecurityFinding extends Model
{
    /** 严重程度，从最严重的开始，附带标签和颜色。 */
    public const SEVERITIES = [
        'critical' => ['Critical', 'crit'],
        'high' => ['High', 'crit'],
        'medium' => ['Medium', 'warn'],
        'low' => ['Low', 'muted'],
    ];

    /** 修复方式：action => [按钮, 完成状态]。 */
    public const FIXES = [
        'quarantine' => ['Quarantine', 'Quarantined'],
        'permissions' => ['Fix permissions', 'Permissions fixed'],
        'owner' => ['Fix owner', 'Owner fixed'],
        'deny' => ['Block access', 'Access denied'],
    ];

    protected $attributes = [
        'path' => '',
        'status' => 'open',
        'count' => 0,
    ];

    protected function casts(): array
    {
        return [
            'fixes' => 'array',
            'fix_data' => 'array',
            'resolved_at' => 'datetime',
        ];
    }

    /**
     * @param  Builder<SecurityFinding>  $query
     */
    public function scopeOpen(Builder $query): void
    {
        $query->where('status', 'open');
    }

    /**
     * 最严重的排在最前，然后按站点和路径排序。
     *
     * @param  Builder<SecurityFinding>  $query
     */
    public function scopeWorstFirst(Builder $query): void
    {
        $query->orderByRaw("case severity when 'critical' then 0 when 'high' then 1 when 'medium' then 2 else 3 end")
            ->orderBy('site_id')->orderBy('path');
    }

    /**
     * 该用户可以看到的发现项：管理员可以看到全部，客户只能看到
     * 自己站点的。
     *
     * @param  Builder<SecurityFinding>  $query
     */
    public function scopeVisibleTo(Builder $query, User $user): void
    {
        if (! $user->is_admin) {
            $query->whereNotNull('site_id')->whereIn('site_id', Site::visibleTo($user)->select('id'));
        }
    }

    /**
     * @return BelongsTo<Site, $this>
     */
    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    /**
     * @return BelongsTo<SecurityScan, $this>
     */
    public function scan(): BelongsTo
    {
        return $this->belongsTo(SecurityScan::class, 'scan_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function resolver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resolved_by');
    }

    public function severityBadge(): Badge
    {
        [$label, $tone] = self::SEVERITIES[$this->severity] ?? self::SEVERITIES['low'];

        return new Badge($label, $tone);
    }

    public function isServer(): bool
    {
        return $this->site_id === null;
    }

    /** 检查项：check => 检查内容。 */
    public const CHECKS = [
        'malware' => 'Virus',
        'webshell' => 'Backdoor',
        'suspicious' => 'Suspicious code',
        'writable' => 'Write access',
        'owner' => 'File owner',
        'exposed' => 'Exposed file',
        'outdated' => 'Outdated software',
        'debug' => 'Debugging',
        'server' => 'Server setting',
    ];

    /**
     * 用一句话描述该问题是什么。
     */
    public function title(): string
    {
        if (str_ends_with($this->code, '-more')) {
            return __(':check: :count more problem (the first 50 are listed)|:check: :count more problems (the first 50 are listed)', ['check' => __(self::CHECKS[$this->check] ?? 'Same kind'), 'count' => $this->count]);
        }
        $served = $this->detail !== 'not served';
        $kind = $this->code === 'dir' ? __('folder') : 'file';

        return match ($this->check.'/'.$this->code) {
            'malware/clamav' => __('Virus signature found'),
            'webshell/eval-decoded' => __('PHP file running hidden code'),
            'webshell/exec-input' => __('PHP file running a command sent by the visitor'),
            'webshell/call-input' => __('PHP file calling a function chosen by the visitor'),
            'webshell/known-shell' => __('A known web shell'),
            'webshell/backtick-input' => __('PHP file running visitor input in a shell'),
            'webshell/php-in-image', 'suspicious/php-in-image' => __('File with an image extension but PHP code inside'),
            'webshell/preg-eval', 'suspicious/preg-eval' => __('Old preg_replace /e use that runs code'),
            'webshell/encoded-blob', 'suspicious/encoded-blob' => __('PHP file with a long encrypted block'),
            'webshell/uploader', 'suspicious/uploader' => __('File uploader without authentication'),
            'suspicious/php-in-uploads' => __('PHP file in an upload folder'),
            'writable/file', 'writable/dir' => __(':kind anyone on the server can change', ['kind' => $kind]),
            'owner/file', 'owner/dir' => __(':kind not owned by the site account', ['kind' => $kind]),
            'exposed/env' => $served ? __('The .env file can be read from the internet') : __('The .env file is in the web folder'),
            'exposed/git' => $served ? __('The .git folder can be read from the internet') : __('The .git folder is in the web folder'),
            'exposed/backup' => $served ? __('A backup or dump file can be downloaded from the internet') : __('A backup or dump file is in the web folder'),
            'exposed/phpinfo' => __('A phpinfo() page shows server details'),
            'outdated/wordpress' => __('The WordPress version is out of security support'),
            'outdated/laravel' => __('The Laravel version is out of security support'),
            'outdated/php' => __('The site is on an old PHP version'),
            'debug/app-debug' => __('Laravel debug mode is on in production'),
            'server/no-2fa' => __('No administrator has two-step verification'),
            'server/firewall-off' => __('The port firewall is off'),
            'server/ssh-root-password' => __('The root user can sign in over SSH with a password'),
            'server/ssh-password' => __('SSH allows password sign-in'),
            'server/waf-missing' => __('The web application firewall (ModSecurity) is not installed'),
            'server/fail2ban-missing' => __('Fail2ban is not installed; panel and SSH sign-ins are not protected'),
            'server/panel-debug' => __('The panel\'s debug mode is on'),
            default => __(self::CHECKS[$this->check] ?? 'Problem').': '.$this->code,
        };
    }

    /**
     * 值得显示在标题旁的详细信息，使用历史遗留文本。
     */
    public function detailText(): ?string
    {
        return match (true) {
            $this->detail === null, $this->detail === 'not served' => null,
            $this->check === 'writable' => __('Permissions :detail', ['detail' => $this->detail]),
            $this->check === 'owner' => __('Owner :detail', ['detail' => $this->detail]),
            $this->check === 'debug' => $this->detail,
            default => $this->detail,
        };
    }

    /**
     * 管理员手动修复服务器发现项的位置。
     */
    public function settingsLink(): ?string
    {
        return match ($this->code) {
            'no-2fa' => route('account.security'),
            'firewall-off' => route('security.index', ['tab' => 'firewall']),
            'ssh-root-password', 'ssh-password' => route('security.index', ['tab' => 'login']),
            'waf-missing', 'fail2ban-missing' => route('components.index', ['tab' => 'other']),
            default => null,
        };
    }

    public function statusLabel(): string
    {
        return match ($this->status) {
            'fixed' => __(self::FIXES[$this->fix_action][1] ?? 'Fixed'),
            'ignored' => __('Ignored'),
            'gone' => __('No longer found'),
            default => __('Open'),
        };
    }
}
