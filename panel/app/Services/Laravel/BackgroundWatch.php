<?php

namespace App\Services\Laravel;

use App\Enums\LaravelAppStatus;
use App\Models\LaravelApp;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;

/**
 * cpx:laravel-watch：每分钟向 agent 询问每个 Laravel 应用的队列
 * worker、进程和计划任务的运行情况，以及过去十分钟内各崩溃了多少次，
 * 从而让反复崩溃的 worker 成为问题（通知 → 队列与
 * 进程、计划任务）。
 */
class BackgroundWatch
{
    /** 在 WINDOW 分钟内崩溃的次数（由 agent 统计），达到即视为崩溃循环。 */
    public const CRASHES = 5;

    public const WINDOW = 10;

    /** 计划任务连续失败的次数。 */
    public const TASK_FAILURES = 3;

    public function __construct(private readonly AgentClient $agent) {}

    /**
     * 返回已读取的应用数量。
     */
    public function check(): int
    {
        $apps = LaravelApp::with('site')->where('status', LaravelAppStatus::Active)->get()->filter(fn (LaravelApp $a) => $a->site !== null)->keyBy(fn (LaravelApp $a) => $a->site->domain);
        if ($apps->isEmpty()) {
            return 0;
        }
        try {
            $result = (array) $this->agent->call('laravel.watch', ['domains' => $apps->keys()->values()->all()]);
        } catch (AgentException) {
            return 0;
        }
        $now = now()->getTimestamp();
        $count = 0;
        foreach ($result as $w) {
            $w = (array) $w;
            $app = $apps->get($w['domain'] ?? '');
            if ($app === null) {
                continue;
            }
            $app->forceFill(['watch' => $this->merge($w, $now)])->saveQuietly();
            $count++;
        }

        return $count;
    }

    /**
     * 应用监控状态的新值：各单元的状态及过去 WINDOW 分钟内的
     * 崩溃次数，以及调度器中失败的任务。
     *
     * @param  array<string, mixed>  $read
     * @return array<string, mixed>
     */
    public function merge(array $read, int $now): array
    {
        $units = [];
        foreach ((array) ($read['units'] ?? []) as $u) {
            $u = (array) $u;
            $units[] = ['kind' => (string) ($u['kind'] ?? 'worker'), 'name' => (string) ($u['name'] ?? ''), 'state' => (string) ($u['state'] ?? 'unknown'), 'crashes' => (int) ($u['crashes'] ?? 0)];
        }
        $tasks = [];
        foreach ((array) ($read['tasks'] ?? []) as $t) {
            $t = (array) $t;
            if ((int) ($t['failures'] ?? 0) > 0) {
                $tasks[] = ['command' => (string) $t['command'], 'failures' => (int) $t['failures'], 'at' => (string) ($t['at'] ?? '')];
            }
        }

        return ['checked_at' => $now, 'units' => $units, 'tasks' => $tasks];
    }

    /**
     * 应用中反复崩溃或已停止的单元：
     * {kind, name, state, crashes} 的列表。
     *
     * @return list<array{kind: string, name: string, state: string, crashes: int}>
     */
    public static function crashing(LaravelApp $app): array
    {
        $out = [];
        foreach ((array) ($app->watch['units'] ?? []) as $u) {
            if (($u['state'] ?? '') === 'failed' || (int) ($u['crashes'] ?? 0) >= self::CRASHES) {
                $out[] = ['kind' => $u['kind'], 'name' => $u['name'], 'state' => $u['state'], 'crashes' => (int) $u['crashes']];
            }
        }

        return $out;
    }

    /**
     * 连续失败 TASK_FAILURES 次的计划任务。
     *
     * @return list<array{command: string, failures: int, at: string}>
     */
    public static function failingTasks(LaravelApp $app): array
    {
        if (! $app->scheduler) {
            return [];
        }

        return array_values(array_filter((array) ($app->watch['tasks'] ?? []), fn ($t) => (int) $t['failures'] >= self::TASK_FAILURES));
    }
}
