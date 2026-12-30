<?php

namespace App\Livewire\Sites;

use App\Enums\SiteStatus;
use App\Jobs\DeleteSite;
use App\Livewire\Attributes\ForCustomers;
use App\Livewire\Concerns\InstallsAppTemplate;
use App\Models\BackupItem;
use App\Models\CloudflareAccount;
use App\Models\Customer;
use App\Models\DnsZone;
use App\Models\Site;
use App\Models\SiteTraffic;
use App\Models\SystemUser;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Services\Agent\AgentUnavailableException;
use App\Services\Backups\Restores;
use App\Services\Cloudflare\CloudflareException;
use App\Services\Cloudflare\CloudflareSettings;
use App\Services\Cloudflare\CloudflareZones;
use App\Services\Customers\Quotas;
use App\Services\Dns\Zones;
use App\Services\Php\PhpVersions;
use App\Services\Sites\CronJobs;
use App\Services\Sites\SiteCreator;
use App\Support\Hostnames;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithFileUploads;
use Livewire\WithPagination;

#[Layout('components.layouts.app')]
#[Title('Sites · Cpx')]
#[ForCustomers]
class SiteIndex extends Component
{
    use InstallsAppTemplate;
    use WithFileUploads;
    use WithPagination;

    #[Url(as: 'q', except: '')]
    public string $search = '';

    public bool $creating = false;

    public string $domain = '';

    public string $systemUser = '';

    /** 管理员可以为某个客户创建站点（"" 表示不指定）。 */
    #[Url(as: 'customer', except: '')]
    public string $customerId = '';

    /** "" 按域名排序，"traffic" 按本月流量排序。 */
    #[Url(as: 'sort', except: '')]
    public string $sort = '';

    public string $phpVersion = '';

    /**
     * 访客最终访问的地址：一个 Site::PREFER_* 值，或 "only"
     * 表示站点没有 www. 名称。
     */
    public string $address = Site::PREFER_BARE;

    /** @var list<string> */
    public array $phpVersions = [];

    /** 无法使用代理客户端时设置，显示在表单上方。 */
    public ?string $agentError = null;

    /** 用户输入账户名后设为 true；用于停止自动建议。 */
    public bool $userEdited = false;

    /**
     * 新站点的 DNS 去向："local"（本服务器）、"cloudflare"
     * （已连接账户中找到的区域）或 "cloudflare-new"（添加到
     * 已连接的账户）。仅管理员可以选择。
     */
    public string $dns = 'local';

    /** 访客通过 Cloudflare 的代理访问。 */
    public bool $proxied = true;

    /** 新建 Cloudflare 区域所添加到的账户。 */
    public string $cloudflareAccountId = '';

    /**
     * 已连接账户为该域名拥有的区域，以及创建站点时会在其中
     * 更改的内容。
     *
     * @var array{account_id: int, account: string, zone: array<string, mixed>, preview: ?array{zone: string, changes: list<array{name: string, type: string, from: list<string>, to: list<string>}>, kept: int}, error: ?string}|null
     */
    public ?array $cloudflare = null;

    /** 暂停对话框：打开时为 true。 */
    public bool $suspending = false;

    /** 正在暂停的站点；对话框关闭后无意义。 */
    public ?int $suspendId = null;

    /** 显示在暂停页上的原因（仅管理员可以填写）。 */
    public string $suspendReason = '';

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function mount(): void
    {
        // 来自客户页面的 “添加站点”。
        if ($this->customerId !== '' && auth()->user()->is_admin && Customer::whereKey($this->customerId)->exists()) {
            $this->openCreate(app(AgentClient::class), app(Quotas::class));
        } else {
            $this->customerId = '';
        }
    }

    public function openCreate(AgentClient $agent, Quotas $quotas): void
    {
        $this->reset('domain', 'systemUser', 'phpVersion', 'address', 'agentError', 'userEdited', 'templateId', 'answers', 'uploads', 'adminName', 'adminEmail', 'dns', 'cloudflare', 'cloudflareAccountId');
        $this->proxied = app(CloudflareSettings::class)->proxySites();
        $this->resetValidation();
        $this->creating = true;
        $this->updatedCustomerId();

        $customer = $this->customer();
        if ($refusal = $quotas->refusal($customer, 'sites')) {
            $this->phpVersions = [];
            $this->agentError = $refusal;

            return;
        }

        try {
            $installed = array_values($agent->call('php.versions') ?? []);
        } catch (AgentException $e) {
            $this->phpVersions = [];
            $this->agentError = $this->agentMessage($e);

            return;
        }
        $this->phpVersions = $customer?->package ? $customer->package->phpVersionsFrom($installed) : $installed;

        if ($this->phpVersions === []) {
            $this->agentError = $installed === []
                ? __('PHP-FPM is not installed on the server. Install a PHP version first.')
                : __('None of the PHP versions the plan allows is installed on the server.');

            return;
        }
        $this->phpVersion = (string) app(PhpVersions::class)->default($this->phpVersions);
    }

    public function updatedDomain(): void
    {
        if (! $this->userEdited) {
            $this->systemUser = Hostnames::suggestUser(Hostnames::normalize($this->domain));
        }
        $this->lookUpCloudflare();
    }

    public function updatedAddress(): void
    {
        $this->lookUpCloudflare();
    }

    /**
     * 在已连接的 Cloudflare 账户中查找该域名，以及添加站点会
     * 在其中更改的内容。结果会保留几分钟：输入域名时该字段会
     * 反复发起查询。
     */
    public function lookUpCloudflare(): void
    {
        $was = $this->cloudflare !== null;
        $this->cloudflare = null;
        $domain = preg_replace('/^www\./', '', Hostnames::normalize($this->domain));
        if (! auth()->user()->is_admin || ! Hostnames::isValidDomain($domain) || ! $this->cloudflareAccounts()->contains(fn ($a) => $a->status === CloudflareAccount::OK)
            || app(Zones::class)->holding($domain) !== null) {
            if ($was || ! in_array($this->dns, ['local', 'cloudflare-new'], true)) {
                $this->dns = 'local';
            }

            return;
        }
        $www = $this->address !== 'only';
        $found = Cache::remember('cloudflare-find:'.$domain, 300, function () use ($domain) {
            $f = app(CloudflareZones::class)->find($domain);

            return $f === null ? false : ['account_id' => $f['account']->id, 'zone' => $f['zone']];
        });
        $account = $found ? CloudflareAccount::find($found['account_id']) : null;
        if ($account === null) {
            if ($this->dns === 'cloudflare') {
                $this->dns = 'local';
            }

            return;
        }
        $preview = null;
        $error = null;
        try {
            $preview = Cache::remember('cloudflare-preview:'.$domain.':'.($www ? 'www' : 'bare'), 120,
                fn () => app(CloudflareZones::class)->preview($account, $found['zone'], $domain, $www));
        } catch (CloudflareException $e) {
            $error = $e->getMessage();
        }
        $this->cloudflare = [
            'account_id' => $account->id,
            'account' => $found['zone']['account']['name'] ?? $account->label(),
            'zone' => $found['zone'],
            'preview' => $preview,
            'error' => $error,
        ];
        if (! $was) {
            $this->dns = 'cloudflare';
        }
    }

    public function updatedSystemUser(): void
    {
        $this->userEdited = true;
    }

    /**
     * 客户的站点位于其自己的账户下。
     */
    public function updatedCustomerId(): void
    {
        $customer = $this->customer();
        if ($this->templateId !== '' && $customer !== null) {
            $this->adminName = $customer->displayName();
            $this->adminEmail = (string) $customer->email;
        }
        if ($customer !== null) {
            $this->systemUser = $customer->username;
            $this->userEdited = true;
        } elseif (auth()->user()->is_admin && $this->userEdited && $this->systemUser !== '' && Customer::where('username', $this->systemUser)->exists()) {
            $this->systemUser = Hostnames::suggestUser(Hostnames::normalize($this->domain));
            $this->userEdited = false;
        }
    }

    /**
     * “应用”：模板中的问题，其中预填客户姓名和电子邮件，
     * 若服务器具备该 PHP 版本也会预填。
     */
    public function updatedTemplateId(): void
    {
        $this->resetValidation();
        $customer = $this->customer();
        $this->prepareTemplateForm(null, $customer?->displayName(), $customer?->email, Hostnames::normalize($this->domain));
        $php = $this->pickedTemplate()?->php_version;
        if ($php && in_array($php, $this->phpVersions, true)) {
            $this->phpVersion = $php;
        }
    }

    public function create(AgentClient $agent, Quotas $quotas, SiteCreator $creator): void
    {
        $this->domain = Hostnames::normalize($this->domain);
        $customer = $this->customer();
        if ($customer !== null) {
            $this->systemUser = $customer->username;
        }
        $this->systemUser = trim($this->systemUser);
        $template = $this->pickedTemplate();

        $this->validate([
            'domain' => [
                'required',
                fn ($attr, $value, $fail) => Hostnames::isValidDomain($value) ? null : $fail(__('Enter a valid domain, for example example.com.')),
                Rule::unique('sites', 'domain'),
            ],
            'systemUser' => [
                'required',
                'regex:'.Hostnames::SYSTEM_USER_PATTERN,
                Rule::notIn(Hostnames::RESERVED_USERS),
            ],
            'phpVersion' => ['required', Rule::in($this->phpVersions)],
            'address' => ['required', Rule::in([...Site::PREFERRED, 'only'])],
            'templateId' => ['nullable', Rule::in($this->installableTemplates()->pluck('id')->map(fn ($id) => (string) $id)->all())],
        ] + ($template !== null ? $this->templateRules($template) : []), [
            'domain.unique' => __('This domain already belongs to a site.'),
            'systemUser.regex' => __('Must start with a lowercase letter and contain only a-z, 0-9, - and _ (32 at most).'),
            'systemUser.not_in' => __('This name is reserved by the system; choose another name.'),
        ], [
            'domain' => __('domain'),
            'systemUser' => __('system user'),
            'phpVersion' => __('PHP version'),
        ] + ($template ? $this->templateAttributes($template) : []));

        // 属于某个客户的账户，会把站点归到该客户名下，
        // 并受其套餐限制。
        $account = SystemUser::where('name', $this->systemUser)->first();
        if ($account?->customer_id !== null && $customer !== null && $account->customer_id !== $customer->id) {
            $this->addError('systemUser', __('This system user belongs to another customer.'));

            return;
        }
        $owner = $customer ?? $account?->customer;
        if (auth()->user()->isCustomer() && $this->takenByOthers($owner)) {
            $this->addError('domain', __('This domain or its parent domain belongs to another account.'));

            return;
        }
        if ($refusal = $quotas->refusal($owner, 'sites')) {
            $this->agentError = $refusal;

            return;
        }
        if ($template !== null && ($refusal = $quotas->refusal($owner, 'laravel_apps')
            ?? (in_array($template->database, ['mysql', 'postgresql'], true) ? $quotas->refusal($owner, 'databases') : null))) {
            $this->agentError = $refusal;

            return;
        }

        if (! $agent->ping()) {
            $this->agentError = __('The server agent cannot be reached. Check it on the server with "systemctl status cpx-agent".');

            return;
        }

        $cloudflare = $this->cloudflareChoice();
        if (is_string($cloudflare)) {
            $this->addError('dns', $cloudflare);

            return;
        }

        $only = $this->address === 'only';
        $site = $creator->create($this->domain, $this->systemUser, $this->phpVersion, ! $only, $customer, $owner, $only ? Site::PREFER_BARE : $this->address, $cloudflare);
        if ($creator->dnsError !== null) {
            session()->flash('toast', __('The site is being created, but its DNS could not be written to Cloudflare; it is kept on this server. :error', ['error' => $creator->dnsError]));
            $this->redirectRoute('dns.index', navigate: true);

            return;
        }

        // 使用了应用：站点就绪后会安装应用，
        // 其页面会实时显示进度。
        if ($template !== null) {
            $app = $this->startTemplateInstall($template, $site->load('systemUser.customer'));
            session()->flash('toast', __('Creating :domain; :template will be installed next.', ['domain' => $site->domain, 'template' => $template->name]));
            $this->redirectRoute('laravel.show', $app, navigate: true);

            return;
        }

        $this->creating = false;
        $this->dispatch('toast',
            message: __('Creating :domain.', ['domain' => $site->domain]),
            source: $this->getId(),
            undo: ['method' => 'undoCreate', 'args' => [$site->id]],
        );
    }

    /**
     * 站点 DNS 所用的 Cloudflare 区域，null 表示使用本服务器，或
     * 返回无法使用的原因。
     *
     * @return array{account: CloudflareAccount, zone: ?array<string, mixed>, proxied: bool}|string|null
     */
    private function cloudflareChoice(): array|string|null
    {
        if (! auth()->user()->is_admin || $this->dns === 'local') {
            return null;
        }
        if ($this->dns === 'cloudflare') {
            $account = $this->cloudflare !== null ? CloudflareAccount::find($this->cloudflare['account_id']) : null;

            return $account !== null ? ['account' => $account, 'zone' => $this->cloudflare['zone'], 'proxied' => $this->proxied]
                : __('The domain was not found in the connected Cloudflare accounts.');
        }
        $account = $this->cloudflareAccounts()->first(fn ($a) => (string) $a->id === $this->cloudflareAccountId && $a->status === CloudflareAccount::OK);

        return $account !== null ? ['account' => $account, 'zone' => null, 'proxied' => $this->proxied]
            : __('Choose the Cloudflare account to add the domain to.');
    }

    /**
     * 所输入域名的记录将前往的区域，前提是面板中已有该区域。
     */
    private function heldBy(): ?DnsZone
    {
        $domain = preg_replace('/^www\./', '', Hostnames::normalize($this->domain));

        return Hostnames::isValidDomain($domain) ? app(Zones::class)->holding($domain) : null;
    }

    /**
     * @return Collection<int, CloudflareAccount>
     */
    private function cloudflareAccounts(): Collection
    {
        return auth()->user()->is_admin ? CloudflareAccount::orderBy('name')->get() : collect();
    }

    /**
     * 当该域名或其上级域名拥有不属于此客户的 DNS 区域时返回 true：
     * 这样他们的站点就会位于别人的区域中。
     */
    private function takenByOthers(Customer $customer): bool
    {
        return self::zoneTakenByOthers($this->domain, $customer);
    }

    /**
     * 同上，针对 $domain（面板 API 也会调用它）。
     */
    public static function zoneTakenByOthers(string $domain, Customer $customer): bool
    {
        $labels = explode('.', $domain);
        $names = [];
        for ($i = 0; $i < count($labels) - 1; $i++) {
            $names[] = implode('.', array_slice($labels, $i));
        }

        // 只有名称本身不能被接管。其他账户区域中更深层的子域名会获得
        // 自己的区域，并从父区域委派，这样其所有者即可管理其记录。
        return DnsZone::with('site.systemUser')->whereIn('name', $names)->get()
            ->contains(fn (DnsZone $zone) => $zone->name === $domain && ($zone->site === null || ! $customer->owns($zone->site)));
    }

    /**
     * “添加站点” 的撤销：再次删除该站点；若该站点是唯一使用该账户的站点，
     * 也删除其账户，以及随它创建的 DNS 区域。
     */
    public function undoCreate(int $id): void
    {
        $site = Site::visibleTo(auth()->user())->find($id);
        if ($site === null || $site->status === SiteStatus::Deleting) {
            return;
        }
        $site->update(['status' => SiteStatus::Deleting]);
        DeleteSite::dispatch($site, removeUser: true, removeZone: true, removeMail: true);
        $this->dispatch('toast', message: __('Taking :domain back.', ['domain' => $site->domain]));
    }

    /**
     * “删除站点” 的撤销：从删除前刚创建的备份中恢复全部内容，
     * 并重新创建站点。
     */
    public function restoreDeleted(int $itemId, Restores $restores): void
    {
        $item = BackupItem::visibleTo(auth()->user())->with('backup')->where('status', 'succeeded')
            ->whereHas('backup', fn ($q) => $q->where('trigger', 'delete'))->find($itemId);
        if ($item === null) {
            return;
        }
        $result = $restores->start($item, $item->restorable(), false, auth()->user());
        $this->dispatch('toast', message: is_string($result) ? $result : __(':domain is being restored from its backup; follow it on the Backups page.', ['domain' => $item->name]));
    }

    /**
     * 打开暂停对话框；账户已被暂停的站点无需再单独暂停。
     */
    public function openSuspend(int $id): void
    {
        $site = $this->findSite($id);
        if ($site === null || $site->status->isBusy() || $site->isSuspended()) {
            return;
        }
        $this->resetValidation();
        $this->suspendId = $site->id;
        $this->suspendReason = '';
        $this->suspending = true;
    }

    /**
     * 暂停站点：vhost 改为只返回 503 和暂停页，站点的计划任务一并停下。
     * 服务器拒绝时恢复原状。
     */
    public function suspend(AgentClient $agent, CronJobs $cron): void
    {
        $site = $this->suspendId === null ? null : $this->findSite($this->suspendId);
        if ($site === null || $site->status->isBusy() || $site->isSuspended()) {
            $this->suspending = false;

            return;
        }
        if (! auth()->user()->is_admin) {
            // 暂停页上的原因只有管理员可以写。
            $this->suspendReason = '';
        }
        $this->validate(['suspendReason' => ['nullable', 'string', 'max:120']], [], ['suspendReason' => __('Reason (shown on the page)')]);

        $before = ['suspended_at' => $site->suspended_at, 'suspend_reason' => $site->suspend_reason, 'suspended_by' => $site->suspended_by];
        $site->update([
            'suspended_at' => now(),
            'suspend_reason' => trim($this->suspendReason) !== '' ? trim($this->suspendReason) : null,
            'suspended_by' => auth()->id(),
        ]);
        try {
            $agent->call('site.apply', $site->agentSpec(), config('cpx.agent.job_timeout'));
        } catch (AgentException $e) {
            $site->update($before);
            $this->suspending = false;
            $this->dispatch('toast', message: __('The site could not be suspended: :value', ['value' => $this->agentMessage($e)]));

            return;
        }
        $this->syncCron($site, $cron);
        $this->suspending = false;
        $this->dispatch('toast',
            message: __(':domain is suspended; visitors see the suspension page.', ['domain' => $site->domain]),
            source: $this->getId(),
            undo: ['method' => 'resume', 'args' => [$site->id]],
        );
    }

    /**
     * 恢复站点：把 vhost 写回正常状态，并重新启用它的计划任务。客户只能
     * 恢复自己按下的暂停，管理员暂停的站点要由管理员恢复。
     */
    public function resume(int $id, AgentClient $agent, CronJobs $cron): void
    {
        $site = $this->findSite($id);
        if ($site === null || $site->status->isBusy() || ! $site->suspendedBySite()) {
            return;
        }
        if (! auth()->user()->is_admin && $site->suspended_by !== auth()->id()) {
            $this->dispatch('toast', message: __('Only your hosting provider can resume this site.'));

            return;
        }
        $before = ['suspended_at' => $site->suspended_at, 'suspend_reason' => $site->suspend_reason, 'suspended_by' => $site->suspended_by];
        $site->update(['suspended_at' => null, 'suspend_reason' => null, 'suspended_by' => null]);
        try {
            $agent->call('site.apply', $site->agentSpec(), config('cpx.agent.job_timeout'));
        } catch (AgentException $e) {
            $site->update($before);
            $this->dispatch('toast', message: __('The site could not be resumed: :value', ['value' => $this->agentMessage($e)]));

            return;
        }
        $this->syncCron($site, $cron);
        $this->dispatch('toast', message: __(':domain is online again.', ['domain' => $site->domain]));
    }

    /**
     * 站点自己的暂停开关同时决定它的计划任务是否运行；这里把决定写进
     * crontab。失败不阻塞暂停本身，下次保存任务时会再同步。
     */
    private function syncCron(Site $site, CronJobs $cron): void
    {
        try {
            $cron->apply($site);
        } catch (AgentException) {
            // 计划任务仍是暂停前的状态；站点本身已经切换完成。
        }
    }

    private function findSite(int $id): ?Site
    {
        return Site::visibleTo(auth()->user())->with('systemUser.customer')->find($id);
    }

    public function render(): View
    {
        $user = auth()->user();
        $sites = Site::visibleTo($user)
            ->with('systemUser.customer', 'preview')
            ->when($this->search !== '', fn ($q) => $q->where(function ($q) {
                $term = '%'.str_replace(['%', '_'], ['\%', '\_'], mb_strtolower($this->search)).'%';
                $q->where('domain', 'like', $term)
                    ->orWhereHas('systemUser', fn ($u) => $u->where('name', 'like', $term));
            }))
            ->when($this->sort === 'traffic', fn ($q) => $q->orderByRaw('coalesce((select bytes from site_traffic where site_traffic.site_id = sites.id and month = ?), 0) desc',
                [now(config('cpx.timezone'))->startOfMonth()->toDateString()]))
            ->orderBy('domain')
            ->paginate(25);
        $traffic = SiteTraffic::whereIn('site_id', $sites->pluck('id'))->where('month', now(config('cpx.timezone'))->startOfMonth()->toDateString())->pluck('bytes', 'site_id');

        return view('livewire.sites.index', [
            'sites' => $sites,
            'traffic' => $traffic,
            'customers' => $user->is_admin && $this->creating ? Customer::orderByRaw('lower(coalesce(company, name))')->get(['id', 'company', 'name']) : collect(),
            'templates' => $this->creating ? $this->installableTemplates() : collect(),
            'picked' => $picked = ($this->creating ? $this->pickedTemplate() : null),
            'summary' => $picked ? $this->templateSummary($picked, null) : '',
            'busy' => $sites->getCollection()->contains(fn (Site $s) => $s->status->isBusy()),
            'cloudflareAccounts' => $this->creating ? $this->cloudflareAccounts()->where('status', CloudflareAccount::OK)->values() : collect(),
            'heldBy' => $this->creating && $user->is_admin ? $this->heldBy() : null,
        ]);
    }

    /**
     * 新站点所属的客户：当前登录的客户，或管理员所选
     * 的客户。
     */
    private function customer(): ?Customer
    {
        $user = auth()->user();
        if ($user->isCustomer()) {
            return $user->customer()->with('package')->first();
        }

        return $user->is_admin && $this->customerId !== '' ? Customer::with('package')->find((int) $this->customerId) : null;
    }

    private function agentMessage(AgentException $e): string
    {
        return $e instanceof AgentUnavailableException
            ? __('The server agent cannot be reached. Check it on the server with "systemctl status cpx-agent".')
            : __('The server agent returned an error: :reason', ['reason' => $e->reason]);
    }
}
