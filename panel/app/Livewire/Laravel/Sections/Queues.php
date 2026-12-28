<?php

namespace App\Livewire\Laravel\Sections;

use App\Models\LaravelWorker;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Services\Laravel\LaravelApps;
use Illuminate\Contracts\View\View;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Lazy;

/**
 * 队列 worker 作为 systemd 服务：多少个进程处理哪些队列、
 * 其限制，以及失败的作业。
 */
#[Lazy]
class Queues extends Section
{
    protected const VIEW_METHODS = ['openFailed'];

    public const MAX_PROCESSES = 16;

    public bool $editing = false;

    public ?int $workerId = null;

    /** @var array<string, mixed> */
    public array $form = [];

    public bool $showingFailed = false;

    /** @var list<array<string, string>>|null */
    public ?array $failed = null;

    /**
     * config/queue.php 所定义的队列连接，用于 worker 表单；
     * 无法询问应用时为 null。
     *
     * @var list<string>|null
     */
    public ?array $connections = null;

    /** 应用的默认队列连接（QUEUE_CONNECTION）。 */
    public string $defaultConnection = '';

    /** Laravel 的数据库连接名称，常被误填到此处。 */
    public const DB_CONNECTIONS = ['sqlite', 'mysql', 'mariadb', 'pgsql', 'sqlsrv'];

    public function scale(int $id, int $by, LaravelApps $apps): void
    {
        $worker = $this->worker($id);
        if ($worker === null) {
            return;
        }
        $worker->update(['processes' => max(0, min(self::MAX_PROCESSES, $worker->processes + $by))]);
        $apps->syncProcesses($this->app());
    }

    public function openWorker(?int $id = null): void
    {
        $worker = $id ? $this->worker($id) : new LaravelWorker;
        $this->workerId = $worker?->id;
        $this->form = [
            'name' => $worker->name ?? ($this->app()->workers()->exists() ? '' : 'default'),
            'connection' => (string) ($worker->connection ?? ''),
            'queue' => $worker->queue ?? 'default',
            'processes' => $worker->processes ?? 1,
            'timeout' => $worker->timeout ?? 60,
            'tries' => $worker->tries ?? 1,
            'backoff' => $worker->backoff ?? 0,
            'sleep' => $worker->sleep ?? 3,
            'max_jobs' => $worker->max_jobs ?? 1000,
            'max_time' => $worker->max_time ?? 3600,
            'memory' => $worker->memory ?? 128,
        ];
        $this->loadConnections();
        $this->resetValidation();
        $this->editing = true;
    }

    /**
     * 向应用询问它有哪些队列连接。
     */
    private function loadConnections(): void
    {
        $probe = $this->agent('laravel.probe', $this->app()->agentApp() + ['kind' => 'queues', 'queues' => []]);
        $this->connections = isset($probe['connections']) ? array_values(array_map('strval', $probe['connections'])) : null;
        $this->defaultConnection = (string) ($probe['default'] ?? '');
    }

    /**
     * 当应用未定义该队列连接时，$connection 上的 worker
     * （空字符串表示默认连接）无法启动的原因。
     *
     * @param  list<string>|null  $connections
     */
    public static function connectionProblem(string $connection, ?array $connections, string $default): ?string
    {
        if ($connections === null) {
            return null;
        }
        $name = $connection !== '' ? $connection : $default;
        if ($name === '' || in_array($name, $connections, true)) {
            return null;
        }
        $problem = $connection !== ''
            ? __('The application has no queue connection named :name (config/queue.php).', ['name' => $name])
            : __('QUEUE_CONNECTION=:name in .env is not defined in the application\'s config/queue.php.', ['name' => $name]);
        if (in_array($name, self::DB_CONNECTIONS, true)) {
            $problem .= ' '.__(':name is the name of a database connection; use database to keep jobs in the database.', ['name' => $name]);
        }

        return $problem;
    }

    public function saveWorker(LaravelApps $apps): void
    {
        $this->form['name'] = strtolower(trim((string) $this->form['name']));
        $this->form['queue'] = preg_replace('/\s*,\s*/', ',', trim((string) $this->form['queue']));
        $app = $this->app();
        $this->validate([
            'form.name' => ['required', 'max:32', 'regex:/^[a-z0-9][a-z0-9-]*$/', Rule::unique('laravel_workers', 'name')->where('laravel_app_id', $app->id)->ignore($this->workerId)],
            'form.connection' => ['nullable', 'max:32', 'regex:/^[A-Za-z0-9_-]+$/'],
            'form.queue' => ['required', 'max:200', 'regex:/^[A-Za-z0-9_.:-]+(,[A-Za-z0-9_.:-]+)*$/'],
            'form.processes' => ['required', 'integer', 'between:0,'.self::MAX_PROCESSES],
            'form.timeout' => ['required', 'integer', 'between:1,86400'],
            'form.tries' => ['required', 'integer', 'between:0,100'],
            'form.backoff' => ['required', 'integer', 'between:0,86400'],
            'form.sleep' => ['required', 'integer', 'between:0,60'],
            'form.max_jobs' => ['required', 'integer', 'min:0'],
            'form.max_time' => ['required', 'integer', 'min:0'],
            'form.memory' => ['required', 'integer', 'between:16,4096'],
        ], [
            'form.name.regex' => __('Use lowercase letters, digits and -.'),
            'form.name.unique' => __('A worker with this name exists.'),
            'form.queue.regex' => __('Separate queue names with commas.'),
        ], [
            'form.name' => 'name', 'form.queue' => 'queue', 'form.processes' => __('process count'), 'form.timeout' => __('timeout'),
            'form.tries' => 'attempts', 'form.memory' => 'memory', 'form.connection' => __('connection'),
        ]);
        $this->form['connection'] = trim((string) $this->form['connection']);
        if ($this->form['connection'] !== '') {
            $this->loadConnections();
            if (($problem = self::connectionProblem($this->form['connection'], $this->connections, $this->defaultConnection)) !== null) {
                $this->addError('form.connection', $problem.' '.__('Leave it empty to use QUEUE_CONNECTION from .env.'));

                return;
            }
        }
        $data = $this->form + ['laravel_app_id' => $app->id];
        $data['connection'] = $data['connection'] === '' ? null : $data['connection'];
        $this->workerId ? $this->worker($this->workerId)?->update($data) : LaravelWorker::create($data);
        $this->editing = false;
        $apps->syncProcesses($app);
        $this->dispatch('toast', message: __('Worker settings saved; applying them on the server.'));
    }

    public function deleteWorker(int $id, LaravelApps $apps): void
    {
        $worker = $this->worker($id);
        if ($worker === null) {
            return;
        }
        $copy = $worker->only($worker->getFillable());
        $worker->delete();
        $apps->syncProcesses($this->app());
        $this->dispatch('toast',
            message: __('Worker :name deleted.', ['name' => $copy['name']]),
            source: $this->getId(),
            undo: ['method' => 'restoreWorker', 'args' => [$copy]],
        );
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function restoreWorker(array $data, LaravelApps $apps): void
    {
        $data['laravel_app_id'] = $this->appId;
        if (LaravelWorker::where('laravel_app_id', $this->appId)->where('name', $data['name'] ?? '')->doesntExist()) {
            LaravelWorker::create(array_intersect_key($data, array_flip((new LaravelWorker)->getFillable())));
            $apps->syncProcesses($this->app());
        }
    }

    /**
     * 让某个 worker 重新使用应用的默认队列连接。
     */
    public function useDefaultConnection(int $id, LaravelApps $apps): void
    {
        $worker = $this->worker($id);
        if ($worker === null || $worker->connection === null) {
            return;
        }
        $previous = $worker->connection;
        $worker->update(['connection' => null]);
        $apps->syncProcesses($this->app());
        $this->dispatch('toast',
            message: __('The :name worker now uses the default queue connection.', ['name' => $worker->name]),
            source: $this->getId(),
            undo: ['method' => 'restoreConnection', 'args' => [$id, $previous]],
        );
    }

    public function restoreConnection(int $id, string $connection, LaravelApps $apps): void
    {
        $worker = $this->worker($id);
        if ($worker === null || ! preg_match('/^[A-Za-z0-9_-]{1,32}$/', $connection)) {
            return;
        }
        $worker->update(['connection' => $connection]);
        $apps->syncProcesses($this->app());
    }

    public function restart(AgentClient $agent): void
    {
        try {
            $agent->call('laravel.queue.restart', $this->app()->target(), config('cpx.agent.job_timeout'));
        } catch (AgentException $e) {
            $this->agentError = self::agentMessage($e);

            return;
        }
        $this->dispatch('toast', message: __('Workers restarted.'));
    }

    public function retrySync(LaravelApps $apps): void
    {
        $apps->syncProcesses($this->app());
    }

    public function openFailed(): void
    {
        $this->failed = $this->agent('laravel.probe', $this->app()->agentApp() + ['kind' => 'failed'], []);
        $this->showingFailed = true;
    }

    /**
     * 立即运行 queue:retry、queue:forget 或 queue:flush。
     */
    public function failedAction(string $action, string $id = ''): void
    {
        $args = match ($action) {
            'retry' => ['queue:retry', $id === '' ? 'all' : $id],
            'forget' => ['queue:forget', $id],
            'flush' => ['queue:flush'],
            default => null,
        };
        if ($args === null || ($action !== 'flush' && $action !== 'retry' && $id === '') || ! preg_match('/^[A-Za-z0-9-]*$/', $id)) {
            return;
        }
        $result = $this->agent('laravel.run', $this->app()->agentApp() + ['tool' => 'artisan', 'args' => $args]);
        if ($result !== null && ($result['exit_code'] ?? 1) !== 0) {
            $this->agentError = trim((string) ($result['output'] ?? '')) ?: __('The command failed.');
        }
        $this->openFailed();
        $this->dispatch('toast', message: match ($action) {
            'retry' => $id === '' ? __('Failed jobs were queued again.') : __('Job queued again.'),
            'forget' => __('Job deleted.'),
            default => __('Failed jobs cleared.'),
        });
    }

    public function render(): View
    {
        $app = $this->app();
        $workers = $app->workers()->get();
        $status = $this->agent('laravel.status', $app->agentApp(), []);
        $sizes = $workers->isEmpty() ? null : $this->agent('laravel.probe', $app->agentApp() + [
            'kind' => 'queues',
            'queues' => $workers->flatMap(fn ($w) => collect($w->queues())->map(fn ($q) => [(string) $w->connection, $q]))->unique()->values()->all(),
        ]);
        $pending = [];
        foreach ($sizes['sizes'] ?? [] as $s) {
            $pending[$s['connection'].'|'.$s['queue']] = $s['size'];
        }
        $connections = isset($sizes['connections']) ? array_values(array_map('strval', $sizes['connections'])) : null;
        $problems = $workers->mapWithKeys(fn ($w) => [$w->id => self::connectionProblem((string) $w->connection, $connections, (string) ($sizes['default'] ?? ''))])->filter();

        return view('livewire.laravel.sections.queues', [
            'app' => $app,
            'workers' => $workers,
            'states' => collect($status['workers'] ?? [])->groupBy('worker'),
            'pending' => $pending,
            'problems' => $problems,
            'defaultWorks' => self::connectionProblem('', $connections, (string) ($sizes['default'] ?? '')) === null,
            'failedCount' => $sizes['failed'] ?? null,
            'syncing' => $app->processes_state === 'syncing',
            'horizon' => $app->processes()->where('kind', 'horizon')->where('enabled', true)->exists(),
            'operate' => auth()->user()->canOnApp($app, 'operate'),
        ]);
    }

    private function worker(int $id): ?LaravelWorker
    {
        return LaravelWorker::where('laravel_app_id', $this->appId)->find($id);
    }
}
