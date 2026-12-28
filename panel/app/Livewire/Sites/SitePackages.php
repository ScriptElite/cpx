<?php

namespace App\Livewire\Sites;

use App\Livewire\Attributes\ForCustomers;
use App\Models\Site;
use App\Models\SiteCommand;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Services\Laravel\CommandLine;
use App\Services\Laravel\LaravelApps;
use App\Services\Sites\SiteTools;
use Illuminate\Contracts\View\View;
use InvalidArgumentException;
use Livewire\Attributes\Json;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Renderless;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * 任意站点上的 Composer 与 Node.js：包含 composer.json 或 package.json 的
 * 文件夹；以站点账户身份在所选文件夹中运行一键命令和输入的命令，并实时
 * 显示输出；以及站点命令所使用的 Node.js 版本。
 */
#[Layout('components.layouts.app')]
#[ForCustomers('shell')]
class SitePackages extends Component
{
    public int $siteId;

    /** composer 或 node。 */
    #[Url(as: 'tool')]
    public string $tool = 'composer';

    /** 文件夹，相对于站点目录。 */
    public string $path = '';

    public string $packageManager = 'npm';

    public string $command = '';

    public string $node = '';

    public ?int $shownId = null;

    /** @var array{composer: string, node: array<string, string>, default_node: string, projects: list<array<string, mixed>>}|null */
    public ?array $tools = null;

    public function mount(int $site, SiteTools $tools): void
    {
        $site = Site::visibleTo(auth()->user())->findOrFail($site);
        $this->siteId = $site->id;
        if (! in_array($this->tool, ['composer', 'node'], true)) {
            $this->tool = 'composer';
        }
        $this->node = (string) $site->node_version;
        $this->tools = $tools->scan($site->load('systemUser'));
        $this->pickProject();
        $this->shownId = $site->commands()->value('id');
    }

    private function site(): Site
    {
        return Site::visibleTo(auth()->user())->with('systemUser.customer.package', 'laravelApp')->findOrFail($this->siteId);
    }

    public function updatedTool(): void
    {
        if (! in_array($this->tool, ['composer', 'node'], true)) {
            $this->tool = 'composer';
        }
        $this->command = '';
        $this->resetValidation();
        $this->pickProject();
    }

    public function updatedPath(): void
    {
        if ($this->tool === 'node' && ($project = $this->project()) !== null) {
            $this->packageManager = $project['manager'] ?? 'npm';
        }
    }

    /**
     * 第一个包含当前标签页项目文件的文件夹。
     */
    private function pickProject(): void
    {
        $key = $this->tool === 'composer' ? 'composer' : 'node';
        $first = collect($this->tools['projects'] ?? [])->first(fn ($p) => $p[$key] ?? false);
        if ($first !== null) {
            $this->path = (string) $first['path'];
            $this->updatedPath();
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    private function project(): ?array
    {
        return collect($this->tools['projects'] ?? [])->firstWhere('path', $this->path);
    }

    public function refreshScan(SiteTools $tools): void
    {
        $this->tools = $tools->scan($this->site());
    }

    public function run(SiteTools $tools): void
    {
        $this->command = trim($this->command);
        $this->validate([
            'command' => ['required', 'max:4000'],
            'packageManager' => ['in:'.implode(',', LaravelApps::PACKAGE_MANAGERS)],
            'path' => ['max:200', 'regex:~^(?:[A-Za-z0-9._-]+(?:/[A-Za-z0-9._-]+)*)?$~', 'not_regex:~(^|/)\.\.?(/|$)~'],
        ], ['command.required' => __('Write a command.'), 'path.*' => __('Choose a folder inside the site folder.')]);
        $line = $this->withoutPrefix($this->command);
        try {
            CommandLine::split($line);
        } catch (InvalidArgumentException $e) {
            $this->addError('command', $e->getMessage());

            return;
        }
        $site = $this->site();
        if ($site->commands()->whereIn('status', ['queued', 'running'])->count() >= SiteTools::MAX_RUNNING) {
            $this->addError('command', __('At most 3 commands can run at once; wait for one to finish.'));

            return;
        }
        $tool = $this->tool === 'node' ? $this->packageManager : 'composer';
        $this->shownId = $tools->run($site, $tool, $this->path, $line, auth()->user())->id;
    }

    public function pick(string $command): void
    {
        $this->command = $command;
    }

    /**
     * 保存站点命令使用的 Node.js 版本；留空表示使用
     * 服务器的默认值。
     */
    public function saveNode(): void
    {
        $site = $this->site();
        $installed = array_keys($this->tools['node'] ?? []);
        if ($this->node !== '' && (! preg_match(SiteTools::NODE_LINE, $this->node) || ! in_array($this->node, array_map('strval', $installed), true))) {
            $this->node = (string) $site->node_version;

            return;
        }
        $before = (string) $site->node_version;
        if ($before === $this->node) {
            return;
        }
        $site->update(['node_version' => $this->node === '' ? null : $this->node]);
        $this->dispatch('toast',
            message: $this->node === '' ? __('Commands will run with the server\'s default Node.js version.') : __('Commands will run with Node.js :line.', ['line' => $this->node]),
            source: $this->getId(),
            undo: ['method' => 'undoNode', 'args' => [$before]],
        );
    }

    public function undoNode(string $line): void
    {
        $this->node = $line;
        $this->saveNode();
    }

    public function show(int $id): void
    {
        $this->shownId = SiteCommand::where('site_id', $this->siteId)->find($id)?->id;
    }

    /**
     * 站点某条命令从 $offset 开始的日志。
     *
     * @return array{data: string, offset: int, more: bool, done: bool, error?: string}|null
     */
    #[Json, Renderless]
    public function readRun(string $run, int $offset = 0): ?array
    {
        $site = Site::visibleTo(auth()->user())->findOrFail($this->siteId);
        $command = SiteCommand::where('site_id', $site->id)->where('run', $run)->first();
        if ($command === null) {
            return null;
        }
        try {
            $chunk = app(AgentClient::class)->call('laravel.run.read', ['domain' => $site->domain, 'run' => $run, 'offset' => max(0, $offset)]);
        } catch (AgentException) {
            return ['data' => '', 'offset' => $offset, 'more' => false, 'done' => false, 'error' => __('The server agent cannot be reached.')];
        }
        $next = (int) ($chunk['offset'] ?? 0);

        return [
            'data' => (string) ($chunk['data'] ?? ''),
            'offset' => $next,
            'more' => $next < (int) ($chunk['size'] ?? 0),
            'done' => ! $command->isBusy(),
        ];
    }

    /**
     * 整段粘贴的 "composer install" 或 "npm run build" 也能处理。
     */
    private function withoutPrefix(string $command): string
    {
        $prefix = $this->tool === 'composer' ? 'composer' : 'npm|pnpm|yarn|bun';

        return trim((string) preg_replace('~^(?:'.$prefix.')\s+~', '', $command));
    }

    public function render(): View
    {
        $site = $this->site();
        $key = $this->tool === 'composer' ? 'composer' : 'node';
        $recent = $site->commands()->limit(10)->get();
        $project = $this->project();

        return view('livewire.sites.packages', [
            'site' => $site,
            'projects' => collect($this->tools['projects'] ?? [])->filter(fn ($p) => $p[$key] ?? false)->values(),
            'project' => $project,
            'quick' => [
                ...SiteTools::QUICK[$key],
                ...($key === 'node' ? array_map(fn ($s) => 'run '.$s, array_diff($project['scripts'] ?? [], ['build'])) : []),
            ],
            'recent' => $recent,
            'shown' => $this->shownId ? ($recent->firstWhere('id', $this->shownId) ?? SiteCommand::where('site_id', $site->id)->find($this->shownId)) : null,
            'busy' => $recent->contains(fn (SiteCommand $c) => $c->isBusy()),
            'directory' => '/home/'.$site->systemUser->name.'/web/'.$site->domain.($this->path !== '' ? '/'.$this->path : ''),
        ])->title(__('Composer and Node.js · :domain · Cpx', ['domain' => $site->domain]));
    }
}
