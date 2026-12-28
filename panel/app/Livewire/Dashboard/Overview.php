<?php

namespace App\Livewire\Dashboard;

use App\Models\AuditEntry;
use App\Models\Backup;
use App\Models\Certificate;
use App\Models\Customer;
use App\Models\Database;
use App\Models\DnsZone;
use App\Models\IpBlock;
use App\Models\LaravelApp;
use App\Models\Mailbox;
use App\Models\MailDomain;
use App\Models\Package;
use App\Models\ResourceLimit;
use App\Models\SecurityScan;
use App\Models\Setting;
use App\Models\Site;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Services\Ai\AiSettings;
use App\Services\Backups\Backups;
use App\Services\Components\SystemPackages;
use App\Services\Customers\DiskQuotas;
use App\Services\Customers\Quotas;
use App\Services\Monitor\Health;
use App\Services\Monitor\LiveStats;
use App\Services\Security\Scans;
use App\Services\Sites\SiteProblems;
use App\Services\Stats\ServerHistory;
use App\Services\Stats\SiteStats;
use App\Services\System\SystemServices;
use App\Services\Updates\Updates;
use App\Support\Bytes;
use App\Support\Num;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Livewire\Component;

/**
 * 管理员概览：服务器的各项检查以及最需要先关注的内容，
 * 然后是实时资源、服务器托管的内容、最繁忙的站点、
 * Laravel 部署和最近的活动。
 */
class Overview extends Component
{
    /** 实时数字取平均值的时间窗口（秒）。 */
    private const WINDOW = 60;

    public function render(AgentClient $agent, LiveStats $stats): View
    {
        $user = auth()->user();
        $online = $agent->ping();
        $snap = null;
        if ($online) {
            try {
                $snap = $stats->snapshot(self::WINDOW);
                LiveStats::rememberAttention($snap);
            } catch (AgentException) {
                $snap = null;
            }
        }

        $day = $this->history('24h');
        $daySum = ServerHistory::summary($day);
        $checks = $this->checks($snap, $user, $online);
        $problems = array_values(array_filter($checks, fn ($c) => $c['problem'] !== null));
        // 站点、部署、计划任务和 worker：先显示访客最先察觉的问题。
        $sites = [];
        foreach (app(SiteProblems::class)->all() as $p) {
            $sites[] = ['tone' => $p['tone'], 'icon' => ['site' => 'globe', 'deploy' => 'rocket', 'cron' => 'calendar-clock', 'queue' => 'layers'][$p['kind']] ?? 'globe', 'problem' => [
                'title' => $p['title'], 'text' => $p['text'], 'ai' => null, 'refresh' => false, 'action' => [$p['action'], url($p['url'])],
            ]];
        }
        usort($sites, fn ($a, $b) => ($a['tone'] === 'crit' ? 0 : 1) <=> ($b['tone'] === 'crit' ? 0 : 1));
        $problems = [...$sites, ...$problems];
        if (! $online) {
            array_unshift($problems, ['tone' => 'crit', 'icon' => 'unplug', 'problem' => [
                'title' => __('The server agent cannot be reached'),
                'text' => __('The panel cannot change anything on the server or read live values. Check it on the server with "systemctl status cpx-agent".'),
                'ai' => __('The panel cannot reach the server agent. Why could that be, and how do I fix it?'),
                'refresh' => true,
            ]]);
        }

        return view('livewire.dashboard.overview', [
            'online' => $online,
            'server' => $this->server($snap),
            'checks' => $checks,
            'problems' => $problems,
            'okCount' => count(array_filter($checks, fn ($c) => ! in_array($c['tone'], ['warn', 'crit'], true))),
            'ai' => $this->ai(),
            'resources' => $snap ? $this->resources($snap, $day, $daySum) : null,
            'inventory' => $this->inventory(),
            'sites' => $snap ? $this->busiestSites($snap) : null,
            'services' => $snap ? $this->services($snap) : null,
            'apps' => $this->apps(),
            // 不显示登录记录：它们会把变更挤出列表。
            'activity' => $user->isFullAdmin() ? AuditEntry::whereNotIn('message', ['Signed in to the panel.', trans('Signed in to the panel.', [], 'en')])
                ->latest('created_at')->latest('id')->limit(6)->get() : null,
        ]);
    }

    /**
     * 某个时间范围的服务器历史数据点，与实时监控一样缓存一分钟。
     *
     * @return list<array<string, mixed>>
     */
    private function history(string $span): array
    {
        $cached = Cache::remember('cpx.server-history.'.$span, 60, fn () => array_map(
            fn (array $p) => ['at' => $p['at']->getTimestamp()] + $p,
            app(ServerHistory::class)->series($span),
        ));

        return array_map(fn (array $p) => ['at' => CarbonImmutable::createFromTimestamp($p['at'], config('cpx.timezone'))] + $p, $cached);
    }

    /**
     * 标题下方的一行：主机名、系统、规格和运行时间。
     *
     * @return array{name: string, os: ?string, cpus: ?int, memory: ?int, uptime: ?int}
     */
    private function server(?array $snap): array
    {
        $os = null;
        $release = @file_get_contents('/etc/os-release');
        if ($release !== false && preg_match('/^PRETTY_NAME="?([^"\n]+)"?$/m', $release, $m)) {
            $os = $m[1];
        }

        return [
            'name' => (string) (Setting::get('server.hostname') ?: gethostname() ?: 'localhost'),
            'os' => $os,
            'cpus' => $snap['server']['cpus'] ?? null,
            'memory' => $snap['server']['memory_total'] ?? null,
            'uptime' => $snap['server']['uptime'] ?? null,
        ];
    }

    /**
     * 每项检查：其色调（ok、warn、crit、info 或 muted）、网格的简短状态、
     * 点击后跳转的位置，以及需要关注时列表下方的一行。
     *
     * @return list<array<string, mixed>>
     */
    private function checks(?array $snap, $user, bool $online = true): array
    {
        $checks = [];
        $add = function (string $icon, string $name, string $tone, string $text, ?string $url, ?array $problem = null) use (&$checks) {
            $checks[] = compact('icon', 'name', 'tone', 'text', 'url', 'problem');
        };

        // 实时监控
        $attention = (int) Cache::get(LiveStats::ATTENTION_KEY, 0);
        if ($attention > 0) {
            $attacked = $snap ? array_values(array_unique(array_filter(array_column(LiveStats::openSuspects($snap), 'target')))) : [];
            $struggling = [];
            foreach ($snap['sites'] ?? [] as $u) {
                if (Health::site($u, 0, false)[1] <= 2 && ! in_array($u['domain'], $attacked, true)) {
                    $struggling[] = $u['domain'];
                }
            }
            $names = array_slice(array_merge($attacked, $struggling), 0, 3);
            $add('activity', __('Live monitor'), $attacked ? 'crit' : 'warn', trans_choice(':count issue|:count issues', $attention), route('monitor.index'), [
                'title' => trans_choice(':count site or attack needs your attention|:count sites or attacks need your attention', $attention),
                'text' => $attacked
                    ? trans_choice('Site under attack: :domains|Sites under attack: :domains', count($attacked), ['domains' => implode(', ', array_slice($attacked, 0, 3))])
                    : ($names ? __('High usage or errors: :domains', ['domains' => implode(', ', $names)]) : __('See Live Monitoring for details.')),
                'ai' => __('Live Monitor shows sites or attacks that need my attention. What is going on, and what should I do?'),
                'action' => [__('Open in Live Monitoring'), route('monitor.index')],
            ]);
        } else {
            $add('activity', __('Live monitor'), 'ok', __('No problems'), route('monitor.index'));
        }

        // 服务
        $down = SystemServices::problems();
        if ($down) {
            $names = collect($down)->pluck('name')->join(', ');
            $url = count($down) === 1 ? route('services.show', $down[0]['unit']) : route('services.index');
            $title = count($down) === 1 ? __(':name is not running', ['name' => $names]) : __(':count service is not running: :names|:count services are not running: :names', ['count' => count($down), 'names' => $names]);
            $add('server-cog', __('Services'), 'crit', trans_choice(':count service is down|:count services are down', count($down)), $url, [
                'title' => $title,
                'text' => __('Sites and mail that use this service may be affected. Open the service to read its log and restart it.'),
                'ai' => __('Some services on the server are not running: :service_names. Why might they have stopped, and how do I fix them?', ['service_names' => $names]),
                'action' => [__('Go to the service'), $url],
            ]);
        } else {
            $add('server-cog', __('Services'), SystemServices::checked() ? 'ok' : 'muted', SystemServices::checked() ? __('All services are running') : __('Not checked yet'), route('services.index'));
        }

        // SSL 证书
        $ssl = Certificate::attentionCount();
        $sslUrl = route('ssl.index', $ssl ? ['status' => 'problem'] : []);
        $add('shield-check', __('SSL certificates'), $ssl ? 'warn' : 'ok', $ssl ? trans_choice(':count certificate needs your attention|:count certificates need your attention', $ssl) : __('No problems'), $sslUrl, $ssl ? [
            'title' => trans_choice(':count certificate needs your attention|:count certificates need your attention', $ssl),
            'text' => __('Some certificates are about to expire or could not be renewed. Once one expires, visitors see a security warning.'),
            'ai' => __('Some SSL certificates need my attention. Which ones, why, and how do I fix them?'),
            'action' => [__('Open certificates'), $sslUrl],
        ] : null);

        // 备份
        $backupProblems = app(Backups::class)->problems();
        if ($backupProblems) {
            $first = $backupProblems[0];
            $add('archive', __('Backups'), $first['level'] === 'crit' ? 'crit' : 'warn', __('Backups have a problem'), route('backups.index'), [
                'title' => count($backupProblems) > 1 ? __(':count backup problems', ['count' => count($backupProblems)]) : __('Backups have a problem'),
                'text' => $first['text'],
                'ai' => __('There is a backup problem: :text Why might it have happened, and how do I fix it?', ['text' => $first['text']]),
                'action' => [__('Go to Backups'), route('backups.index')],
            ]);
        } else {
            $last = Backup::where('scope', 'server')->usable()->latest('finished_at')->value('finished_at');
            $add('archive', __('Backups'), $last ? 'ok' : 'muted', $last ? __('Last server backup :when', ['when' => Carbon::parse($last)->diffForHumans()]) : __('No server backups yet'), route('backups.index'));
        }

        // 安全扫描
        $findings = Scans::attentionCount();
        $scanUrl = route('security.index', ['tab' => 'scan']);
        if ($findings) {
            $add('shield-alert', __('Security scan'), 'crit', trans_choice('There is :count serious security finding|There are :count serious security findings', $findings), $scanUrl, [
                'title' => trans_choice('There is :count serious security finding|There are :count serious security findings', $findings),
                'text' => __('The scan found malware or a vulnerability. Review the findings and quarantine them.'),
                'ai' => __('The security scan has serious findings. Which ones, how dangerous are they, and how do I fix them?'),
                'action' => [__('Open findings'), $scanUrl],
            ]);
        } else {
            $lastScan = SecurityScan::where('scope', 'server')->whereNotNull('finished_at')->latest('id')->value('finished_at');
            $add('shield-alert', __('Security scan'), $lastScan ? 'ok' : 'muted', $lastScan ? __('No serious findings · :when', ['when' => Carbon::parse($lastScan)->diffForHumans()]) : __('No scan has run yet'), $scanUrl);
        }

        // 磁盘空间
        $disk = ServerHistory::disk();
        $diskUrl = route('monitor.index', ['tab' => 'system']);
        if ($disk === null) {
            $add('hard-drive', __('Disk space'), 'muted', __('Not measured'), $diskUrl);
        } else {
            [$used, $total] = $disk;
            $ratio = $used / $total;
            $tone = $ratio >= 0.97 ? 'crit' : ($ratio >= 0.9 ? 'warn' : 'ok');
            $free = Bytes::format(max(0, $total - $used));
            $add('hard-drive', __('Disk space'), $tone, __(':percent full · :free free', ['percent' => Num::percent(round($ratio * 100)), 'free' => $free]), $diskUrl, $tone === 'ok' ? null : [
                'title' => __('Disk space is running low'),
                'text' => __('Only :free left. When the disk is full, sites, databases and mail can no longer write.', ['free' => $free]),
                'ai' => __('The server\'s disk is almost full. What takes up the space, and what can I safely clean up?'),
                'action' => [__('See resources'), $diskUrl],
            ]);
        }

        // 客户套餐
        $quota = app(Quotas::class)->attentionCount();
        $diskQuotas = app(DiskQuotas::class);
        $full = $diskQuotas->fullCustomers();
        $serverUrl = route('settings.server');
        if ($full->isNotEmpty()) {
            $url = $full->count() === 1 ? route('customers.show', $full->first()) : route('customers.index');
            $add('users', __('Customer packages'), 'crit', trans_choice(':count customer\'s disk is full|:count customers\' disks are full', $full->count()), $url, [
                'title' => $full->count() === 1
                    ? __(':name has used up their disk quota', ['name' => $full->first()->displayName()])
                    : trans_choice(':count customer has used up their disk quota|:count customers have used up their disk quota', $full->count()),
                'text' => $full->count() === 1
                    ? __('Nothing can be written to the customer\'s files (uploads, FTP, sites) and their incoming mail is held back. You can ask them to free up space or raise their disk limit.')
                    : __('Nothing can be written to these customers\' files (uploads, FTP, sites) and their incoming mail is held back. You can ask them to free up space or raise their disk limit.'),
                'ai' => null,
                'action' => [__('Go to the customer'), $url],
            ]);
        } elseif ($diskQuotas->broken()) {
            $add('users', __('Customer packages'), 'warn', __('Disk quotas are not working'), $serverUrl, [
                'title' => __('Disk quotas are not working'),
                'text' => __('File system quotas went off, so customers can use more disk space than their plan allows. Cpx tries to turn them on again every 5 minutes.'),
                'ai' => null,
                'action' => [__('Go to server settings'), $serverUrl],
            ]);
        } else {
            $add('users', __('Customer packages'), $quota ? 'warn' : 'ok', $quota ? trans_choice(':count customer near the limit|:count customers near the limit', $quota) : trans_choice(':count customer|:count customers', Customer::count()), route('customers.index'), $quota ? [
                'title' => trans_choice(':count customer is close to or over a plan limit|:count customers are close to or over a plan limit', $quota),
                'text' => __('A customer over the limit cannot add sites, mailboxes or databases. Upgrade their package or talk to the customer.'),
                'ai' => null,
                'action' => [__('Go to Customers'), route('customers.index')],
            ] : null);
        }

        // 你的账户
        $twoFactor = $user->hasTwoFactor();
        $add('key-round', __('Your account'), $twoFactor ? 'ok' : 'info', $twoFactor ? __('Two-step verification is on') : __('Two-step verification is off'), route('account.security'));

        // 更新：先是 Cpx 自身，然后是 Ubuntu 的软件包。
        $notices = app(Updates::class)->notices();
        $updatesUrl = $user->isFullAdmin() ? route('settings.updates') : null;
        $warn = collect($notices)->firstWhere('level', 'warn');
        $system = $online ? app(SystemPackages::class)->summary() : null;
        $systemUrl = route('components.index', ['tab' => 'packages']);
        if ($warn) {
            $add('refresh-cw', __('Updates'), 'warn', $notices[0]['text'], $updatesUrl, [
                'title' => $warn['text'],
                'text' => __('The panel stayed on the running version. See Updates for details.'),
                'ai' => null,
                'action' => $updatesUrl ? [__('Go to Updates'), $updatesUrl] : null,
            ]);
        } elseif ($system !== null && ($system['reboot'] || $system['security'] > 0)) {
            $title = match (true) {
                $system['reboot'] && $system['security'] > 0 => trans_choice('The server needs a restart and :count security update is waiting|The server needs a restart and :count security updates are waiting', $system['security']),
                $system['reboot'] => __('The server needs a restart'),
                default => trans_choice(':count system security update is waiting|:count system security updates are waiting', $system['security']),
            };
            $add('refresh-cw', __('Updates'), 'warn', $system['reboot'] ? __('Restart needed') : trans_choice(':count security update|:count security updates', $system['security']), $systemUrl, [
                'title' => $title,
                'text' => $system['reboot']
                    ? __('The updated packages (:packages) take effect only after the server restarts. At a convenient time, restart it from Software → System updates.', ['packages' => implode(', ', array_slice($system['reboot_packages'], 0, 3)) ?: __('kernel')])
                    : ($system['auto']
                        ? __('The system installs these by itself every day; to install them now, go to System updates.')
                        : __('Automatic security updates are off, so these wait until you install them.')),
                'ai' => null,
                'action' => [__('Go to system updates'), $systemUrl],
            ]);
        } elseif ($notices) {
            $add('refresh-cw', __('Updates'), 'info', $notices[0]['text'], $updatesUrl);
        } elseif ($system !== null && $system['updates'] > 0) {
            $add('refresh-cw', __('Updates'), 'info', trans_choice(':count system update available|:count system updates available', $system['updates']), $systemUrl);
        } else {
            $add('refresh-cw', __('Updates'), 'ok', $system !== null ? __('Cpx :version · System up to date', ['version' => config('cpx.version')]) : 'Cpx '.config('cpx.version'), $updatesUrl);
        }

        foreach ($checks as &$c) {
            if ($c['problem'] !== null) {
                $c['problem'] += ['refresh' => false, 'action' => null];
            }
        }

        return $checks;
    }

    /**
     * 最近 AI 自行执行的操作，用于那一行 AI 信息。
     *
     * @return array{enabled: bool, count: int, last: ?IpBlock}
     */
    private function ai(): array
    {
        $blocks = IpBlock::where('source', 'ai')->where('created_at', '>=', now()->subDay());

        return [
            'enabled' => app(AiSettings::class)->enabled(),
            'count' => (clone $blocks)->count(),
            'last' => $blocks->latest('id')->first(),
        ];
    }

    /**
     * 四个资源卡片：当前值，并以过去 24 小时作为迷你走势图。
     *
     * @return array<string, mixed>
     */
    private function resources(array $snap, array $day, array $daySum): array
    {
        $srv = $snap['server'];
        $disk = ServerHistory::disk();
        $daysLeft = null;
        if ($disk !== null) {
            $month = array_values(array_filter($this->history('30d'), fn ($p) => $p['disk_used'] !== null));
            if (count($month) > 1) {
                $first = $month[0];
                $last = end($month);
                $days = $first['at']->diffInHours($last['at']) / 24;
                $growth = $days >= 1 ? ($last['disk_used'] - $first['disk_used']) / $days : 0;
                $daysLeft = $growth > 0 ? (int) floor(($disk[1] - $disk[0]) / $growth) : null;
            }
        }

        return [
            'cpu' => (float) $srv['cpu'],
            'load' => $srv['load'] ?? [0, 0, 0],
            'memory' => (int) $srv['memory'],
            'memory_total' => (int) $srv['memory_total'],
            'net_tx' => (float) ($srv['net_tx'] ?? 0),
            'net_rx' => (float) ($srv['net_rx'] ?? 0),
            'disk' => $disk,
            'days_left' => $daysLeft,
            'day' => count($day) > 1 ? [
                'cpu' => array_column($day, 'cpu'),
                'memory' => array_column($day, 'memory'),
                'net' => array_column($day, 'net_tx'),
                'summary' => $daySum,
            ] : null,
        ];
    }

    /**
     * 服务器托管的内容，每项附一行说明。
     *
     * @return list<array<string, mixed>>
     */
    private function inventory(): array
    {
        $month = app(SiteStats::class)->thisMonth();
        $monthBytes = array_sum(array_column($month, 'bytes'));
        $apps = LaravelApp::whereNull('preview_of_id')->count();
        $appAttention = $apps ? LaravelApp::attentionCount() : 0;
        $servers = Database::query()->selectRaw('server, count(*) as n')->groupBy('server')->orderByDesc('n')->pluck('n', 'server');
        $serverNames = ['mysql' => 'MySQL', 'mariadb' => 'MariaDB', 'postgresql' => 'PostgreSQL'];
        $quota = app(Quotas::class)->attentionCount();

        return [
            ['icon' => 'globe', 'name' => __('Sites'), 'count' => Site::count(), 'url' => route('sites.index', $monthBytes ? ['sort' => 'traffic'] : []),
                'note' => $monthBytes ? __(':bytes traffic this month', ['bytes' => Bytes::format($monthBytes)]) : __('No traffic this month'), 'tone' => null],
            ['icon' => 'layers', 'name' => 'Laravel', 'count' => $apps, 'url' => route('laravel.index'),
                'note' => $appAttention ? trans_choice(':count with a problem|:count with problems', $appAttention) : ($apps ? __('No problems') : __('No applications yet')), 'tone' => $appAttention ? 'warn' : null],
            ['icon' => 'network', 'name' => __('Domains'), 'count' => DnsZone::count(), 'url' => route('dns.index'), 'note' => __('DNS on this server'), 'tone' => null],
            ['icon' => 'mail', 'name' => __('Mailboxes'), 'count' => Mailbox::count(), 'url' => route('mail.index'),
                'note' => trans_choice(':count mail domain|:count mail domains', MailDomain::count()), 'tone' => null],
            ['icon' => 'database', 'name' => __('Databases'), 'count' => (int) $servers->sum(), 'url' => route('databases.index'),
                'note' => $servers->isEmpty() ? __('No databases yet') : $servers->map(fn ($n, $s) => ($serverNames[$s] ?? $s).' '.$n)->join(', '), 'tone' => null],
            ['icon' => 'users', 'name' => __('Customers'), 'count' => Customer::count(), 'url' => route('customers.index'),
                'note' => $quota ? trans_choice(':count customer near the limit|:count customers near the limit', $quota) : trans_choice(':count package|:count packages', Package::count()), 'tone' => $quota ? 'warn' : null],
        ];
    }

    /**
     * 当前使用最多的五个站点，状态最差的在前。
     *
     * @return list<array<string, mixed>>
     */
    private function busiestSites(array $snap): array
    {
        $sites = Site::all()->keyBy('domain');
        $limited = ResourceLimit::active()->pluck('site_id')->flip();
        $attackers = array_count_values(array_filter(array_column(LiveStats::openSuspects($snap), 'target')));
        $rows = [];
        foreach ($snap['sites'] ?? [] as $u) {
            $site = $sites[$u['domain']] ?? null;
            if ($site === null) {
                continue;
            }
            [$badges, $rank] = Health::site($u, $attackers[$u['domain']] ?? 0, isset($limited[$site->id]));
            $rows[] = ['site' => $site, 'u' => $u, 'badge' => $badges[0], 'rank' => $rank];
        }
        usort($rows, fn ($a, $b) => [$a['rank'] > 2, -$a['u']['cpu']] <=> [$b['rank'] > 2, -$b['u']['cpu']]);

        return array_slice($rows, 0, 5);
    }

    /**
     * 当前运行的共享服务和 Cpx 服务，及其内存占用。
     *
     * @return array{list: list<array<string, mixed>>, down: list<array<string, mixed>>}
     */
    private function services(array $snap): array
    {
        $list = array_values(array_filter($snap['services'] ?? [], fn ($s) => in_array($s['group'] ?? '', ['shared', 'cpx'], true)));
        usort($list, fn ($a, $b) => [($a['group'] ?? '') === 'cpx', $a['name']] <=> [($b['group'] ?? '') === 'cpx', $b['name']]);

        return ['list' => array_slice($list, 0, 9), 'more' => max(0, count($list) - 9), 'down' => SystemServices::problems()];
    }

    /**
     * 按最近部署时间排列的 Laravel 应用，最新的在前。
     *
     * @return Collection<int, LaravelApp>
     */
    private function apps()
    {
        return LaravelApp::whereNull('preview_of_id')->with('site', 'latestDeployment')->get()
            ->sortByDesc(fn (LaravelApp $app) => $app->latestDeployment?->created_at?->getTimestamp() ?? 0)
            ->take(4)->values();
    }
}
