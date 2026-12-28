<?php

namespace App\Livewire\Laravel\Sections;

use App\Services\Laravel\LaravelApps;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Carbon;
use Livewire\Attributes\Lazy;

/**
 * 应用的计划任务，从应用读取，以及每分钟运行 schedule:run 的
 * systemd 定时器。每个任务都可以单独关闭。
 */
#[Lazy]
class Scheduler extends Section
{
    /** 调度器停顿多少分钟未运行即视为卡住。 */
    public const LATE_MINUTES = 3;

    public function toggle(LaravelApps $apps): void
    {
        $app = $this->app();
        $app->update(['scheduler' => ! $app->scheduler]);
        $apps->syncProcesses($app);
        $this->dispatch('toast',
            message: $app->scheduler ? __('Turning the scheduler on.') : __('Turning the scheduler off.'),
            source: $this->getId(),
            undo: ['method' => 'toggle', 'args' => []],
        );
    }

    /**
     * 关闭或重新开启某个计划任务；调度器会跳过已关闭的任务。
     * 应用已不再拥有的任务键会在过程中被丢弃。
     */
    public function toggleTask(string $key, LaravelApps $apps): void
    {
        if (preg_match('/^[0-9a-f]{16}$/', $key) !== 1) {
            return;
        }
        $app = $this->app();
        $tasks = collect($this->agent('laravel.probe', $app->agentApp() + ['kind' => 'schedule'], []) ?? []);
        $task = $tasks->firstWhere('key', $key);
        if ($task === null) {
            return;
        }
        $skipped = collect($app->skipped_tasks ?? [])->intersect($tasks->pluck('key'));
        $off = ! $skipped->contains($key);
        $skipped = $off ? $skipped->push($key) : $skipped->reject(fn ($k) => $k === $key);
        $app->update(['skipped_tasks' => $skipped->values()->all()]);
        $apps->syncProcesses($app);
        $this->dispatch('toast',
            message: $off ? __(':command will no longer run.', ['command' => $task['command']]) : __(':command will run on schedule again.', ['command' => $task['command']]),
            source: $this->getId(),
            undo: ['method' => 'toggleTask', 'args' => [$key]],
        );
    }

    /**
     * 立即运行某个任务的命令，在“命令”分区中执行。
     */
    public function runNow(string $command, LaravelApps $apps): void
    {
        $apps->runCommand($this->app(), 'artisan', $command, auth()->user());
        $this->dispatch('show-section', section: 'commands');
    }

    public function render(): View
    {
        $app = $this->app();
        $tasks = $this->agent('laravel.probe', $app->agentApp() + ['kind' => 'schedule'], []);
        $status = $this->agent('laravel.status', $app->agentApp(), []);
        $state = $status['schedule'] ?? [];
        $lastRun = isset($state['last_run']) ? Carbon::parse($state['last_run']) : null;
        // 每个命令最新的日志行。
        $runs = collect($state['tasks'] ?? [])->keyBy('command');

        $skipped = $app->skipped_tasks ?? [];

        return view('livewire.laravel.sections.scheduler', [
            'app' => $app,
            'tasks' => collect($tasks ?? [])->map(function (array $t) use ($runs, $skipped) {
                $t['run'] = $runs->first(fn ($r, $cmd) => $cmd === $t['command'] || str_starts_with($cmd, $t['command'].' ') || str_starts_with($t['command'], $cmd));
                $t['off'] = isset($t['key']) && in_array($t['key'], $skipped, true);
                $t['artisan'] = ! str_contains($t['command'], ' ') || preg_match('/^[a-z][\w:-]*(\s|$)/', $t['command']) === 1;

                return $t;
            }),
            'enabled' => (bool) ($state['enabled'] ?? false),
            'syncing' => $app->processes_state === 'syncing',
            'lastRun' => $lastRun,
            'late' => $app->scheduler && ($state['enabled'] ?? false) && ($lastRun === null || $lastRun->lt(now()->subMinutes(self::LATE_MINUTES))),
        ]);
    }
}
