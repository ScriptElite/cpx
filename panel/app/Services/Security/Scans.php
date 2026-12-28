<?php

namespace App\Services\Security;

use App\Enums\SiteStatus;
use App\Jobs\RunSecurityScan;
use App\Models\SecurityFinding;
use App\Models\SecurityScan;
use App\Models\Site;
use App\Models\User;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Services\Agent\AgentUnavailableException;
use App\Services\Components\Components;
use App\Services\Files\FileManager;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * 安全扫描：agent 读取站点的每个文件（安装了 ClamAV 时使用 ClamAV，以及 Cpx
 * 自带的 web shell 特征、权限、所有者、web 根目录下的密钥和备份、
 * 过期软件），面板保存发现的问题。一个问题在多次扫描之间保留其行，
 * 直到被修复、忽略或不再发现。修复通过 agent 执行，且每一项都可撤销：
 * 被隔离的文件会留在站点的回收站中。
 *
 * 服务器扫描还会检查服务器自身的设置（防火墙、SSH、两步登录、
 * 缺少 WAF 和 Fail2ban）。
 */
class Scans
{
    /** 被隔离文件可恢复的时长（agent 的回收站会保留它们）。 */
    public const QUARANTINE_DAYS = 30;

    /** 未解决的严重问题数量的缓存，供菜单使用。 */
    private const ATTENTION_KEY = 'security.attention';

    public function __construct(
        private readonly AgentClient $agent,
        private readonly WebAccess $access,
    ) {}

    /**
     * 将整个服务器或单个站点的扫描加入队列。当相同扫描已在运行时，
     * 改为返回无法启动的原因。
     */
    public function start(?Site $site, string $trigger = 'manual', ?User $by = null): SecurityScan|string
    {
        $running = SecurityScan::running()->where(fn ($q) => $q->where('scope', 'server')->when($site, fn ($q) => $q->orWhere('site_id', $site->id)))->first();
        if ($running !== null) {
            return $running->scope === 'server' ? __('A server scan is running; the results will be here when it finishes.') : __('This site\'s scan is running.');
        }
        $scan = SecurityScan::create([
            'scope' => $site ? 'site' : 'server',
            'site_id' => $site?->id,
            'trigger' => $trigger,
            'user_id' => $by?->id,
            'sites_total' => $site ? 1 : Site::where('status', SiteStatus::Active)->count(),
        ]);
        RunSecurityScan::dispatch($scan);

        return $scan;
    }

    /**
     * 运行已排队的扫描，每次一个站点，以便页面显示进度。
     */
    public function run(SecurityScan $scan): void
    {
        $sites = $scan->scope === 'site'
            ? Site::with('systemUser')->whereKey($scan->site_id)->get()
            : Site::with('systemUser')->where('status', SiteStatus::Active)->orderBy('domain')->get();
        $scan->update(['status' => 'running', 'started_at' => now(), 'sites_total' => $sites->count(), 'sites_done' => 0, 'files' => 0]);
        $errors = [];
        foreach ($sites as $site) {
            try {
                $result = (array) $this->agent->call('scan.run', ['sites' => [$this->spec($site)]], 1800);
                $siteResult = $result['sites'][0] ?? [];
                if (($siteResult['error'] ?? '') !== '') {
                    $errors[] = $site->domain.': '.$siteResult['error'];
                } else {
                    $this->record($scan, $site, $siteResult['findings'] ?? [], true);
                }
                $scan->update(['clamav' => (bool) ($result['clamav'] ?? false), 'files' => $scan->files + (int) ($siteResult['files'] ?? 0)]);
            } catch (AgentUnavailableException $e) {
                $errors[] = __('The server agent cannot be reached.');
                break;
            } catch (AgentException $e) {
                $errors[] = $site->domain.': '.$e->reason;
            }
            $scan->increment('sites_done');
        }
        if ($scan->scope === 'server') {
            $this->checkServer($scan);
        }
        $failed = $errors !== [] && count($errors) >= max(1, $sites->count());
        $scan->update([
            'status' => $failed ? 'failed' : ($errors ? 'partial' : 'succeeded'),
            'error' => $errors ? mb_substr(implode("\n", $errors), 0, 2000) : null,
            'finished_at' => now(),
        ]);
        self::forget();
    }

    /**
     * 扫描刚刚上传到站点的文件（文件管理器会调用此方法）。
     * 返回新的发现；站点的其他内容不变。
     *
     * @param  list<string>  $paths  相对于站点目录
     * @return list<SecurityFinding>
     */
    public function scanUploads(Site $site, array $paths): array
    {
        $site->loadMissing('systemUser');
        try {
            $result = (array) $this->agent->call('scan.files', ['domain' => $site->domain, 'user' => $site->systemUser->name, 'paths' => $paths], 120);
        } catch (AgentException) {
            return [];
        }
        $findings = $result['findings'] ?? [];
        if ($findings === []) {
            return [];
        }
        $scan = SecurityScan::create(['scope' => 'site', 'site_id' => $site->id, 'trigger' => 'upload', 'status' => 'succeeded',
            'sites_total' => 1, 'sites_done' => 1, 'files' => count($paths), 'clamav' => (bool) ($result['clamav'] ?? false),
            'started_at' => now(), 'finished_at' => now()]);
        $rows = $this->record($scan, $site, $findings, false);
        self::forget();

        return $rows;
    }

    /**
     * agent 扫描一个站点所需的信息。
     *
     * @return array<string, string>
     */
    private function spec(Site $site): array
    {
        return array_filter([
            'domain' => $site->domain,
            'user' => $site->systemUser->name,
            'php_version' => $site->php_version,
            'web_root' => $site->web_root,
        ], fn ($v) => $v !== null && $v !== '');
    }

    /**
     * 保留站点的发现：此前见过的问题保留其行（已被忽略的仍保持忽略）；
     * 指定 $complete 时，本次扫描未见的未解决问题会被标记为已消失。
     *
     * @param  list<array<string, mixed>>  $findings
     * @return list<SecurityFinding>
     */
    private function record(SecurityScan $scan, ?Site $site, array $findings, bool $complete, ?string $check = null): array
    {
        $seen = [];
        $rows = [];
        foreach ($findings as $f) {
            // 白名单中的文件（站点对外提供下载的 zip、sql 等）不报告；
            // 此前报告过的，会因为不在本次结果里而标记为已消失。
            if ($site !== null && self::whitelisted($site, (string) ($f['path'] ?? ''), (string) ($f['url'] ?? ''))) {
                continue;
            }
            $fingerprint = self::fingerprint($site?->id, (string) $f['check'], (string) $f['code'], (string) ($f['path'] ?? ''));
            $seen[] = $fingerprint;
            $data = [
                'scan_id' => $scan->id,
                'check' => (string) $f['check'],
                'code' => (string) $f['code'],
                'severity' => (string) $f['severity'],
                'path' => mb_substr((string) ($f['path'] ?? ''), 0, 1000),
                'url' => isset($f['url']) && $f['url'] !== '' ? mb_substr((string) $f['url'], 0, 1000) : null,
                'detail' => isset($f['detail']) && $f['detail'] !== '' ? mb_substr((string) $f['detail'], 0, 300) : null,
                'fixes' => array_values($f['fixes'] ?? []),
                'count' => (int) ($f['count'] ?? 0),
            ];
            $row = SecurityFinding::where('fingerprint', $fingerprint)->where('site_id', $site?->id)->latest('id')->first();
            if ($row === null) {
                $row = SecurityFinding::create($data + ['site_id' => $site?->id, 'fingerprint' => $fingerprint]);
            } else {
                // 已修复的问题再次出现（文件从隔离区恢复、又被修改）时，
                // 重新变为未解决。
                $reopen = in_array($row->status, ['fixed', 'gone'], true) ? ['status' => 'open', 'fix_action' => null, 'fix_data' => null, 'resolved_by' => null, 'resolved_at' => null] : [];
                $row->update($data + $reopen);
            }
            $rows[] = $row;
        }
        if ($complete) {
            SecurityFinding::open()->where('site_id', $site?->id)
                ->when($check, fn ($q) => $q->where('check', $check), fn ($q) => $q->where('check', '!=', 'server'))
                ->whereNotIn('fingerprint', $seen)
                ->update(['status' => 'gone', 'resolved_at' => now()]);
        }

        return $rows;
    }

    public static function fingerprint(?int $siteId, string $check, string $code, string $path): string
    {
        return hash('sha256', ($siteId ?? 0)."\0".$check."\0".$code."\0".$path);
    }

    /**
     * 该路径是否在站点的扫描白名单中。模式按站点目录书写，
     * 可以带也可以不带 web 根目录（public_html/），并支持 * 通配符。
     */
    public static function whitelisted(Site $site, string $path, string $url = ''): bool
    {
        $patterns = $site->scanWhitelist();
        if ($patterns === [] || $path === '') {
            return false;
        }
        $relative = ltrim($path, '/');
        $root = trim((string) ($site->web_root ?: Site::PUBLIC_HTML), '/');
        $candidates = array_filter([
            $relative,
            $root !== '' && str_starts_with($relative, $root.'/') ? mb_substr($relative, mb_strlen($root) + 1) : null,
            $url !== '' ? ltrim($url, '/') : null,
        ]);
        foreach ($patterns as $pattern) {
            foreach ($candidates as $candidate) {
                if (Str::is($pattern, $candidate)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * 服务器自身的设置，作为无站点的发现。
     */
    private function checkServer(SecurityScan $scan): void
    {
        $components = app(Components::class);
        $components->statuses();
        $found = [];
        if (! User::where('is_admin', true)->whereNotNull('two_factor_confirmed_at')->exists()) {
            $found[] = ['no-2fa', 'medium'];
        }
        if (! app(Firewall::class)->enabled()) {
            $found[] = ['firewall-off', 'low'];
        }
        if (! $components->isInstalled('modsecurity')) {
            $found[] = ['waf-missing', 'medium'];
        }
        if (! $components->isInstalled('fail2ban')) {
            $found[] = ['fail2ban-missing', 'medium'];
        }
        if (config('app.debug') && app()->isProduction()) {
            $found[] = ['panel-debug', 'high'];
        }
        try {
            $ssh = app(Ssh::class)->status();
            if ($ssh['installed'] ?? false) {
                if (($ssh['root_login'] ?? '') === 'yes' && ($ssh['password_auth'] ?? false)) {
                    $found[] = ['ssh-root-password', 'high'];
                } elseif ($ssh['password_auth'] ?? false) {
                    $found[] = ['ssh-password', 'low'];
                }
            }
        } catch (AgentException) {
            // 本次未知；此前的 SSH 发现保持原样。
        }
        $this->record($scan, null, array_map(fn ($f) => ['check' => 'server', 'code' => $f[0], 'severity' => $f[1], 'fixes' => []], $found), true, 'server');
    }

    // --- 修复 --------------------------------------------------------

    /**
     * 应用该发现项的一项修复。
     *
     * @throws AgentException
     */
    public function fix(SecurityFinding $finding, string $action, ?User $by): void
    {
        if (! in_array($action, $finding->fixes ?? [], true) || $finding->status !== 'open' || $finding->site === null) {
            return;
        }
        $site = $finding->site->loadMissing('systemUser');
        if ($action === 'deny') {
            $path = (string) $finding->url;
            if (str_ends_with($finding->path, '.git') || $finding->code === 'git') {
                $path = rtrim($path, '/').'/';
            }
            $this->access->deny($site, [$path]);
            $data = ['paths' => [$path]];
        } else {
            $data = (array) $this->agent->call('scan.fix', ['domain' => $site->domain, 'user' => $site->systemUser->name, 'path' => $finding->path, 'action' => $action], config('cpx.agent.job_timeout'));
        }
        $finding->update(['status' => 'fixed', 'fix_action' => $action, 'fix_data' => $data, 'resolved_by' => $by?->id, 'resolved_at' => now()]);
        self::forget();
    }

    /**
     * 撤销修复：文件从隔离区恢复，旧的权限模式或所有者被还原，
     * 路径重新对外提供。
     *
     * @throws AgentException
     */
    public function undo(SecurityFinding $finding): void
    {
        if ($finding->status !== 'fixed' || $finding->site === null) {
            return;
        }
        $site = $finding->site->loadMissing('systemUser');
        $data = $finding->fix_data ?? [];
        match ($finding->fix_action) {
            'quarantine' => ($data['trash_id'] ?? '') !== '' ? app(FileManager::class)->call($site, 'trash.restore', ['ids' => [$data['trash_id']]]) : null,
            'deny' => $this->access->allow($site, $data['paths'] ?? []),
            default => ($data['undo'] ?? []) !== [] ? $this->agent->call('scan.fix', ['domain' => $site->domain, 'user' => $site->systemUser->name, 'path' => $finding->path,
                'action' => $finding->fix_action, 'undo' => $data['undo']], config('cpx.agent.job_timeout')) : null,
        };
        $finding->update(['status' => 'open', 'fix_action' => null, 'fix_data' => null, 'resolved_by' => null, 'resolved_at' => null]);
        self::forget();
    }

    public function ignore(SecurityFinding $finding, ?User $by): void
    {
        if ($finding->status === 'open') {
            $finding->update(['status' => 'ignored', 'resolved_by' => $by?->id, 'resolved_at' => now()]);
            self::forget();
        }
    }

    public function reopen(SecurityFinding $finding): void
    {
        if ($finding->status === 'ignored') {
            $finding->update(['status' => 'open', 'resolved_by' => null, 'resolved_at' => null]);
            self::forget();
        }
    }

    // --- 计数 -------------------------------------------------------

    /**
     * 用户可见的未解决严重和高危发现：菜单与仪表盘会显示它们。
     */
    public static function attentionCount(?User $user = null): int
    {
        if ($user === null || $user->is_admin) {
            return (int) Cache::remember(self::ATTENTION_KEY, 60, fn () => SecurityFinding::open()->whereIn('severity', ['critical', 'high'])->count());
        }

        return SecurityFinding::open()->visibleTo($user)->whereIn('severity', ['critical', 'high'])->count();
    }

    public static function forget(): void
    {
        Cache::forget(self::ATTENTION_KEY);
    }

    public static function message(AgentException $e): string
    {
        return match (true) {
            $e instanceof AgentUnavailableException => __('The server agent cannot be reached.'),
            str_contains($e->reason, 'no longer exists') => __('The file is no longer in place; scan again.'),
            str_contains($e->reason, 'nothing was quarantined') => __('The file could not be quarantined; it may no longer be in place.'),
            default => __('The server could not apply the fix: :reason', ['reason' => $e->reason]),
        };
    }
}
