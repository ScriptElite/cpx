<?php

namespace App\Livewire\Monitor;

use App\Models\IpBlock;
use App\Models\MonitorSample;
use App\Models\ResourceLimit;
use App\Models\Site;
use App\Services\Agent\AgentException;
use App\Services\Agent\AgentUnavailableException;
use App\Services\Monitor\Health;
use App\Services\Monitor\IpBlocks;
use App\Services\Monitor\LiveStats;
use App\Services\Monitor\MailQueue;
use App\Services\Monitor\MonitorException;
use App\Services\Monitor\ResourceLimits;
use App\Services\Stats\ServerHistory;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * 实时监控：哪个站点在使用 CPU、内存、PHP 工作进程、数据库、
 * 磁盘和邮件，哪个正在遭受攻击，邮件队列中有什么在等待，
 * 以及系统服务在使用什么；并提供一键干预。
 */
#[Layout('components.layouts.app')]
#[Title('Live Monitor · Cpx')]
class LiveMonitor extends Component
{
    public const TABS = ['sites' => 'Sites', 'attacks' => 'Attacks', 'mail' => 'Mail queue', 'system' => 'System'];

    /** 范围 => [标签, agent 取平均的秒数]。 */
    public const RANGES = ['now' => ['Now', 10], '5m' => ['Last 5 minutes', 300], '1h' => ['Last hour', 3600], '24h' => ['Last 24 hours', 86400]];

    /** 限额表单的选项；0 表示资源不设限。 */
    public const CPU_CHOICES = [0 => 'Unlimited', 25 => '25%', 50 => '50%', 100 => '100%', 200 => '200%'];

    public const MEMORY_CHOICES = [0 => 'Unlimited', 256 => '256 MB', 512 => '512 MB', 1024 => '1 GB', 2048 => '2 GB'];

    public const PHP_CHOICES = [0 => 'Unlimited', 2 => '2 workers', 4 => '4 workers', 6 => '6 workers'];

    #[Url(except: 'sites')]
    public string $tab = 'sites';

    #[Url(as: 'range', except: 'now')]
    public string $range = 'now';

    #[Url(as: 'q', except: '')]
    public string $search = '';

    /** 系统标签页的历史范围（ServerHistory::RANGES）。 */
    #[Url(as: 'history', except: '24h')]
    public string $span = '24h';

    /** 当前打开干预对话框的站点。 */
    public ?int $siteId = null;

    public bool $acting = false;

    /** @var array{cpu: int, memory: int, php: int, minutes: int} */
    public array $limit = ['cpu' => 100, 'memory' => 0, 'php' => 0, 'minutes' => 30];

    public int $attackMinutes = 60;

    public bool $blocking = false;

    /** @var array{address: string, minutes: int, reason: string, site: int|null, kind: string|null} */
    public array $block = ['address' => '', 'minutes' => 60, 'reason' => '', 'site' => null, 'kind' => null];

    public ?string $actionError = null;

    public function mount(): void
    {
        if (! isset(self::TABS[$this->tab])) {
            $this->tab = 'sites';
        }
        if (! isset(self::RANGES[$this->range])) {
            $this->range = 'now';
        }
    }

    public function updatedRange(): void
    {
        if (! isset(self::RANGES[$this->range])) {
            $this->range = 'now';
        }
    }

    public function setTab(string $tab): void
    {
        if (isset(self::TABS[$tab])) {
            $this->tab = $tab;
        }
    }

    // --- 站点对话框 -------------------------------------------------

    public function open(int $siteId): void
    {
        $site = Site::find($siteId);
        if ($site === null) {
            return;
        }
        $this->siteId = $site->id;
        $current = $site->activeLimit();
        $this->limit = [
            'cpu' => $current->cpu ?? 100,
            'memory' => $current->memory_mb ?? 0,
            'php' => $current->php_workers ?? 0,
            'minutes' => 30,
        ];
        $this->actionError = null;
        $this->acting = true;
    }

    public function close(): void
    {
        $this->acting = false;
        $this->siteId = null;
    }

    public function applyLimit(ResourceLimits $limits): void
    {
        $site = Site::find($this->siteId);
        if ($site === null) {
            return;
        }
        $cpu = (int) $this->limit['cpu'];
        $memory = (int) $this->limit['memory'];
        $php = (int) $this->limit['php'];
        $minutes = (int) $this->limit['minutes'];
        if (! isset(self::CPU_CHOICES[$cpu], self::MEMORY_CHOICES[$memory], self::PHP_CHOICES[$php], ResourceLimits::DURATIONS[$minutes])) {
            return;
        }
        $previous = $site->activeLimit();
        try {
            $limit = $limits->apply($site, $cpu, $memory, $php, $minutes, by: auth()->user());
        } catch (MonitorException $e) {
            $this->actionError = $e->getMessage();

            return;
        } catch (AgentException $e) {
            $this->actionError = self::agentMessage($e);

            return;
        }
        $this->actionError = null;
        $this->dispatch('toast',
            message: __(':domain limited for :duration: :summary.', ['domain' => $site->domain, 'duration' => __(ResourceLimits::DURATIONS[$minutes]), 'summary' => $limit->summary()]),
            source: $this->getId(),
            undo: $previous === null ? ['method' => 'liftLimit', 'args' => [$limit->id]] : null,
        );
    }

    public function liftLimit(int $id, ResourceLimits $limits): void
    {
        $limit = ResourceLimit::with('site')->find($id);
        if ($limit === null || ! $limit->isActive()) {
            return;
        }
        try {
            $limits->lift($limit);
        } catch (AgentException $e) {
            $this->actionError = self::agentMessage($e);

            return;
        }
        $this->dispatch('toast', message: __('Limit removed for :domain.', ['domain' => $limit->site->domain]));
    }

    public function restartPhp(ResourceLimits $limits): void
    {
        $site = Site::find($this->siteId);
        if ($site === null) {
            return;
        }
        try {
            $n = $limits->restartPhp($site);
        } catch (AgentException $e) {
            $this->actionError = self::agentMessage($e);

            return;
        }
        $this->actionError = null;
        $this->dispatch('toast', message: $n > 0
            ? __(':n PHP worker stopped for :domain; new requests are answered by new workers.|:n PHP workers stopped for :domain; new requests are answered by new workers.', ['domain' => $site->domain, 'n' => $n])
            : __(':domain was not running any PHP workers; there is nothing to restart.', ['domain' => $site->domain]));
    }

    /**
     * 封禁所有正在攻击当前打开站点的地址。
     */
    public function blockAttackers(IpBlocks $blocks, LiveStats $stats): void
    {
        $site = Site::find($this->siteId);
        if ($site === null || ! isset(IpBlocks::DURATIONS[$this->attackMinutes])) {
            return;
        }
        try {
            $ids = [];
            foreach (self::attackers(LiveStats::openSuspects($stats->snapshot(10)), $site->domain) as $a) {
                $ids[] = $blocks->block($a['ip'], $this->attackMinutes, implode(', ', $a['rules']), $site, $a['kind'], auth()->user(), protect: [(string) request()->ip()])->id;
            }
        } catch (MonitorException $e) {
            $this->actionError = $e->getMessage();

            return;
        } catch (AgentException $e) {
            $this->actionError = self::agentMessage($e);

            return;
        }
        if ($ids === []) {
            $this->dispatch('toast', message: __('There are no attacking addresses left to block.'));

            return;
        }
        $this->actionError = null;
        $this->dispatch('toast',
            message: $this->attackMinutes === 0
                ? __(':ids address blocked permanently.|:ids addresses blocked permanently.', ['ids' => count($ids)])
                : __(':ids address blocked :durations.|:ids addresses blocked :durations.', ['ids' => count($ids), 'durations' => IpBlocks::DURATIONS[$this->attackMinutes]]),
            source: $this->getId(),
            undo: ['method' => 'unblockMany', 'args' => [$ids]],
        );
    }

    // --- 封禁 --------------------------------------------------------

    public function openBlock(string $address = '', ?int $site = null, ?string $kind = null, string $reason = ''): void
    {
        $this->block = ['address' => $address, 'minutes' => 60, 'reason' => $reason, 'site' => $site, 'kind' => $kind];
        $this->resetValidation();
        // 一次只显示一个对话框：封禁对话框会替换站点的对话框。
        $this->acting = false;
        $this->blocking = true;
    }

    public function saveBlock(IpBlocks $blocks): void
    {
        $this->validate([
            'block.address' => ['required', 'string', 'max:64'],
            'block.minutes' => ['required', 'integer', 'in:'.implode(',', array_keys(IpBlocks::DURATIONS))],
            'block.reason' => ['nullable', 'string', 'max:200'],
        ], [], ['block.address' => 'address', 'block.reason' => 'reason']);
        $site = $this->block['site'] ? Site::find($this->block['site']) : null;
        try {
            $b = $blocks->block((string) $this->block['address'], (int) $this->block['minutes'], trim((string) $this->block['reason']), $site,
                $this->block['kind'], auth()->user(), protect: [(string) request()->ip()]);
        } catch (MonitorException $e) {
            $this->addError('block.address', $e->getMessage());

            return;
        } catch (AgentException $e) {
            $this->addError('block.address', self::agentMessage($e));

            return;
        }
        $this->blocking = false;
        $this->dispatch('toast',
            message: $b->expires_at
                ? __(':address blocked for :duration.', ['address' => $b->address, 'duration' => IpBlocks::DURATIONS[(int) $this->block['minutes']]])
                : __(':address blocked permanently.', ['address' => $b->address]),
            source: $this->getId(),
            undo: ['method' => 'unblock', 'args' => [$b->id]],
        );
    }

    public function unblock(int $id, IpBlocks $blocks): void
    {
        $this->unblockMany([$id], $blocks);
    }

    /**
     * @param  list<int>  $ids
     */
    public function unblockMany(array $ids, IpBlocks $blocks): void
    {
        $done = [];
        foreach (IpBlock::whereKey(array_map('intval', $ids))->get() as $b) {
            try {
                $blocks->unblock($b);
                $done[$b->id] = $b->address;
            } catch (AgentException $e) {
                $this->actionError = self::agentMessage($e);
            }
        }
        if ($done !== []) {
            $this->dispatch('toast',
                message: count($done) === 1 ? __(':done unblocked.', ['done' => reset($done)]) : __(':done address unblocked.|:done addresses unblocked.', ['done' => count($done)]),
                source: $this->getId(),
                undo: ['method' => 'reblockMany', 'args' => [array_keys($done)]],
            );
        }
    }

    /**
     * 撤销 unblockMany()：每个封禁按其剩余时间恢复。
     *
     * @param  list<int>  $ids
     */
    public function reblockMany(array $ids, IpBlocks $blocks): void
    {
        foreach (IpBlock::whereKey(array_map('intval', $ids))->get() as $b) {
            try {
                $blocks->reblock($b);
            } catch (MonitorException $e) {
                $this->actionError = $e->getMessage();
            } catch (AgentException $e) {
                $this->actionError = self::agentMessage($e);
            }
        }
    }

    // --- 邮件队列 ----------------------------------------------------

    public function flushQueue(MailQueue $queue): void
    {
        try {
            $queue->flush();
        } catch (AgentException $e) {
            $this->actionError = self::agentMessage($e);

            return;
        }
        $this->dispatch('toast', message: __('Retrying the waiting messages.'));
    }

    public function hold(string $domain, MailQueue $queue): void
    {
        try {
            $n = $queue->hold($domain);
        } catch (AgentException $e) {
            $this->actionError = self::agentMessage($e);

            return;
        }
        $name = $domain === '' ? __('Bounced messages') : $domain;
        $this->dispatch('toast', message: __(':name: :n message put on hold.|:name: :n messages put on hold.', ['name' => $name, 'n' => $n]), source: $this->getId(),
            undo: $n > 0 ? ['method' => 'release', 'args' => [$domain]] : null);
    }

    public function release(string $domain, MailQueue $queue): void
    {
        try {
            $n = $queue->release($domain);
        } catch (AgentException $e) {
            $this->actionError = self::agentMessage($e);

            return;
        }
        $name = $domain === '' ? __('Bounced messages') : $domain;
        $this->dispatch('toast', message: __(':name: :n message released.|:name: :n messages released.', ['name' => $name, 'n' => $n]));
    }

    // --- 渲染 --------------------------------------------------------

    public static function agentMessage(AgentException $e): string
    {
        return $e instanceof AgentUnavailableException
            ? __('The server agent cannot be reached. Check it on the server with "systemctl status cpx-agent".')
            : $e->reason;
    }

    /**
     * @param  array<string, mixed>  $s  monitor.live 中的一个可疑项
     */
    public static function ruleLabel(array $s): string
    {
        return match ($s['kind']) {
            'flood' => __('Request flood'),
            'login' => __('Sign-in attempt').(($s['detail'] ?? '') !== '' ? ' · '.$s['detail'] : ''),
            'scan' => __('Scanning (404)'),
            'mail' => __('Mail sign-in attempt').(($s['detail'] ?? '') !== '' ? ' · '.strtoupper($s['detail']) : ''),
            'ssh' => __('SSH sign-in attempt'),
            default => $s['kind'],
        };
    }

    /**
     * 正在攻击某个站点的未处理可疑项，每个地址一条。
     *
     * @param  list<array<string, mixed>>  $open
     * @return list<array{ip: string, kind: string, rules: list<string>, count: int}>
     */
    public static function attackers(array $open, string $domain): array
    {
        $by = [];
        foreach ($open as $s) {
            if ($s['target'] !== $domain) {
                continue;
            }
            $a = $by[$s['ip']] ??= ['ip' => $s['ip'], 'kind' => $s['kind'], 'rules' => [], 'count' => 0];
            $a['rules'][] = self::ruleLabel($s);
            $a['count'] = max($a['count'], (int) $s['count']);
            $by[$s['ip']] = $a;
        }
        usort($by, fn ($a, $b) => $b['count'] <=> $a['count']);

        return $by;
    }

    /**
     * 按地址和目标合并后的可疑项，因此一个地址在一个站点上
     * 触发两条规则只占一行；最繁忙的在前。
     *
     * @param  list<array<string, mixed>>  $suspects
     * @return list<array<string, mixed>>
     */
    public static function suspectRows(array $suspects): array
    {
        $rows = [];
        foreach ($suspects as $s) {
            $key = $s['ip'].'|'.$s['target'];
            $r = $rows[$key] ?? ['ip' => $s['ip'], 'target' => $s['target'], 'kind' => $s['kind'], 'rules' => [], 'count' => 0, 'peak' => 0, 'since' => $s['since']];
            $r['rules'][] = self::ruleLabel($s);
            $r['count'] = max($r['count'], (int) $s['count']);
            $r['peak'] = max($r['peak'], (int) $s['peak']);
            $r['since'] = min($r['since'], $s['since']);
            $rows[$key] = $r;
        }
        usort($rows, fn ($a, $b) => [$b['count'] > 0, $b['peak']] <=> [$a['count'] > 0, $a['peak']]);

        return $rows;
    }

    public function render(LiveStats $stats, MailQueue $queue): View
    {
        [, $window] = self::RANGES[$this->range];
        $long = $window > 600;
        $siteModel = $this->acting ? Site::find($this->siteId) : null;

        $snap = null;
        $error = null;
        try {
            $snap = $stats->snapshot($long ? 10 : $window, $siteModel && ! $long ? $siteModel->domain : null);
            LiveStats::rememberAttention($snap);
        } catch (AgentException $e) {
            $error = self::agentMessage($e);
        }

        $sites = Site::with('systemUser')->get()->keyBy('domain');
        $limits = ResourceLimit::active()->get()->keyBy('site_id');
        $blocks = IpBlock::active()->with('site', 'user')->latest('id')->get();
        $open = $snap ? LiveStats::openSuspects($snap) : [];
        $attackers = array_count_values(array_filter(array_column($open, 'target')));

        $history = $long && $siteModel ? $this->historyFromSamples($siteModel, $window) : ($snap['history'] ?? []);
        $averages = $long ? $this->averages($window) : [];

        $rows = [];
        foreach ($snap['sites'] ?? [] as $u) {
            $site = $sites[$u['domain']] ?? null;
            if ($site === null) {
                continue;
            }
            if ($this->search !== '' && ! str_contains($u['domain'], mb_strtolower(trim($this->search)))) {
                continue;
            }
            [$badges, $rank] = Health::site($u, $attackers[$u['domain']] ?? 0, isset($limits[$site->id]));
            if ($long) {
                $a = $averages[$site->id] ?? null;
                $u = array_replace($u, [
                    'cpu' => (float) ($a->cpu ?? 0), 'memory' => (int) ($a->memory ?? 0), 'io' => (float) ($a->io ?? 0),
                    'requests' => (float) ($a->requests ?? 0), 'mail_per_hour' => (float) ($a->mail_per_hour ?? 0),
                ]);
                $u['php']['busy'] = (float) ($a->php_busy ?? 0);
                $u['db']['active'] = (float) ($a->db_active ?? 0);
            }
            $rows[] = ['site' => $site, 'u' => $u, 'badges' => $badges, 'rank' => $rank, 'limit' => $limits[$site->id] ?? null];
        }
        usort($rows, fn ($a, $b) => [$a['rank'], -$a['u']['cpu']] <=> [$b['rank'], -$b['u']['cpu']]);

        $current = null;
        if ($siteModel !== null) {
            foreach ($snap['sites'] ?? [] as $u) {
                if ($u['domain'] === $siteModel->domain) {
                    $current = $u;
                }
            }
        }

        $server = null;
        if ($this->tab === 'system') {
            if (! isset(ServerHistory::RANGES[$this->span])) {
                $this->span = '24h';
            }
            // 以普通值缓存：缓存不会反序列化对象。
            $cached = Cache::remember('cpx.server-history.'.$this->span, 60, fn () => array_map(
                fn (array $p) => ['at' => $p['at']->getTimestamp()] + $p,
                app(ServerHistory::class)->series($this->span),
            ));
            $points = array_map(fn (array $p) => ['at' => CarbonImmutable::createFromTimestamp($p['at'], config('cpx.timezone'))] + $p, $cached);
            $server = ['points' => $points, 'summary' => ServerHistory::summary($points)];
        }

        $mail = null;
        $mailError = null;
        if ($this->tab === 'mail') {
            try {
                $mail = $queue->get();
            } catch (AgentException $e) {
                $mailError = self::agentMessage($e);
            }
        }

        return view('livewire.monitor.index', [
            'snap' => $snap,
            'error' => $error,
            'rows' => $rows,
            'accounts' => $snap['accounts'] ?? [],
            'suspects' => self::suspectRows($snap['suspects'] ?? []),
            'openCount' => count(self::suspectRows($open)),
            'blocks' => $blocks,
            'sitesByDomain' => $sites,
            'site' => $siteModel,
            'current' => $current,
            'currentLimit' => $siteModel ? ($limits[$siteModel->id] ?? null) : null,
            'siteAttackers' => $siteModel ? self::attackers($open, $siteModel->domain) : [],
            'history' => $history,
            'long' => $long,
            'mail' => $mail,
            'mailError' => $mailError,
            'server' => $server,
            'poll' => match (true) {
                $this->blocking => null,
                $this->acting, $this->tab === 'mail' => '5s',
                $long => '60s',
                default => '2s',
            },
        ]);
    }

    /**
     * 每个站点在该时间窗口内的平均值，取自每分钟的历史数据。
     *
     * @return array<int, object>
     */
    private function averages(int $window): array
    {
        return MonitorSample::query()
            ->whereNotNull('site_id')
            ->where('recorded_at', '>=', now()->subSeconds($window))
            ->groupBy('site_id')
            ->select('site_id', DB::raw('avg(cpu) as cpu'), DB::raw('avg(memory) as memory'), DB::raw('avg(io) as io'),
                DB::raw('avg(requests) as requests'), DB::raw('avg(php_busy) as php_busy'), DB::raw('avg(db_active) as db_active'),
                DB::raw('avg(mail_per_hour) as mail_per_hour'))
            ->get()->keyBy('site_id')->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function historyFromSamples(Site $site, int $window): array
    {
        $rows = MonitorSample::where('site_id', $site->id)->where('recorded_at', '>=', now()->subSeconds($window))->orderBy('recorded_at')->get();
        $step = max(1, (int) ceil($rows->count() / 150));

        return $rows->chunk($step)->map(fn ($c) => [
            'at' => $c->last()->recorded_at->toIso8601String(),
            'cpu' => round((float) $c->avg('cpu'), 1),
            'requests' => round((float) $c->avg('requests'), 2),
        ])->values()->all();
    }
}
