<?php

namespace App\Livewire\Laravel;

use App\Enums\SiteStatus;
use App\Livewire\Concerns\InstallsAppTemplate;
use App\Livewire\Concerns\PicksGitRepository;
use App\Models\Customer;
use App\Models\Database;
use App\Models\DatabaseUser;
use App\Models\LaravelApp;
use App\Models\Site;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Services\Customers\Quotas;
use App\Services\Databases\Databases;
use App\Services\Databases\DatabaseServers;
use App\Services\Git\GitAccounts;
use App\Services\Git\GitProviderException;
use App\Services\Git\GitProviders;
use App\Services\Laravel\LaravelApps;
use App\Services\Laravel\PhpConstraint;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithFileUploads;
use Livewire\WithPagination;

/**
 * 此服务器上的所有 Laravel 应用、安装向导以及
 * 对站点上已有应用的扫描。
 */
#[Layout('components.layouts.app')]
#[Title('Laravel · Cpx')]
class LaravelIndex extends Component
{
    use InstallsAppTemplate;
    use PicksGitRepository;
    use WithFileUploads;
    use WithPagination;

    /** 向导中提供的 Git 主机：标签和主机名。 */
    public const PROVIDERS = ['github' => ['GitHub', 'github.com'], 'gitlab' => ['GitLab', 'gitlab.com'], 'bitbucket' => ['Bitbucket', 'bitbucket.org'], 'other' => ['Another address', null]];

    /** 只有管理员和客户（在其自己的站点上）才能安装和接管应用。 */
    public const ADMIN_METHODS = ['openInstall', 'install', 'backToForm', 'scan', 'adopt', 'undoAdopt'];

    /** 新项目所需的 PHP（Laravel 13）。 */
    public const NEW_PROJECT_PHP = '^8.3';

    #[Url(as: 'q', except: '')]
    public string $search = '';

    public bool $installing = false;

    /** form，或在显示私有仓库的部署密钥时为其键。 */
    public string $step = 'form';

    public ?int $siteId = null;

    public string $source = 'create';

    public string $kit = '';

    public string $provider = 'github';

    public string $repository = '';

    public bool $private = false;

    public string $branch = 'main';

    public string $phpVersion = '';

    public string $database = 'sqlite';

    public string $dbDriver = 'mysql';

    public string $dbHost = '127.0.0.1';

    public string $dbPort = '3306';

    public string $dbName = '';

    public string $dbUser = '';

    public string $dbPassword = '';

    /** “新数据库”：服务器以及账户前缀之后的名称。 */
    public string $newDbServer = '';

    public string $newDbSuffix = 'laravel';

    public bool $frontend = true;

    public string $packageManager = 'npm';

    public bool $worker = true;

    public bool $scheduler = true;

    public ?string $deployKey = null;

    /** 即使可以使用主机的列表，也手动输入仓库地址。 */
    public bool $typeAddress = false;

    /** 通过该账户添加到所选仓库的部署密钥。 */
    #[Locked]
    public ?string $remoteKeyId = null;

    /** 无法将部署密钥添加到所选仓库的原因。 */
    public ?string $keyError = null;

    /** @var list<string> */
    public array $phpVersions = [];

    public ?string $agentError = null;

    public bool $scanning = false;

    /** @var list<array<string, mixed>>|null */
    public ?array $found = null;

    public int $scannedSites = 0;

    public function mount(): void
    {
        // 来自站点页面的“安装 Laravel”。
        $site = Site::visibleTo(auth()->user())->find((int) request()->query('site'));
        if ($site !== null && $site->laravelApp()->doesntExist()) {
            $this->openInstall(app(AgentClient::class), app(Quotas::class), $site->id);
        }
        // 从连接 Git 账户返回：表单保持离开时的状态。
        $provider = request()->query('provider');
        if (request()->query('source') === 'git' && is_string($provider) && isset(self::PROVIDERS[$provider])) {
            if (! $this->installing) {
                $this->openInstall(app(AgentClient::class), app(Quotas::class));
            }
            $this->source = 'git';
            $this->provider = $provider;
        }
    }

    protected function pickingFrom(): ?string
    {
        return $this->source === 'git' && ! $this->typeAddress && isset($this->gitHosts()[$this->provider]) ? $this->provider : null;
    }

    protected function pickerReturnPath(string $provider): string
    {
        return route('laravel.index', array_filter(['site' => $this->siteId, 'source' => 'git', 'provider' => $provider]), false);
    }

    public function updatedProvider(): void
    {
        $this->resetPicker();
        $this->typeAddress = false;
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function openInstall(AgentClient $agent, Quotas $quotas, ?int $siteId = null): void
    {
        if (($refusal = $quotas->refusal($this->customer(), 'laravel_apps')) !== null) {
            $this->dispatch('toast', message: $refusal, source: $this->getId());

            return;
        }
        $this->reset('step', 'siteId', 'source', 'kit', 'provider', 'repository', 'private', 'branch', 'phpVersion', 'database', 'dbDriver', 'dbHost',
            'dbPort', 'dbName', 'dbUser', 'dbPassword', 'newDbSuffix', 'frontend', 'packageManager', 'worker', 'scheduler', 'deployKey', 'agentError', 'typeAddress', 'remoteKeyId', 'keyError',
            'templateId', 'answers', 'uploads', 'adminName', 'adminEmail');
        $this->resetPicker();
        $this->resetValidation();
        $this->installing = true;
        // 服务器有数据库服务器时使用其自带的数据库。
        $servers = app(DatabaseServers::class);
        $this->newDbServer = (string) $servers->defaultServer();
        if ($this->newDbServer !== '') {
            $this->database = 'new';
        }
        try {
            $this->phpVersions = array_values($agent->call('php.versions') ?? []);
            if (($package = $this->customer()?->package) !== null) {
                $this->phpVersions = $package->phpVersionsFrom($this->phpVersions);
            }
        } catch (AgentException $e) {
            $this->phpVersions = [];
            $this->agentError = __('The server agent cannot be reached: :reason', ['reason' => ($e->reason ?: $e->getMessage())]);
        }
        $this->siteId = $siteId ?? $this->freeSites()->first()?->id;
        $this->updatedSiteId();
    }

    public function updatedSiteId(): void
    {
        $site = $this->siteId ? Site::visibleTo(auth()->user())->find($this->siteId) : null;
        if ($site !== null) {
            $this->phpVersion = $site->php_version;
        }
        if ($this->source === 'template') {
            $this->prepareTemplateForm($site);
        }
    }

    public function updatedSource(): void
    {
        if ($this->source === 'template') {
            $this->templateId = $this->templateId !== '' ? $this->templateId : (string) ($this->installableTemplates()->first()?->id ?? '');
            $this->updatedTemplateId();
        }
    }

    public function updatedTemplateId(): void
    {
        $this->resetValidation();
        $this->prepareTemplateForm($this->siteId ? Site::visibleTo(auth()->user())->find($this->siteId) : null);
    }

    /**
     * 从模板安装：数据库、代码和设置都来自模板；
     * 只询问站点和模板的问题。
     */
    private function installTemplate(): void
    {
        $template = $this->pickedTemplate();
        if ($template === null) {
            $this->addError('templateId', __('Choose a template.'));

            return;
        }
        $this->validate(['siteId' => $this->rules()['siteId']] + $this->templateRules($template), [
            'siteId.required' => __('Choose a site.'),
        ], $this->templateAttributes($template));
        $site = Site::visibleTo(auth()->user())->with('systemUser.customer')->findOrFail($this->siteId);
        if (($refusal = $this->templateRefusal($template, $site)) !== null) {
            $this->agentError = $refusal;

            return;
        }
        $app = $this->startTemplateInstall($template, $site);
        session()->flash('toast', __('Installation started. You can follow the steps live on this page.'));
        $this->redirectRoute('laravel.show', $app, navigate: true);
    }

    public function updatedDbDriver(): void
    {
        $this->dbPort = $this->dbDriver === 'pgsql' ? '5432' : '3306';
    }

    /**
     * 校验表单；对于私有仓库，先显示部署密钥。
     */
    public function install(AgentClient $agent, LaravelApps $apps, Quotas $quotas, GitAccounts $accounts, GitProviders $providers): void
    {
        if ($this->source === 'template') {
            $this->installTemplate();

            return;
        }
        $picked = null;
        if ($this->pickingFrom() !== null) {
            $picked = $this->pickedRepository();
            if ($picked === null) {
                return;
            }
            // 所选仓库始终使用部署密钥获取。
            $this->repository = $picked['repo']['ssh_url'];
            $this->private = true;
        }
        $this->repository = trim($this->repository);
        $this->branch = trim($this->branch);
        $this->validate($this->rules(), [
            'siteId.required' => __('Choose a site.'),
            'repository.required_if' => __('Enter the repository address.'),
            'repository.regex' => __('The repository address must look like "user/repository", https://… or git@….'),
            'branch.regex' => __('The branch or tag name is not valid.'),
        ], [
            'phpVersion' => __('PHP version'),
            'dbName' => __('database name'),
            'dbUser' => __('username'),
            'dbHost' => 'server',
            'dbPort' => 'port',
            'newDbSuffix' => __('database name'),
        ]);
        $site = Site::visibleTo(auth()->user())->with('systemUser')->findOrFail($this->siteId);
        if (($refusal = $quotas->refusal($site->customer(), 'laravel_apps')) !== null) {
            $this->agentError = $refusal;

            return;
        }
        $newDb = $this->database === 'new' ? Databases::prefix($site->systemUser).$this->newDbSuffix : null;
        if ($newDb !== null) {
            if (($refusal = $quotas->refusal($site->customer(), 'databases')) !== null) {
                $this->agentError = $refusal;

                return;
            }
            if (Database::withTrashed()->where('server', $this->newDbServer)->where('name', $newDb)->exists()
                || DatabaseUser::withTrashed()->where('server', $this->newDbServer)->where('name', Str::limit($newDb, Databases::MAX_USER, ''))->exists()) {
                $this->addError('newDbSuffix', __('A database or user named :new_db already exists; enter another name.', ['new_db' => $newDb]));

                return;
            }
        }

        if ($this->source === 'git' && $this->private && $this->step === 'form') {
            try {
                $this->deployKey = $agent->call('laravel.key', [
                    'domain' => $site->domain, 'user' => $site->systemUser->name, 'php_version' => $site->php_version,
                ], config('cpx.agent.job_timeout'))['public_key'] ?? null;
            } catch (AgentException $e) {
                $this->agentError = __('The deploy key could not be created: :reason', ['reason' => ($e->reason ?: $e->getMessage())]);

                return;
            }
            $this->remoteKeyId = $this->keyError = null;
            if ($picked !== null && $this->deployKey !== null) {
                try {
                    $this->remoteKeyId = $accounts->addDeployKey($picked['account'], $picked['repo']['name'], $accounts->keyTitle($site->domain), $this->deployKey);
                } catch (GitProviderException $e) {
                    $this->keyError = __('The deploy key could not be added: :reason', ['reason' => $e->getMessage()]);
                }
            }
            if ($this->remoteKeyId === null) {
                $this->step = 'key';

                return;
            }
        }

        $database = null;
        $db = ['driver' => $this->dbDriver, 'host' => $this->dbHost, 'port' => $this->dbPort, 'database' => $this->dbName, 'username' => $this->dbUser, 'password' => $this->dbPassword];
        if ($newDb !== null) {
            // 现在创建数据库及其用户，以便第一个 .env 可以
            // 携带它们；密码只写入那里。
            $password = Databases::password();
            $user = Str::limit($newDb, Databases::MAX_USER, '');
            try {
                $database = app(Databases::class)->create($site, $this->newDbServer, $newDb, $user, $password);
            } catch (AgentException $e) {
                $this->agentError = __('The database could not be created: :reason', ['reason' => $e->reason]);

                return;
            }
            $db = $database->connection($user, $password);
        }

        $app = $apps->install($site, [
            'source' => $this->source,
            'kit' => $this->kit,
            'repository' => $this->repositoryUrl(),
            'branch' => $this->branch,
            'php_version' => $this->phpVersion,
            'database' => $newDb !== null ? 'existing' : $this->database,
            'db' => $db,
            'frontend' => $this->frontend,
            'package_manager' => $this->packageManager,
            'worker' => $this->worker,
            'scheduler' => $this->scheduler,
        ], auth()->user());
        if ($this->deployKey !== null) {
            $app->update(['deploy_key' => $this->deployKey]);
        }
        if ($database !== null) {
            $app->update(['database_id' => $database->id]);
        }
        $hookError = null;
        if ($picked !== null) {
            $app->update(['git_account_id' => $picked['account']->id, 'remote_repository' => $picked['repo']['name'], 'remote_key_id' => $this->remoteKeyId]);
            $hookError = $accounts->linkWebhook($app, $providers->webhookUrl($app->webhook_token), pullRequests: true);
        }

        session()->flash('toast', $hookError === null
            ? __('Installation started. You can follow the steps live on this page.')
            : __('Installation started. :reason', ['reason' => $hookError]));
        $this->redirectRoute('laravel.show', $app, navigate: true);
    }

    public function backToForm(): void
    {
        $this->step = 'form';
    }

    /**
     * 在 Cpx 中尚无 Laravel 应用的站点上查找 Laravel 应用。
     */
    public function scan(AgentClient $agent): void
    {
        $this->scanning = true;
        $this->found = null;
        $this->agentError = null;
        $sites = $this->freeSites();
        $this->scannedSites = $sites->count();
        if ($sites->isEmpty()) {
            $this->found = [];

            return;
        }
        try {
            $found = $agent->call('laravel.scan', [
                'sites' => $sites->map(fn (Site $s) => ['domain' => $s->domain, 'user' => $s->systemUser->name])->values()->all(),
            ], config('cpx.agent.job_timeout')) ?? [];
        } catch (AgentException $e) {
            $this->agentError = __('The scan could not run: :reason', ['reason' => ($e->reason ?: $e->getMessage())]);

            return;
        }
        $byDomain = $sites->keyBy('domain');
        $this->found = collect($found)->map(function (array $f) use ($byDomain) {
            $site = $byDomain[$f['domain']] ?? null;

            return $site === null ? null : [
                'site_id' => $site->id,
                'domain' => $site->domain,
                'path' => $f['path'],
                'laravel' => $f['laravel'] ?? '',
                'php_requirement' => $f['php_requirement'] ?? '',
                'package_manager' => $f['package_manager'] ?? '',
                'php' => $site->php_version,
                'compatible' => ($f['php_requirement'] ?? '') === '' ? null : PhpConstraint::allows($f['php_requirement'], $site->php_version),
                'served' => ($site->web_root ?? 'public_html') === $f['path'].'/public',
            ];
        })->filter()->values()->all();
    }

    /**
     * 就地管理找到的应用。
     */
    public function adopt(int $index, LaravelApps $apps, Quotas $quotas): void
    {
        $f = $this->found[$index] ?? null;
        $site = $f ? Site::visibleTo(auth()->user())->find($f['site_id']) : null;
        if ($site === null || $site->laravelApp()->exists()) {
            return;
        }
        if (($refusal = $quotas->refusal($site->customer(), 'laravel_apps')) !== null) {
            $this->dispatch('toast', message: $refusal, source: $this->getId());

            return;
        }
        $before = $site->web_root;
        $app = $apps->adopt($site, $f);
        unset($this->found[$index]);
        $this->found = array_values($this->found);
        $this->dispatch('toast',
            message: __(':domain was connected to Cpx.', ['domain' => $site->domain]),
            source: $this->getId(),
            undo: ['method' => 'undoAdopt', 'args' => [$app->id, $before]],
        );
    }

    public function undoAdopt(int $id, ?string $webRoot, LaravelApps $apps): void
    {
        $app = LaravelApp::with('site')->whereHas('site', fn ($q) => $q->visibleTo(auth()->user()))->find($id);
        if ($app !== null && $app->source === 'existing' && $app->deployments()->doesntExist()) {
            $apps->forget($app, $webRoot);
        }
    }

    public function render(): View
    {
        $apps = LaravelApp::query()
            ->select('laravel_apps.*')
            ->with('site.systemUser', 'latestDeployment')
            ->withSum('workers', 'processes')
            ->withCount('previews')
            // 预览环境列在其应用下方。
            ->whereNull('preview_of_id')
            ->when(! auth()->user()->is_admin, fn ($q) => $q->where(fn ($q) => $q
                ->whereIn('laravel_apps.id', auth()->user()->laravelMemberships()->select('laravel_app_id'))
                ->when(auth()->user()->isCustomer(), fn ($q) => $q->orWhereHas('site', fn ($s) => $s->visibleTo(auth()->user())))))
            ->when($this->search !== '', function ($q) {
                $term = '%'.str_replace(['%', '_'], ['\%', '\_'], mb_strtolower($this->search)).'%';
                $q->whereHas('site', fn ($s) => $s->where('domain', 'like', $term));
            })
            ->join('sites', 'sites.id', '=', 'laravel_apps.site_id')
            ->orderBy('sites.domain')
            ->paginate(25);

        return view('livewire.laravel.index', [
            'apps' => $apps,
            'busy' => $apps->getCollection()->contains(fn (LaravelApp $a) => $a->status->isBusy() || $a->latestDeployment?->status->isBusy()),
            'sites' => $this->installing ? $this->freeSites() : collect(),
            'dbServers' => $this->installing ? collect(app(DatabaseServers::class)->installed())->mapWithKeys(fn ($s) => [$s => app(DatabaseServers::class)->label($s)])->all() : [],
            'dbPrefix' => $this->installing && ($site = $this->freeSites()->firstWhere('id', $this->siteId)) ? Databases::prefix($site->systemUser) : '',
            'canInstall' => auth()->user()->is_admin || auth()->user()->isCustomer(),
            'picker' => $this->installing ? $this->picker() : null,
            'hosts' => $this->installing ? $this->gitHosts() : [],
            'templates' => $this->installing ? $this->installableTemplates() : collect(),
            'picked' => $picked = ($this->installing && $this->source === 'template' ? $this->pickedTemplate() : null),
            'summary' => $picked ? $this->templateSummary($picked, $this->freeSites()->firstWhere('id', $this->siteId)) : '',
        ]);
    }

    /**
     * 没有 Laravel 应用的活动站点。
     *
     * @return Collection<int, Site>
     */
    private function freeSites(): Collection
    {
        return Site::visibleTo(auth()->user())
            ->with('systemUser')
            ->where('status', SiteStatus::Active)
            ->whereDoesntHave('laravelApp')
            ->whereDoesntHave('preview')
            ->orderBy('domain')
            ->get();
    }

    /**
     * 当前登录的客户，其他人则为 null。
     */
    private function customer(): ?Customer
    {
        return auth()->user()->isCustomer() ? auth()->user()->customer : null;
    }

    /**
     * @return array<string, mixed>
     */
    private function rules(): array
    {
        $git = $this->source === 'git';

        return [
            'siteId' => ['required', Rule::exists('sites', 'id')->where('status', SiteStatus::Active->value), Rule::unique('laravel_apps', 'site_id')],
            'source' => ['required', Rule::in(['create', 'git', 'template'])],
            'kit' => [Rule::in(array_keys(LaravelApps::STARTER_KITS))],
            'provider' => [Rule::in(array_keys(self::PROVIDERS))],
            'repository' => ['required_if:source,git', 'nullable', 'max:300', 'regex:'.LaravelApps::REPOSITORY_PATTERN],
            'branch' => ['nullable', 'max:200', 'regex:~^[A-Za-z0-9][A-Za-z0-9._/-]*$~', 'not_regex:~\.\.~'],
            'phpVersion' => array_filter([
                'required',
                $this->phpVersions !== [] ? Rule::in($this->phpVersions) : null,
                ! $git ? fn ($attr, $value, $fail) => PhpConstraint::allows(self::NEW_PROJECT_PHP, $value) === false
                    ? $fail(__('Laravel 13 needs PHP 8.3 or later.')) : null : null,
            ]),
            'database' => ['required', Rule::in(['sqlite', 'existing', 'none', ...(app(DatabaseServers::class)->installed() !== [] ? ['new'] : [])])],
            'newDbServer' => ['required_if:database,new', 'nullable', Rule::in(app(DatabaseServers::class)->installed())],
            'newDbSuffix' => ['required_if:database,new', 'nullable', 'regex:'.Databases::NAME_PATTERN, 'max:30'],
            'dbDriver' => ['required_if:database,existing', Rule::in(array_keys(LaravelApps::DB_DRIVERS))],
            'dbHost' => ['required_if:database,existing', 'nullable', 'max:255', 'regex:/^[A-Za-z0-9.:_\/-]+$/'],
            'dbPort' => ['required_if:database,existing', 'nullable', 'integer', 'between:1,65535'],
            'dbName' => ['required_if:database,existing', 'nullable', 'max:64', 'regex:/^[A-Za-z0-9_.-]+$/'],
            'dbUser' => ['required_if:database,existing', 'nullable', 'max:64'],
            'dbPassword' => ['nullable', 'max:255'],
            'packageManager' => [Rule::in(LaravelApps::PACKAGE_MANAGERS)],
        ];
    }

    /**
     * Git 获取时使用的仓库地址：所选主机上的 "owner/name"，
     * 私有仓库则通过 SSH 使用部署密钥。
     */
    private function repositoryUrl(): ?string
    {
        if ($this->source !== 'git') {
            return null;
        }
        $repo = $this->repository;
        $host = self::PROVIDERS[$this->provider][1] ?? 'github.com';
        if (preg_match('~^[\w.-]+/[\w.-]+$~', $repo)) {
            $path = preg_replace('~\.git$~', '', $repo).'.git';

            return $this->private ? "git@{$host}:{$path}" : "https://{$host}/{$path}";
        }
        if ($this->private && preg_match('~^https://([A-Za-z0-9.-]+)/(.+)$~', $repo, $m)) {
            return "git@{$m[1]}:".preg_replace('~\.git$~', '', $m[2]).'.git';
        }

        return $repo;
    }
}
