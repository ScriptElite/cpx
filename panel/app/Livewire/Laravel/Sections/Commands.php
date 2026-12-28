<?php

namespace App\Livewire\Laravel\Sections;

use App\Livewire\Laravel\ReadsRunLogs;
use App\Models\LaravelCommand;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Services\Laravel\CommandLine;
use App\Services\Laravel\LaravelApps;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * 以站点账户身份在应用目录中运行 Artisan、Composer 和 Node.js 命令，
 * 提供实时输出和已保存的命令，以及在各次输入之间保持状态的
 * Tinker 会话。
 */
class Commands extends Section
{
    protected const VIEW_METHODS = ['show'];

    /** 客户的应用使用此分区所需的套餐功能。 */
    public const FEATURE = 'shell';

    use ReadsRunLogs;

    /** 在用户保存自己的命令之前一直提供。 */
    public const DEFAULT_SAVED = [
        'artisan' => ['migrate --force', 'optimize:clear', 'about', 'queue:failed'],
        'composer' => ['install --no-dev --optimize-autoloader', 'outdated --direct'],
        'node' => ['run build'],
    ];

    /** artisan、composer、node（使用 $packageManager）或 tinker。 */
    public string $tool = 'artisan';

    /** 发送到已打开的 Tinker 会话的代码。 */
    public string $code = '';

    public string $packageManager = 'npm';

    public string $command = '';

    public ?int $shownId = null;

    public function mount(int $appId): void
    {
        parent::mount($appId);
        $app = $this->app();
        $this->packageManager = $app->package_manager ?? 'npm';
        $this->shownId = $app->commands()->value('id');
    }

    public function updatedTool(): void
    {
        $this->command = '';
        $this->resetValidation();
    }

    public function run(): void
    {
        if ($this->tool === 'tinker') {
            $this->send();

            return;
        }
        $this->command = trim($this->command);
        $tool = $this->agentTool();
        $this->validate([
            'command' => ['required', 'max:4000'],
            'packageManager' => ['in:'.implode(',', LaravelApps::PACKAGE_MANAGERS)],
        ], ['command.required' => __('Write a command.')]);
        $line = $this->withoutPrefix($this->command);
        try {
            CommandLine::split($line);
        } catch (InvalidArgumentException $e) {
            $this->addError('command', $e->getMessage());

            return;
        }
        $app = $this->app();
        if ($app->commands()->where('tool', '!=', 'tinker')->whereIn('status', ['queued', 'running'])->count() >= 3) {
            $this->addError('command', __('At most 3 commands can run at once; wait for one to finish.'));

            return;
        }
        $command = app(LaravelApps::class)->runCommand($app, $tool, $line, auth()->user());
        $this->shownId = $command->id;
    }

    /**
     * 为当前账户启动一个 Tinker 会话。
     */
    public function startTinker(AgentClient $agent): void
    {
        $app = $this->app();
        if ($this->session() !== null) {
            return;
        }
        $session = $app->commands()->create([
            'user_id' => auth()->id(),
            'tool' => 'tinker',
            'command' => 'tinker',
            'run' => 'tinker-'.Str::lower(Str::random(12)),
            'status' => 'running',
        ]);
        try {
            $agent->call('laravel.tinker.start', $app->agentApp() + ['session' => $session->run], config('cpx.agent.job_timeout'));
        } catch (AgentException $e) {
            $session->update(['status' => 'failed', 'error' => $e->reason ?: $e->getMessage(), 'finished_at' => now()]);
        }
        $this->shownId = $session->id;
    }

    public function send(): void
    {
        $session = $this->session();
        if ($session === null) {
            return;
        }
        $this->validate(['code' => ['required', 'string', 'max:60000']], ['code.required' => __('Write the PHP code to run.')]);
        try {
            $state = app(AgentClient::class)->call('laravel.tinker.send', ['domain' => $this->app()->site->domain, 'session' => $session->run, 'code' => $this->code]);
        } catch (AgentException $e) {
            $this->addError('code', self::agentMessage($e));

            return;
        }
        if (! ($state['running'] ?? false)) {
            $session->update(['status' => 'finished', 'finished_at' => now()]);
            $this->addError('code', __('The session has ended; start a new one.'));

            return;
        }
        $this->code = '';
    }

    public function stopTinker(AgentClient $agent): void
    {
        $session = $this->session();
        if ($session === null) {
            return;
        }
        try {
            $agent->call('laravel.tinker.stop', ['domain' => $this->app()->site->domain, 'session' => $session->run]);
        } catch (AgentException) {
        }
        $session->update(['status' => 'finished', 'finished_at' => now()]);
    }

    /**
     * 当前账户已打开的 Tinker 会话。
     */
    private function session(): ?LaravelCommand
    {
        return LaravelCommand::where('laravel_app_id', $this->appId)->where('tool', 'tinker')
            ->where('status', 'running')->where('user_id', auth()->id())->latest('id')->first();
    }

    public function show(int $id): void
    {
        $this->shownId = LaravelCommand::where('laravel_app_id', $this->appId)->find($id)?->id;
    }

    public function pick(string $command): void
    {
        $this->command = $command;
    }

    public function saveCommand(): void
    {
        $command = $this->withoutPrefix(trim($this->command));
        if ($command === '') {
            return;
        }
        $app = $this->app();
        $saved = $this->savedCommands($app->saved_commands ?? []);
        if (isset($saved[$this->tool]) && ! in_array($command, $saved[$this->tool], true)) {
            $saved[$this->tool][] = $command;
            $app->update(['saved_commands' => $saved]);
        }
        $this->dispatch('toast', message: __('Command saved.'));
    }

    public function forget(string $command): void
    {
        $app = $this->app();
        $saved = $this->savedCommands($app->saved_commands ?? []);
        $saved[$this->tool] = array_values(array_diff($saved[$this->tool], [$command]));
        $app->update(['saved_commands' => $saved]);
        $this->dispatch('toast',
            message: __('Saved command deleted.'),
            source: $this->getId(),
            undo: ['method' => 'restoreSaved', 'args' => [$this->tool, $command]],
        );
    }

    public function restoreSaved(string $tool, string $command): void
    {
        $app = $this->app();
        $saved = $this->savedCommands($app->saved_commands ?? []);
        if (isset($saved[$tool]) && ! in_array($command, $saved[$tool], true)) {
            $saved[$tool][] = $command;
            $app->update(['saved_commands' => $saved]);
        }
    }

    public function render(): View
    {
        $app = $this->app();
        $recent = $app->commands()->limit(10)->get();

        $session = $this->tool === 'tinker' ? $this->session() : null;

        return view('livewire.laravel.sections.commands', [
            'app' => $app,
            'session' => $session,
            'saved' => $this->savedCommands($app->saved_commands ?? [])[$this->tool] ?? [],
            'recent' => $recent,
            'shown' => $this->shownId ? ($recent->firstWhere('id', $this->shownId) ?? $app->commands()->find($this->shownId)) : null,
            'busy' => $recent->contains(fn (LaravelCommand $c) => $c->tool !== 'tinker' && in_array($c->status, ['queued', 'running'], true)),
        ]);
    }

    /**
     * 整段粘贴 "php artisan migrate" 也可以。
     */
    private function withoutPrefix(string $command): string
    {
        $prefix = match ($this->tool) {
            'artisan' => '(php\s+)?artisan',
            'composer' => 'composer',
            default => 'npm|pnpm|yarn|bun',
        };

        return trim((string) preg_replace('~^(?:'.$prefix.')\s+~', '', $command));
    }

    private function agentTool(): string
    {
        return $this->tool === 'node' ? $this->packageManager : $this->tool;
    }

    /**
     * 每个工具的已保存命令；在用户更改之前使用默认值。
     *
     * @param  array<string, list<string>>  $saved
     * @return array<string, list<string>>
     */
    private function savedCommands(array $saved): array
    {
        $out = [];
        foreach (self::DEFAULT_SAVED as $tool => $defaults) {
            $out[$tool] = array_key_exists($tool, $saved) ? array_values($saved[$tool]) : $defaults;
        }

        return $out;
    }
}
