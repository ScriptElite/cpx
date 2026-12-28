<?php

namespace App\Livewire\Sites;

use App\Enums\GitDeploymentStatus;
use App\Livewire\Attributes\ForCustomers;
use App\Livewire\Concerns\PicksGitRepository;
use App\Models\GitDeployment;
use App\Models\GitRepository;
use App\Models\Site;
use App\Services\Agent\AgentException;
use App\Services\Git\GitAccounts;
use App\Services\Git\GitProviders;
use App\Services\Sites\GitDeploys;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Json;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Renderless;
use Livewire\Component;

/**
 * Git 部署：站点的文件夹（默认为 public_html，也可另行选择）的内容来自
 * Git 仓库。“Deploy” 会把分支最新的提交检出到该文件夹；每次推送时也可由
 * webhook 自动执行。仓库未跟踪的文件会保留。可以返回任意一次部署，也可
 * 撤销第一次部署，从而恢复被它覆盖的文件。
 *
 * 连接了 GitHub、GitLab 或 Bitbucket 账户后，可从列表中选择仓库；
 * 随后 Cpx 会为其添加部署密钥和 webhook，并在断开仓库时删除二者。
 */
#[Layout('components.layouts.app')]
#[ForCustomers]
class SiteGit extends Component
{
    use PicksGitRepository;

    public int $siteId;

    /** github、gitlab 或 bitbucket 表示从账户列表中选择；'' 表示手动输入地址。 */
    public string $gitSource = '';

    /** 关联所选仓库时主机拒绝的内容。 */
    public array $linkErrors = [];

    public string $repository = '';

    public string $branch = 'main';

    public string $path = 'public_html';

    public string $token = '';

    public bool $clearToken = false;

    public string $commands = '';

    public bool $editing = false;

    public bool $showingKey = false;

    public ?string $publicKey = null;

    public ?int $logId = null;

    public ?int $rollbackId = null;

    public bool $undoing = false;

    public bool $disconnecting = false;

    public function mount(int $site): void
    {
        $this->siteId = Site::visibleTo(auth()->user())->findOrFail($site)->id;
        $hosts = $this->gitHosts();
        $asked = (string) request()->query('source', '');
        $this->gitSource = match (true) {
            isset($hosts[$asked]) => $asked,
            default => collect(array_keys($hosts))->first(fn ($p) => $this->gitAccount($p) !== null) ?? array_key_first($hosts) ?? '',
        };
    }

    protected function pickingFrom(): ?string
    {
        return $this->gitSource !== '' && isset($this->gitHosts()[$this->gitSource]) ? $this->gitSource : null;
    }

    protected function pickerReturnPath(string $provider): string
    {
        return route('sites.git', [$this->siteId, 'source' => $provider], false);
    }

    public function updatedGitSource(): void
    {
        $this->resetPicker();
        $this->resetValidation();
    }

    private function site(): Site
    {
        return Site::visibleTo(auth()->user())->with('systemUser', 'laravelApp', 'gitRepository')->findOrFail($this->siteId);
    }

    private function repo(): ?GitRepository
    {
        return GitRepository::with('site.systemUser')->where('site_id', $this->siteId)->first();
    }

    private function deployment(int $id): ?GitDeployment
    {
        $repo = $this->repo();

        return $repo ? GitDeployment::where('git_repository_id', $repo->id)->find($id) : null;
    }

    /**
     * 通过表单连接仓库；使用 SSH 地址时会显示需要添加到仓库的
     * 部署密钥。
     */
    public function connect(GitDeploys $deploys, GitAccounts $accounts, GitProviders $providers): void
    {
        $site = $this->site();
        if ($site->laravelApp !== null || $site->gitRepository !== null) {
            return;
        }
        $picked = null;
        if ($this->pickingFrom() !== null) {
            $picked = $this->pickedRepository();
            if ($picked === null) {
                return;
            }
            $this->repository = $picked['repo']['ssh_url'];
            $this->token = '';
        }
        $this->validateForm();
        $repo = GitRepository::create([
            'site_id' => $site->id,
            'repository' => $this->repository,
            'branch' => $this->branch,
            'path' => $this->path,
            'token' => $this->token !== '' && str_starts_with($this->repository, 'https://') ? $this->token : null,
            'commands' => $this->commands !== '' ? $this->commands : null,
        ]);
        $this->token = '';
        $this->linkErrors = [];
        if ($picked !== null) {
            try {
                $key = $deploys->key($repo);
            } catch (AgentException $e) {
                // 尚未向仓库添加任何内容：重新开始。
                $repo->delete();
                $this->dispatch('toast', message: __('The deploy key could not be created: :reason', ['reason' => $e->reason ?: $e->getMessage()]));

                return;
            }
            $linked = $accounts->link($repo, $picked['account'], $picked['repo']['name'], $key, $providers->webhookUrl($repo->webhook_token), pullRequests: false);
            $this->linkErrors = $linked['errors'];
            $this->resetPicker();
            if (! $linked['key']) {
                $this->publicKey = $key;
                $this->showingKey = true;
            }
            $label = GitProviders::LABELS[$picked['account']->provider];
            $this->dispatch('toast', message: match (true) {
                $linked['key'] && $linked['hook'] => __('Repository connected; deploy key and webhook added to :provider. "Deploy" puts the files into the :path folder.', ['provider' => $label, 'path' => $repo->path]),
                $linked['key'] => __('Repository connected and deploy key added to :provider; the webhook could not be added.', ['provider' => $label]),
                default => __('Repository connected; add the deploy key to the repository by hand.'),
            });

            return;
        }
        if ($repo->usesKey()) {
            $this->showKey($deploys);
        }
        $this->dispatch('toast', message: __('Repository connected. "Deploy" puts its files into :path.', ['path' => $repo->path]));
    }

    private function validateForm(): void
    {
        $this->repository = trim($this->repository);
        $this->branch = trim($this->branch);
        $this->path = trim(trim($this->path), '/');
        $this->token = trim($this->token);
        $this->commands = trim(str_replace("\r\n", "\n", $this->commands));
        $this->validate([
            'repository' => ['required', 'max:300', 'regex:'.GitDeploys::REPOSITORY_PATTERN, 'not_regex:~\.\.~'],
            'branch' => ['required', 'max:200', 'regex:'.GitDeploys::BRANCH_PATTERN, 'not_regex:~\.\.~'],
            'path' => ['required', 'max:200', 'regex:~^[A-Za-z0-9_][A-Za-z0-9._-]*(/[A-Za-z0-9_][A-Za-z0-9._-]*)*$~', 'not_regex:~(^|/)\.\.?(/|$)|^laravel(/|$)~'],
            'token' => ['nullable', 'max:500', 'regex:~^\S*$~'],
            'commands' => ['nullable', 'max:16000'],
        ], [
            'repository.regex' => __('The repository address must look like https://… or git@….'),
            'path.regex' => __('Enter a folder inside the site folder, such as public_html.'),
            'path.not_regex' => __('Enter a folder inside the site folder, such as public_html.'),
        ], ['repository' => __('repository'), 'branch' => __('branch'), 'path' => __('target folder'), 'token' => __('access key'), 'commands' => __('commands')]);
    }

    public function openSettings(): void
    {
        $repo = $this->repo();
        if ($repo === null) {
            return;
        }
        $this->resetValidation();
        $this->repository = $repo->repository;
        $this->branch = $repo->branch;
        $this->path = $repo->path;
        $this->commands = (string) $repo->commands;
        $this->token = '';
        $this->clearToken = false;
        $this->editing = true;
    }

    public function saveSettings(GitAccounts $accounts): void
    {
        $repo = $this->repo();
        if ($repo === null) {
            return;
        }
        $this->validateForm();
        if ($repo->remote_repository !== null && $this->repository !== $repo->repository) {
            // 换成了另一个仓库：添加到旧仓库的密钥和 webhook 会被删除。
            $accounts->unlink($repo);
        }
        $before = $repo->only(['repository', 'branch', 'path', 'commands']);
        $token = match (true) {
            ! str_starts_with($this->repository, 'https://'), $this->clearToken => null,
            $this->token !== '' => $this->token,
            default => $repo->token,
        };
        $repo->update([
            'repository' => $this->repository,
            'branch' => $this->branch,
            'path' => $this->path,
            'commands' => $this->commands !== '' ? $this->commands : null,
            'token' => $token,
        ]);
        $this->editing = false;
        $this->token = '';
        $this->dispatch('toast',
            message: __('Git deployment settings saved; they apply from the next deploy.'),
            source: $this->getId(),
            undo: ['method' => 'restoreSettings', 'args' => [$before]],
        );
    }

    /**
     * 已保存设置的撤销（访问令牌保持当前值不变）。
     *
     * @param  array<string, string|null>  $settings
     */
    public function restoreSettings(array $settings): void
    {
        $this->repo()?->update(array_intersect_key($settings, array_flip(['repository', 'branch', 'path', 'commands'])));
    }

    public function setAutoDeploy(bool $on): void
    {
        $this->repo()?->update(['auto_deploy' => $on]);
        $this->dispatch('toast', message: $on ? __('Automatic deploys turned on.') : __('Automatic deploys turned off.'));
    }

    public function deploy(GitDeploys $deploys): void
    {
        $repo = $this->repo();
        if ($repo === null || $repo->hasRunningDeployment() || $repo->site->isSuspended()) {
            return;
        }
        $deployment = $deploys->deploy($repo, auth()->user());
        $this->logId = $deployment->id;
        $this->dispatch('toast', message: __('Deploy #:number started: branch :branch → :path.', ['number' => $deployment->number, 'branch' => $repo->branch, 'path' => $repo->path]));
    }

    public function showLog(int $id): void
    {
        $this->logId = $this->deployment($id)?->id;
    }

    public function closeLog(): void
    {
        $this->logId = null;
    }

    public function confirmRollback(int $id): void
    {
        $this->rollbackId = $this->deployment($id)?->id;
    }

    public function rollback(GitDeploys $deploys): void
    {
        $repo = $this->repo();
        $to = $this->rollbackId ? $this->deployment($this->rollbackId) : null;
        $this->rollbackId = null;
        if ($repo === null || $to === null || $to->commit === null || $repo->hasRunningDeployment()) {
            return;
        }
        $live = $repo->deployments()->where('commit', $repo->live_commit)->whereIn('status', [GitDeploymentStatus::Succeeded, GitDeploymentStatus::CommandsFailed])->first();
        $deployment = $deploys->rollback($repo, $to, auth()->user());
        $this->logId = $deployment->id;
        $this->dispatch('toast',
            message: __('Returning to release #:number.', ['number' => $to->number]),
            source: $this->getId(),
            undo: $live ? ['method' => 'undoRollback', 'args' => [$deployment->id, $live->id]] : null,
        );
    }

    /**
     * 返回更早一次部署的撤销：回到此前处于正式状态的那次部署。
     */
    public function undoRollback(int $rollbackId, int $previousId, GitDeploys $deploys): void
    {
        $repo = $this->repo();
        $previous = $this->deployment($previousId);
        if ($repo === null || $previous === null) {
            return;
        }
        $rollback = $this->deployment($rollbackId);
        if ($rollback?->status === GitDeploymentStatus::Queued) {
            // 尚未开始：直接不运行即可。
            $rollback->delete();

            return;
        }
        $deploys->rollback($repo, $previous, auth()->user());
    }

    public function undoFirst(GitDeploys $deploys): void
    {
        $this->undoing = false;
        $repo = $this->repo();
        if ($repo === null || $repo->hasRunningDeployment() || $deploys->firstDeploy($repo) === null) {
            return;
        }
        $deployment = $deploys->undoFirst($repo, auth()->user());
        $this->logId = $deployment->id;
        $this->dispatch('toast', message: __('Undoing the first deploy: the deployed files are removed and the earlier files restored.'));
    }

    public function showKey(GitDeploys $deploys): void
    {
        $repo = $this->repo();
        if ($repo === null) {
            return;
        }
        try {
            $this->publicKey = $deploys->key($repo);
            $this->showingKey = true;
        } catch (AgentException $e) {
            $this->dispatch('toast', message: __('The deploy key could not be created: :reason', ['reason' => $e->reason ?: $e->getMessage()]));
        }
    }

    public function disconnect(GitDeploys $deploys, GitAccounts $accounts): void
    {
        $this->disconnecting = false;
        $repo = $this->repo();
        if ($repo === null || $repo->hasRunningDeployment()) {
            return;
        }
        $accounts->unlink($repo);
        try {
            $deploys->disconnect($repo);
        } catch (AgentException $e) {
            $this->dispatch('toast', message: __('The server could not remove the repository: :reason', ['reason' => $e->reason ?: $e->getMessage()]));

            return;
        }
        $this->reset('repository', 'branch', 'path', 'token', 'commands', 'logId', 'rollbackId', 'publicKey', 'linkErrors');
        $this->dispatch('toast', message: __('Repository disconnected; the files stay in :path.', ['path' => $repo->path]));
    }

    /**
     * 此站点某次部署从 $offset 开始的日志，供 <x-run-log> 使用。
     *
     * @return array{data: string, offset: int, more: bool, done: bool, error?: string}|null
     */
    #[Json, Renderless]
    public function readRun(string $run, int $offset = 0): ?array
    {
        $repo = $this->repo();

        return $repo === null ? null : app(GitDeploys::class)->read($repo, $run, $offset);
    }

    public function render(GitDeploys $deploys): View
    {
        $site = $this->site();
        $repo = $site->gitRepository?->setRelation('site', $site);
        $deployments = $repo ? $repo->deployments()->limit(30)->get() : collect();
        $live = $repo?->live_commit;

        return view('livewire.sites.git', [
            'site' => $site,
            'repo' => $repo,
            'deployments' => $deployments,
            'busy' => $deployments->contains(fn (GitDeployment $d) => $d->status->isBusy()),
            'liveDeployment' => $live ? $deployments->first(fn (GitDeployment $d) => $d->commit === $live && $d->status->isLive()) : null,
            'firstDeploy' => $repo ? $deploys->firstDeploy($repo) : null,
            'log' => $this->logId ? $deployments->firstWhere('id', $this->logId) : null,
            'rollbackTo' => $this->rollbackId ? $deployments->firstWhere('id', $this->rollbackId) : null,
            'hosts' => $this->gitHosts(),
            'picker' => $repo === null ? $this->picker() : null,
        ])->title(__('Git deployment · :domain · Cpx', ['domain' => $site->domain]));
    }
}
