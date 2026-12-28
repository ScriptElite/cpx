<?php

namespace App\Livewire\Sites;

use App\Livewire\Attributes\ForCustomers;
use App\Models\CronJob;
use App\Models\Site;
use App\Services\Agent\AgentException;
use App\Services\Customers\Quotas;
use App\Services\Sites\CronJobs;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Layout;
use Livewire\Component;
use Throwable;

/**
 * 计划任务：站点的 cron 任务，以站点用户身份、在站点目录中、使用站点的
 * PHP 运行，并显示每个任务最近的运行记录及其输出。暂停和删除都可以撤销。
 */
#[Layout('components.layouts.app')]
#[ForCustomers]
class SiteCron extends Component
{
    public int $siteId;

    public bool $editing = false;

    public ?int $editId = null;

    public string $schedule = '';

    /** 引导式计划选择器的模式：daily/ndays/hourly/nhours/nminutes/weekly/monthly/nseconds/custom_expr。 */
    public string $cronMode = 'daily';

    public int $cronN = 1;

    public int $cronHour = 1;

    public int $cronMinute = 30;

    /** 0 = 周日 … 6 = 周六。 */
    public int $cronWeekday = 1;

    /** 1–31，每月几号。 */
    public int $cronMonthday = 1;

    /** shell、url_get 或 url_post。 */
    public string $type = 'shell';

    public string $command = '';

    public string $note = '';

    public int $timeout = 3600;

    public ?int $deletingId = null;

    /** 运行记录已展开的任务。 */
    public ?int $historyId = null;

    /** @var array{runs: list<array<string, mixed>>, running: bool, error: ?string}|null */
    public ?array $history = null;

    /** 运行记录中显示输出的那次运行。 */
    public ?string $runId = null;

    public function mount(int $site): void
    {
        $this->siteId = Site::visibleTo(auth()->user())->findOrFail($site)->id;
    }

    private function site(): Site
    {
        return Site::visibleTo(auth()->user())->with('systemUser.customer.package', 'laravelApp')->findOrFail($this->siteId);
    }

    private function task(int $id): CronJob
    {
        return CronJob::where('site_id', $this->siteId)->findOrFail($id);
    }

    public function openCreate(CronJobs $jobs): void
    {
        if ($refusal = $jobs->refusal($this->site()->systemUser)) {
            $this->dispatch('toast', message: $refusal);

            return;
        }
        $this->resetValidation();
        $this->editId = null;
        $this->schedule = '';
        $this->cronMode = 'daily';
        $this->cronN = 1;
        $this->cronHour = 1;
        $this->cronMinute = 30;
        $this->cronWeekday = 1;
        $this->cronMonthday = 1;
        $this->type = 'shell';
        $this->command = $this->note = '';
        $this->timeout = 3600;
        $this->editing = true;
    }

    public function openEdit(int $id): void
    {
        $task = $this->task($id);
        $this->resetValidation();
        $this->editId = $task->id;
        $parsed = self::parseSchedule($task->schedule);
        $this->cronMode = $parsed['mode'];
        $this->cronN = $parsed['n'];
        $this->cronHour = $parsed['hour'];
        $this->cronMinute = $parsed['minute'];
        $this->cronWeekday = $parsed['weekday'];
        $this->cronMonthday = $parsed['monthday'];
        $this->schedule = $task->schedule;
        $this->type = isset(CronJob::TYPES[$task->type]) ? $task->type : 'shell';
        $this->command = $task->command;
        $this->note = (string) $task->note;
        $this->timeout = $task->timeout;
        $this->editing = true;
    }

    /**
     * 把一条 cron 表达式尽量还原成引导选择器的字段；还原不了时用 custom_expr。
     *
     * @return array{mode: string, n: int, hour: int, minute: int, weekday: int, monthday: int}
     */
    private static function parseSchedule(string $expr): array
    {
        $base = ['mode' => 'custom_expr', 'n' => 1, 'hour' => 1, 'minute' => 30, 'weekday' => 1, 'monthday' => 1];
        if (CronJobs::normalizeSchedule($expr) === null) {
            return $base;
        }
        $minute = '([0-5]?\d)';
        $hour = '([01]?\d|2[0-3])';
        if (preg_match('/^\* \* \* \* \*$/', $expr)) {
            return ['mode' => 'nminutes', 'n' => 1] + $base;
        }
        if (preg_match('/^\*\/([1-5]?\d) \* \* \* \*$/', $expr, $m)) {
            return ['mode' => 'nminutes', 'n' => (int) $m[1]] + $base;
        }
        if (preg_match('/^'.$minute.' \* \* \* \*$/', $expr, $m)) {
            return ['mode' => 'hourly', 'minute' => (int) $m[1]] + $base;
        }
        if (preg_match('/^'.$minute.' \*\/([01]?\d|2[0-3]) \* \* \*$/', $expr, $m)) {
            return ['mode' => 'nhours', 'minute' => (int) $m[1], 'n' => (int) $m[2]] + $base;
        }
        if (preg_match('/^'.$minute.' '.$hour.' \* \* \*$/', $expr, $m)) {
            return ['mode' => 'daily', 'minute' => (int) $m[1], 'hour' => (int) $m[2]] + $base;
        }
        if (preg_match('/^'.$minute.' '.$hour.' \*\/([1-9]|[12]\d|3[01]) \* \*$/', $expr, $m)) {
            return ['mode' => 'ndays', 'minute' => (int) $m[1], 'hour' => (int) $m[2], 'n' => (int) $m[3]] + $base;
        }
        if (preg_match('/^'.$minute.' '.$hour.' \* \* ([0-6])$/', $expr, $m)) {
            return ['mode' => 'weekly', 'minute' => (int) $m[1], 'hour' => (int) $m[2], 'weekday' => (int) $m[3]] + $base;
        }
        if (preg_match('/^'.$minute.' '.$hour.' ([1-9]|[12]\d|3[01]) \* \*$/', $expr, $m)) {
            return ['mode' => 'monthly', 'minute' => (int) $m[1], 'hour' => (int) $m[2], 'monthday' => (int) $m[3]] + $base;
        }

        return $base;
    }

    /**
     * 按当前引导选择器生成 cron 表达式；custom_expr 用 $schedule，nseconds 返回 null。
     */
    public function builtSchedule(): ?string
    {
        $minute = max(0, min(59, $this->cronMinute));
        $hour = max(0, min(23, $this->cronHour));

        return match ($this->cronMode) {
            'daily' => "{$minute} {$hour} * * *",
            'ndays' => $minute.' '.$hour.' */'.max(1, min(31, $this->cronN)).' * *',
            'hourly' => "{$minute} * * * *",
            'nhours' => $minute.' */'.max(1, min(23, $this->cronN)).' * * *',
            'nminutes' => '*/'.max(1, min(59, $this->cronN)).' * * * *',
            'weekly' => $minute.' '.$hour.' * * '.max(0, min(6, $this->cronWeekday)),
            'monthly' => $minute.' '.$hour.' '.max(1, min(31, $this->cronMonthday)).' * *',
            default => null,
        };
    }

    /**
     * 选择器当前配置的中文预览，显示在输入框下方。
     */
    public function cronHint(): string
    {
        $time = sprintf('%02d:%02d', max(0, min(23, $this->cronHour)), max(0, min(59, $this->cronMinute)));

        return match ($this->cronMode) {
            'daily' => __('Runs daily at :time.', ['time' => $time]),
            'ndays' => __('Runs every :n days at :time.', ['n' => max(1, $this->cronN), 'time' => $time]),
            'hourly' => __('Runs at minute :minute of every hour.', ['minute' => max(0, min(59, $this->cronMinute))]),
            'nhours' => __('Starting at 00:00, runs every :n hours at minute :minute.', ['n' => max(1, $this->cronN), 'minute' => max(0, min(59, $this->cronMinute))]),
            'nminutes' => __('Starting at minute 0, runs every :n minutes.', ['n' => max(1, $this->cronN)]),
            'weekly' => __('Runs every :weekday at :time.', ['weekday' => self::weekdayName(max(0, min(6, $this->cronWeekday))), 'time' => $time]),
            'monthly' => __('Runs on day :day of every month at :time.', ['day' => max(1, min(31, $this->cronMonthday)), 'time' => $time]),
            'nseconds' => __('Second-level scheduling is not supported yet.'),
            default => '',
        };
    }

    private static function weekdayName(int $w): string
    {
        return [__('Sunday'), __('Monday'), __('Tuesday'), __('Wednesday'), __('Thursday'), __('Friday'), __('Saturday')][$w] ?? __('Monday');
    }

    /**
     * 切换类型后清掉上一类型留下的校验错误。
     */
    public function updatedType(): void
    {
        $this->resetValidation('command');
    }

    public function save(CronJobs $jobs): void
    {
        $site = $this->site();
        $this->command = trim($this->command);
        $this->note = trim($this->note);
        $this->type = isset(CronJob::TYPES[$this->type]) ? $this->type : 'shell';
        if ($this->cronMode === 'custom_expr') {
            $schedule = CronJobs::normalizeSchedule($this->schedule);
        } elseif ($this->cronMode === 'nseconds') {
            $schedule = null;
        } else {
            $schedule = CronJobs::normalizeSchedule((string) $this->builtSchedule());
        }
        $this->resetValidation();
        if ($schedule === null) {
            $this->addError('schedule', $this->cronMode === 'nseconds'
                ? __('Second-level scheduling is not supported yet.')
                : __('Write a five-field cron schedule: minute hour day month weekday, for example 30 2 * * *.'));
        }
        $problem = $this->type === 'shell' ? CronJobs::commandProblem($this->command) : CronJobs::urlProblem($this->command);
        if ($problem !== null) {
            $this->addError('command', $problem);
        }
        if (mb_strlen($this->note) > 100) {
            $this->addError('note', __('The note can be 100 characters at most.'));
        }
        if (! isset(CronJobs::TIMEOUTS[$this->timeout])) {
            $this->addError('timeout', __('Choose a duration from the list.'));
        }
        if ($this->getErrorBag()->isNotEmpty()) {
            return;
        }
        $task = $this->editId ? $this->task($this->editId) : null;
        if ($task === null && ($refusal = $jobs->refusal($site->systemUser))) {
            $this->addError('command', $refusal);

            return;
        }

        $values = ['type' => $this->type, 'schedule' => $schedule, 'command' => $this->command, 'note' => $this->note ?: null, 'timeout' => $this->timeout];
        $previous = $task?->only(array_keys($values));
        try {
            $task = $this->change($site, $jobs, fn () => $task ? tap($task)->update($values) : CronJob::create(['site_id' => $site->id, ...$values]));
        } catch (AgentException $e) {
            $this->addError('command', __('The server could not save the task: :reason', ['reason' => $e->reason]));

            return;
        }
        $this->editing = false;
        Quotas::forget();
        if ($previous === null) {
            $this->dispatch('toast', message: __('Scheduled task added: :schedule_label.', ['schedule_label' => $task->scheduleLabel()]), source: $this->getId(), undo: ['method' => 'undoCreate', 'args' => [$task->id]]);
        } else {
            $this->dispatch('toast', message: __('Scheduled task saved.'), source: $this->getId(), undo: ['method' => 'undoEdit', 'args' => [$task->id, $previous]]);
        }
    }

    public function undoCreate(CronJobs $jobs, int $id): void
    {
        $task = CronJob::where('site_id', $this->siteId)->find($id);
        if ($task === null) {
            return;
        }
        $this->changeOrToast($jobs, fn () => $task->forceDelete(), __('The added task was taken back.'));
        Quotas::forget();
    }

    /**
     * @param  array{type: string, schedule: string, command: string, note: ?string, timeout: int}  $previous
     */
    public function undoEdit(CronJobs $jobs, int $id, array $previous): void
    {
        $task = CronJob::where('site_id', $this->siteId)->find($id);
        $schedule = CronJobs::normalizeSchedule((string) ($previous['schedule'] ?? ''));
        $type = isset(CronJob::TYPES[(string) ($previous['type'] ?? 'shell')]) ? (string) $previous['type'] : 'shell';
        $command = (string) ($previous['command'] ?? '');
        $problem = $type === 'shell' ? CronJobs::commandProblem($command) : CronJobs::urlProblem($command);
        if ($task === null || $schedule === null || $problem !== null || ! isset(CronJobs::TIMEOUTS[(int) ($previous['timeout'] ?? 0)])) {
            return;
        }
        $note = mb_substr(trim((string) ($previous['note'] ?? '')), 0, 100);
        $this->changeOrToast($jobs, fn () => $task->update(['type' => $type, 'schedule' => $schedule, 'command' => $command, 'note' => $note ?: null, 'timeout' => (int) $previous['timeout']]),
            __('The change to the task was undone.'));
    }

    public function pause(CronJobs $jobs, int $id): void
    {
        $this->setEnabled($jobs, $id, false, true);
    }

    public function resume(CronJobs $jobs, int $id): void
    {
        $this->setEnabled($jobs, $id, true, true);
    }

    private function setEnabled(CronJobs $jobs, int $id, bool $enabled, bool $withUndo): void
    {
        $task = $this->task($id);
        if ($task->enabled === $enabled) {
            return;
        }
        try {
            $this->change($this->site(), $jobs, fn () => $task->update(['enabled' => $enabled]));
        } catch (AgentException $e) {
            $this->dispatch('toast', message: __('The server could not change the task: :reason', ['reason' => $e->reason]));

            return;
        }
        $this->dispatch('toast', message: $enabled ? __('The task will run again.') : __('Task paused; it will not run when its time comes.'),
            source: $this->getId(), undo: $withUndo ? ['method' => $enabled ? 'pause' : 'resume', 'args' => [$task->id]] : null);
    }

    public function runNow(CronJobs $jobs, int $id): void
    {
        $task = $this->task($id)->setRelation('site', $this->site());
        try {
            $started = $jobs->run($task);
        } catch (AgentException $e) {
            $this->dispatch('toast', message: __('The task could not be started: :reason', ['reason' => $e->reason]));

            return;
        }
        $this->dispatch('toast', message: $started ? __('Task started; its output will appear in the history.') : __('The task is already running.'));
        if ($started) {
            $task->update(['last_run_at' => now(), 'last_status' => 'running']);
        }
    }

    public function confirmDelete(int $id): void
    {
        $this->deletingId = $this->task($id)->id;
    }

    public function delete(CronJobs $jobs): void
    {
        if ($this->deletingId === null) {
            return;
        }
        $task = $this->task($this->deletingId);
        $this->deletingId = null;
        try {
            $this->change($this->site(), $jobs, fn () => $task->delete());
        } catch (AgentException $e) {
            $this->dispatch('toast', message: __('The server could not delete the task: :reason', ['reason' => $e->reason]));

            return;
        }
        Quotas::forget();
        $this->dispatch('toast', message: __('Scheduled task deleted.'), source: $this->getId(), undo: ['method' => 'restore', 'args' => [$task->id]]);
    }

    public function restore(CronJobs $jobs, int $id): void
    {
        $task = CronJob::onlyTrashed()->where('site_id', $this->siteId)->find($id);
        if ($task === null) {
            return;
        }
        $this->changeOrToast($jobs, fn () => $task->restore(), __('Scheduled task brought back.'));
        Quotas::forget();
    }

    public function openHistory(CronJobs $jobs, int $id): void
    {
        $task = $this->task($id)->setRelation('site', $this->site());
        $this->historyId = $task->id;
        $this->runId = null;
        try {
            $runs = $jobs->runs($task);
            $this->history = ['runs' => $runs['runs'], 'running' => $runs['running'], 'error' => null];
            $this->runId = $runs['runs'][0]['id'] ?? null;
        } catch (AgentException $e) {
            $this->history = ['runs' => [], 'running' => false, 'error' => __('The history could not be read: :reason', ['reason' => $e->reason])];
        }
    }

    public function showRun(string $id): void
    {
        $this->runId = $id;
    }

    public function closeHistory(): void
    {
        $this->historyId = null;
        $this->history = null;
        $this->runId = null;
    }

    public function render(CronJobs $jobs): View
    {
        $site = $this->site();
        $customer = $site->customer();

        return view('livewire.sites.cron', [
            'site' => $site,
            'tasks' => CronJob::where('site_id', $site->id)->orderBy('id')->get(),
            'usage' => $customer ? app(Quotas::class)->report($customer)['cron_jobs'] : null,
            'refusal' => $jobs->refusal($site->systemUser),
        ])->title(__('Scheduled tasks · :domain · Cpx', ['domain' => $site->domain]));
    }

    /**
     * 执行 $change 并把站点的任务写入服务器；当服务器拒绝时，
     * 该更改会被回滚。
     *
     * @template T
     *
     * @param  callable(): T  $change
     * @return T
     *
     * @throws AgentException
     */
    private function change(Site $site, CronJobs $jobs, callable $change): mixed
    {
        return DB::transaction(function () use ($site, $jobs, $change) {
            $result = $change();
            $jobs->apply($site);

            return $result;
        });
    }

    private function changeOrToast(CronJobs $jobs, callable $change, string $message): void
    {
        try {
            $this->change($this->site(), $jobs, $change);
        } catch (AgentException $e) {
            $this->dispatch('toast', message: __('The server could not change the task: :reason', ['reason' => $e->reason]));

            return;
        } catch (Throwable $e) {
            report($e);

            return;
        }
        $this->dispatch('toast', message: $message);
    }
}
