<?php

namespace App\Livewire\Customers;

use App\Jobs\ApplySitePhp;
use App\Models\Customer;
use App\Models\Package;
use App\Models\SystemUser;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Services\Customers\Customers;
use App\Services\Customers\Quotas;
use App\Support\Hostnames;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * 客户与套餐：客户及其相对于套餐的用量，
 * 以及套餐本身。
 */
#[Layout('components.layouts.app')]
#[Title('Customers & Plans · Cpx')]
class CustomerIndex extends Component
{
    use WithPagination;

    /** customers 或 plans。 */
    #[Url(except: 'customers')]
    public string $tab = 'customers';

    #[Url(as: 'q', except: '')]
    public string $search = '';

    /** @var list<int> */
    public array $selected = [];

    // 删除所选
    public bool $deletingSelected = false;

    public bool $deleteSites = false;

    public string $confirmDelete = '';

    // 添加客户
    public bool $creating = false;

    public string $company = '';

    public string $name = '';

    public string $email = '';

    public string $phone = '';

    public string $username = '';

    /** 用户手动输入自己的账户名后为 true。 */
    public bool $usernameTouched = false;

    public ?int $packageId = null;

    /** 添加客户后显示一次：其邀请链接。 */
    public ?string $inviteLink = null;

    public ?int $invitedId = null;

    // 添加套餐 / 编辑
    public bool $editingPackage = false;

    public ?int $packageEditId = null;

    public string $pkgName = '';

    /** @var array<string, string> 按输入保存的限制；磁盘和流量单位为 GB，'' 表示不限。 */
    public array $limits = [];

    /** @var list<string> */
    public array $features = [];

    public bool $allPhp = true;

    /** @var list<string> */
    public array $pkgPhp = [];

    public bool $pkgDefault = false;

    /** 套餐站点可获得的 memory_limit 上限（MB）；'' 表示不限制。 */
    public string $pkgPhpMemory = '';

    /** @var list<string> */
    public array $installedPhp = [];

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function updatedTab(): void
    {
        $this->selected = [];
        $this->resetPage();
    }

    public function openCreate(): void
    {
        $this->reset('company', 'name', 'email', 'phone', 'username', 'usernameTouched');
        $this->packageId = Package::default()?->id;
        $this->resetValidation();
        $this->creating = true;
    }

    public function updatedCompany(): void
    {
        $this->suggest();
    }

    public function updatedName(): void
    {
        $this->suggest();
    }

    public function updatedUsername(): void
    {
        $this->usernameTouched = true;
    }

    public function create(Customers $customers): void
    {
        $this->company = trim($this->company);
        $this->name = trim($this->name);
        $this->email = mb_strtolower(trim($this->email));
        $this->username = trim($this->username);
        $this->validate([
            'company' => ['nullable', 'max:120'],
            'name' => ['required', 'max:100'],
            'email' => ['required', 'email', 'max:190', Rule::unique('users', 'email')],
            'phone' => ['nullable', 'max:40', 'regex:/^[0-9+() .-]+$/'],
            'username' => ['required', 'max:32', 'regex:'.Hostnames::SYSTEM_USER_PATTERN, Rule::notIn(Hostnames::RESERVED_USERS), Rule::unique('customers', 'username'),
                function ($attr, $value, $fail) {
                    $account = SystemUser::where('name', $value)->first();
                    if ($account !== null && $account->customer_id !== null) {
                        $fail(__('This system user belongs to another customer.'));
                    }
                }],
            'packageId' => ['required', Rule::exists('packages', 'id')],
        ], [
            'email.unique' => __('A panel account with this email address already exists.'),
            'username.regex' => __('Must start with a lowercase letter and contain only a-z, 0-9, - and _ (32 at most).'),
            'username.unique' => __('This system user belongs to another customer.'),
            'username.not_in' => __('This name is used by the system.'),
            'phone.regex' => __('The phone number is not valid.'),
        ], [
            'company' => __('company name'), 'name' => __('contact person'), 'email' => 'email', 'phone' => 'phone',
            'username' => __('system user'), 'packageId' => 'package',
        ]);

        [$customer, $invite] = $customers->create([
            'company' => $this->company ?: null,
            'name' => $this->name,
            'email' => $this->email,
            'phone' => trim($this->phone) ?: null,
            'username' => $this->username,
            'package_id' => $this->packageId,
        ]);
        Quotas::forget();
        $this->creating = false;
        $this->invitedId = $customer->id;
        $this->inviteLink = route('invitation', $invite);
    }

    public function closeInvite(): void
    {
        $this->reset('inviteLink', 'invitedId');
    }

    public function suspendSelected(Customers $customers): void
    {
        $done = [];
        foreach (Customer::whereIn('id', $this->selected)->whereNull('suspended_at')->get() as $customer) {
            $customers->suspend($customer);
            $done[] = $customer->id;
        }
        $this->selected = [];
        if ($done !== []) {
            $this->dispatch('toast',
                message: count($done) === 1 ? __('Customer suspended.') : __(':done customer suspended.|:done customers suspended.', ['done' => count($done)]),
                source: $this->getId(),
                undo: ['method' => 'undoSuspend', 'args' => [$done]],
            );
        }
    }

    /**
     * @param  list<int>  $ids
     */
    public function undoSuspend(array $ids, Customers $customers): void
    {
        foreach (Customer::whereIn('id', $ids)->get() as $customer) {
            $customers->unsuspend($customer);
        }
    }

    public function restore(int $id, Customers $customers): void
    {
        $customer = Customer::onlyTrashed()->find($id);
        if ($customer !== null && $customers->restore($customer)) {
            Quotas::forget();
            $this->dispatch('toast', message: __(':name undone.', ['name' => $customer->displayName()]));
        }
    }

    public function openDeleteSelected(): void
    {
        if ($this->selectedCustomers()->isEmpty()) {
            return;
        }
        $this->reset('deleteSites', 'confirmDelete');
        $this->resetValidation();
        $this->deletingSelected = true;
    }

    /**
     * 在撤销窗口结束后删除所选客户，与客户自己的页面一样：
     * 单个客户需要通过输入其系统用户确认，多个则需要输入数量。
     */
    public function deleteSelected(Customers $customers): void
    {
        $this->resetValidation();
        $targets = $this->selectedCustomers();
        if ($targets->isEmpty()) {
            $this->deletingSelected = false;

            return;
        }
        if (trim($this->confirmDelete) !== $this->deleteConfirmation($targets)) {
            $this->addError('confirmDelete', $targets->count() === 1
                ? __('Type the system user exactly.')
                : __('Type the number of selected customers.'));

            return;
        }
        foreach ($targets as $customer) {
            $customers->delete($customer, $this->deleteSites);
        }
        Quotas::forget();
        $this->selected = [];
        $this->deletingSelected = false;
        $minutes = Customers::UNDO_SECONDS / 60;
        $this->dispatch('toast',
            message: $targets->count() === 1
                ? __(':name will be deleted. You can undo it from the list within :undo_seconds minutes.', ['name' => $targets->first()->displayName(), 'undo_seconds' => $minutes])
                : trans_choice(':count customer will be deleted. You can undo it from the list within :undo_seconds minutes.|:count customers will be deleted. You can undo it from the list within :undo_seconds minutes.', $targets->count(), ['count' => $targets->count(), 'undo_seconds' => $minutes]),
            source: $this->getId(),
            undo: ['method' => 'undoDelete', 'args' => [$targets->pluck('id')->all()]],
        );
    }

    /**
     * @param  list<int>  $ids
     */
    public function undoDelete(array $ids, Customers $customers): void
    {
        foreach (Customer::onlyTrashed()->whereIn('id', $ids)->get() as $customer) {
            $customers->restore($customer);
        }
        Quotas::forget();
    }

    public function openPackage(AgentClient $agent, ?int $id = null): void
    {
        $package = $id ? Package::find($id) : null;
        $this->resetValidation();
        $this->packageEditId = $package?->id;
        $this->pkgName = $package->name ?? '';
        $this->limits = [];
        foreach (Package::LIMITS as $key => [$column]) {
            $value = $package?->{$column};
            $this->limits[$key] = match (true) {
                $value === null => '',
                $key === 'disk' => rtrim(rtrim(number_format($value / 1024, 2, '.', ''), '0'), '.'),
                default => (string) $value,
            };
        }
        $this->features = $package
            ? array_keys(array_filter(Package::FEATURES, fn ($f) => $package->{$f[0]}))
            : ['laravel', 'mail', 'dns'];
        $this->allPhp = $package?->php_versions === null;
        $this->pkgPhp = $package->php_versions ?? [];
        $this->pkgDefault = (bool) $package?->is_default;
        $this->pkgPhpMemory = $package ? (string) $package->max_php_memory_mb : '512';
        try {
            $this->installedPhp = array_values($agent->call('php.versions') ?? []);
        } catch (AgentException) {
            $this->installedPhp = [];
        }
        // 套餐允许但已不再安装的版本仍会列出。
        $this->installedPhp = array_values(array_unique([...$this->installedPhp, ...$this->pkgPhp]));
        sort($this->installedPhp);
        $this->editingPackage = true;
    }

    public function savePackage(): void
    {
        $this->pkgName = trim($this->pkgName);
        $this->limits = array_map(fn ($v) => str_replace(',', '.', trim((string) $v)), $this->limits);
        $rules = ['pkgName' => ['required', 'max:60', Rule::unique('packages', 'name')->ignore($this->packageEditId)]];
        foreach (array_keys(Package::LIMITS) as $key) {
            $rules["limits.{$key}"] = in_array($key, ['disk', 'traffic'], true)
                ? ['nullable', 'numeric', 'min:0', 'max:1000000']
                : ['nullable', 'integer', 'min:0', 'max:100000'];
        }
        $rules['features'] = ['array'];
        $rules['features.*'] = [Rule::in(array_keys(Package::FEATURES))];
        $rules['pkgPhp'] = ['array', $this->allPhp ? 'nullable' : 'min:1'];
        $rules['pkgPhp.*'] = ['regex:/^\d+\.\d+$/'];
        $this->pkgPhpMemory = trim($this->pkgPhpMemory);
        $rules['pkgPhpMemory'] = ['nullable', 'integer', 'min:32', 'max:65536'];
        $this->validate($rules, [
            'pkgName.unique' => __('A plan with this name already exists.'),
            'pkgPhp.min' => __('Choose at least one PHP version or allow all of them.'),
        ], array_merge(['pkgName' => __('plan name'), 'pkgPhpMemory' => __('PHP memory limit')], array_combine(
            array_map(fn ($k) => "limits.{$k}", array_keys(Package::LIMITS)),
            array_map(fn ($l) => mb_strtolower($l[1]), Package::LIMITS),
        )));

        $data = ['name' => $this->pkgName, 'is_default' => $this->pkgDefault];
        foreach (Package::LIMITS as $key => [$column]) {
            $value = $this->limits[$key] ?? '';
            $data[$column] = $value === '' ? null : (int) round($key === 'disk' ? (float) $value * 1024 : (float) $value);
        }
        foreach (Package::FEATURES as $key => [$column]) {
            $data[$column] = in_array($key, $this->features, true);
        }
        // 命令和 Tinker 属于 Laravel 工具包。
        $data['allow_shell'] = $data['allow_shell'] && $data['allow_laravel'];
        $data['php_versions'] = $this->allPhp ? null : array_values($this->pkgPhp);
        $data['max_php_memory_mb'] = $this->pkgPhpMemory === '' ? null : (int) $this->pkgPhpMemory;

        $package = $this->packageEditId ? Package::findOrFail($this->packageEditId) : new Package;
        if ($package->exists && $package->is_default && ! $this->pkgDefault) {
            // 始终存在一个默认套餐；要更改它请选择另一个。
            $data['is_default'] = true;
        }
        $package->fill($data);
        // 站点在下次写入池配置时采用该套餐的 PHP 限制。
        $phpChanged = $package->exists && $package->isDirty(['allow_php_settings', 'max_php_memory_mb']);
        $package->save();
        if ($phpChanged) {
            foreach ($package->customers as $customer) {
                ApplySitePhp::forCustomer($customer);
            }
        }
        if ($package->is_default) {
            Package::whereKeyNot($package->id)->update(['is_default' => false]);
        }
        Quotas::forget();
        $this->editingPackage = false;
        $this->dispatch('toast', message: $this->packageEditId ? __('Plan saved; it applies to its customers at once.') : __('Plan added.'));
    }

    public function deletePackage(int $id): void
    {
        $package = Package::withCount('customers')->find($id);
        if ($package === null) {
            return;
        }
        if ($package->customers_count > 0 || $package->is_default) {
            $this->dispatch('toast', message: $package->is_default
                ? __('The default plan cannot be deleted. Make another plan the default first.')
                : __('Customers use this plan. Move them to another plan first.'));

            return;
        }
        $attributes = $package->only($package->getFillable());
        $package->delete();
        $this->dispatch('toast', message: __('Plan :name deleted.', ['name' => $attributes['name']]), source: $this->getId(),
            undo: ['method' => 'undoDeletePackage', 'args' => [$attributes]]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function undoDeletePackage(array $attributes): void
    {
        $attributes = array_intersect_key($attributes, array_flip((new Package)->getFillable()));
        if (isset($attributes['name']) && Package::where('name', $attributes['name'])->doesntExist()) {
            Package::create(['is_default' => false] + $attributes);
        }
    }

    public function render(Quotas $quotas): View
    {
        $customers = Customer::withTrashed()
            ->with('package', 'user')
            ->withCount('sites')
            ->when($this->search !== '', fn ($q) => $q->search($this->search))
            ->orderByRaw('deleted_at is not null')
            ->orderByRaw('lower(coalesce(company, name))')
            ->paginate(25);
        $reports = $customers->getCollection()->mapWithKeys(fn (Customer $c) => [$c->id => $quotas->report($c)]);

        return view('livewire.customers.index', [
            'customers' => $customers,
            'reports' => $reports,
            'packages' => Package::withCount('customers')->orderBy('id')->get(),
            'total' => Customer::count(),
            'toDelete' => $this->deletingSelected ? $this->selectedCustomers() : collect(),
        ]);
    }

    /**
     * 所选客户中尚未被删除的。
     *
     * @return Collection<int, Customer>
     */
    private function selectedCustomers(): Collection
    {
        return Customer::whereIn('id', $this->selected)->withCount('sites')->orderByRaw('lower(coalesce(company, name))')->get();
    }

    /**
     * 删除 $targets 需要输入的内容：单个客户的系统用户，
     * 否则为数量。
     *
     * @param  Collection<int, Customer>  $targets
     */
    private function deleteConfirmation(Collection $targets): string
    {
        return $targets->count() === 1 ? $targets->first()->username : (string) $targets->count();
    }

    /**
     * 根据公司（或联系人）建议账户名，直到用户输入自己的名称。
     */
    private function suggest(): void
    {
        if ($this->usernameTouched) {
            return;
        }
        $from = trim($this->company) ?: trim($this->name);
        $this->username = $from === '' ? '' : app(Customers::class)->suggestUsername($from);
    }
}
