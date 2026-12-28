<?php

namespace App\Services\Sites;

use App\Models\CronJob;
use App\Models\Site;
use App\Models\SystemUser;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Services\Customers\Quotas;
use Cron\CronExpression;
use Illuminate\Support\Carbon;

/**
 * 计划任务：站点的 cron 任务。面板保存这些任务；agent 以站点用户
 * 身份将其写入 /etc/cron.d，并加上包装，使每次运行有时间上限、
 * 不会自我重叠，且保留其输出。
 *
 * 被暂停客户的任务会保留，但以暂停状态下发。
 */
class CronJobs
{
    /** 连续失败达到此次数即为问题（通知 → 计划任务）。 */
    public const FAILURES = 3;

    /** 任务可选的时间上限：秒数 => 标签。 */
    public const TIMEOUTS = [300 => '5 minutes', 900 => '15 minutes', 3600 => '1 hour', 21600 => '6 hours', 86400 => '24 hours'];

    public const MAX_COMMAND = 2000;

    /** 运行状态：键 => [标签, 色调]。 */
    public const STATUSES = [
        'ok' => ['Succeeded', 'ok'],
        'failed' => ['Failed', 'crit'],
        'timeout' => ['Timed out', 'crit'],
        'skipped' => ['Skipped', 'warn'],
        'running' => ['Running', 'info'],
    ];

    public function __construct(private readonly AgentClient $agent) {}

    public function refusal(SystemUser $account): ?string
    {
        return app(Quotas::class)->refusal($account->customer, 'cron_jobs');
    }

    /**
     * "*\/5 * * * *"，使用单个空格和小写名称；不是五字段 cron 表达式
     * 时返回 null。
     */
    public static function normalizeSchedule(string $schedule): ?string
    {
        $parts = preg_split('/\s+/', mb_strtolower(trim($schedule))) ?: [];
        if (count($parts) !== 5 || str_contains($schedule, '@')) {
            return null;
        }
        $normalized = implode(' ', $parts);

        return CronExpression::isValidExpression($normalized) ? $normalized : null;
    }

    /**
     * $command 不能作为任务的原因；可以时为 null。
     */
    public static function commandProblem(string $command): ?string
    {
        return match (true) {
            trim($command) === '' => __('Write the command.'),
            strlen($command) > self::MAX_COMMAND => __('The command can be :max_command characters at most.', ['max_command' => self::MAX_COMMAND]),
            (bool) preg_match('/[\r\n\x00]/', $command) => __('The command must be a single line; for several commands use && or a script.'),
            default => null,
        };
    }

    /**
     * 访问 URL 类任务的地址问题；可以时为 null。
     */
    public static function urlProblem(string $url): ?string
    {
        $url = trim($url);
        if ($url === '') {
            return __('Write the address to call.');
        }
        if (strlen($url) > self::MAX_COMMAND) {
            return __('The address can be :max_command characters at most.', ['max_command' => self::MAX_COMMAND]);
        }
        if (preg_match('/[\s\x00-\x1f]/', $url)) {
            return __('The address cannot contain spaces or line breaks.');
        }
        $parts = parse_url($url);
        if ($parts === false || ! in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true) || empty($parts['host'])) {
            return __('Write a full address such as https://example.com/cron.');
        }

        return null;
    }

    /**
     * 服务器实际执行的命令行：Shell 任务用其命令，URL 任务生成一条 curl。
     * 地址经 escapeshellarg 处理，并以 -- 结束选项，避免被当成参数。
     */
    public static function executable(CronJob $task): string
    {
        if (! in_array($task->type, ['url_get', 'url_post'], true)) {
            return (string) $task->command;
        }
        $method = $task->type === 'url_post' ? ' -X POST' : '';

        // 不输出响应正文（避免历史记录被整页 HTML 占满），用退出码表示结果。
        // 命令行里刻意不使用 %，因为 crontab 会把未转义的 % 当作换行。
        return 'curl -fsS -L'.$method.' --connect-timeout 10 --max-time '.max(1, (int) $task->timeout)
            .' -o /dev/null -- '.escapeshellarg(trim((string) $task->command));
    }

    /**
     * 将站点的任务写入服务器。
     *
     * @throws AgentException
     */
    public function apply(Site $site): void
    {
        $site->loadMissing('systemUser.customer');
        $tasks = CronJob::where('site_id', $site->id)->orderBy('id')->get();
        if ($tasks->isEmpty()) {
            $this->agent->call('cron.remove', ['domain' => $site->domain]);

            return;
        }
        $paused = $site->isSuspended();
        $this->agent->call('cron.apply', [
            'domain' => $site->domain,
            'user' => $site->systemUser->name,
            'php' => (string) $site->php_version,
            'tasks' => $tasks->map(fn (CronJob $t) => [
                'id' => $t->id,
                'schedule' => $t->schedule,
                'command' => self::executable($t),
                'enabled' => $t->enabled && ! $paused,
                'timeout' => $t->timeout,
            ])->values()->all(),
        ]);
    }

    /**
     * 站点被删除：其 crontab 与运行历史一并删除。
     *
     * @throws AgentException
     */
    public function removeForSite(Site $site): void
    {
        if (CronJob::withTrashed()->where('site_id', $site->id)->exists()) {
            $this->agent->call('cron.remove', ['domain' => $site->domain]);
        }
    }

    /**
     * 立即启动该任务，不受其计划约束。它正在运行时返回 false。
     *
     * @throws AgentException
     */
    public function run(CronJob $task): bool
    {
        return (bool) ($this->agent->call('cron.run', ['domain' => $task->site->domain, 'id' => $task->id])['started'] ?? false);
    }

    /**
     * 该任务最近的几次运行，最新的排在前面。
     *
     * @return array{runs: list<array<string, mixed>>, running: bool, running_since: ?Carbon}
     *
     * @throws AgentException
     */
    public function runs(CronJob $task, int $limit = 20): array
    {
        $result = (array) $this->agent->call('cron.runs', ['domain' => $task->site->domain, 'id' => $task->id, 'limit' => $limit]);

        return [
            'runs' => array_map(fn ($r) => [...(array) $r, 'status' => self::status((array) $r)], array_values((array) ($result['runs'] ?? []))),
            'running' => (bool) ($result['running'] ?? false),
            'running_since' => isset($result['running_since']) ? Carbon::parse($result['running_since']) : null,
        ];
    }

    /**
     * @param  array<string, mixed>  $run
     */
    public static function status(array $run): string
    {
        return match (true) {
            (bool) ($run['timed_out'] ?? false) => 'timeout',
            (bool) ($run['skipped'] ?? false) => 'skipped',
            (int) ($run['exit_code'] ?? -1) === 0 => 'ok',
            default => 'failed',
        };
    }

    /**
     * cpx:cron-history：读取每个任务最近一次运行的结果，使列表和
     * 站点页面无需询问 agent 即可展示。
     */
    public function refreshHistory(): int
    {
        $updated = 0;
        $sites = Site::whereHas('cronJobs')->with('cronJobs')->get();
        foreach ($sites as $site) {
            foreach ($site->cronJobs as $task) {
                try {
                    $runs = $this->runs($task->setRelation('site', $site), self::FAILURES);
                } catch (AgentException) {
                    continue;
                }
                $last = $runs['runs'][0] ?? null;
                if ($last === null) {
                    continue;
                }
                $at = Carbon::parse($last['started_at']);
                // 连续失败的运行次数，最新的排在前面。
                $failed = 0;
                foreach ($runs['runs'] as $run) {
                    if (! in_array($run['status'], ['failed', 'timeout'], true)) {
                        break;
                    }
                    $failed++;
                }
                if ($task->last_run_at === null || ! $task->last_run_at->eq($at) || $task->last_status !== $last['status'] || $task->failed_runs !== $failed) {
                    $task->update(['last_run_at' => $at, 'last_status' => $last['status'], 'failed_runs' => $failed]);
                    $updated++;
                }
            }
        }

        return $updated;
    }
}
