<?php

namespace App\Livewire\Customers;

use App\Jobs\ApplySitePhp;
use App\Models\Customer;
use App\Models\Package;
use App\Models\Site;
use App\Models\SystemUser;
use App\Services\Agent\AgentException;
use App\Services\Customers\Customers;
use App\Services\Customers\DiskQuotas;
use App\Services\Customers\Quotas;
use App\Services\Customers\Usage;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * 单个客户：相对于其套餐的用量、其站点，以及其联系信息、
 * 套餐和登录。
 */
#[Layout('components.layouts.app')]
class CustomerShow extends Component
{
    public int $customerId;

    /** usage、sites 或 info。 */
    #[Url(except: 'usage')]
    public string $tab = 'usage';

    public string $company = '';

    public string $name = '';

    public string $email = '';

    public string $phone = '';

    public string $notes = '';

    public ?int $packageId = null;

    /** 磁盘限制：套餐（套餐自带的）、自定义或不限。 */
    public string $diskMode = 'package';

    /** 自定义磁盘限制，单位为 GB。 */
    public ?string $diskGb = null;

    public bool $suspending = false;

    public string $reason = '';

    public bool $deleting = false;

    public string $confirmName = '';

    public bool $deleteSites = false;

    public bool $attaching = false;

    public ?int $accountId = null;

    public ?string $inviteLink = null;

    public ?string $agentError = null;

    /**
     * 接收 id 而非绑定的模型，与 SiteShow 一样。
     */
    public function mount(int $customer): void
    {
        $this->customerId = Customer::findOrFail($customer)->id;
        $this->fillInfo();
    }

    public function measure(Usage $usage, DiskQuotas $quotas): void
    {
        $this->agentError = null;
        try {
            $usage->measureDisk($this->customer()->systemUsers()->get());
            $quotas->sync($this->customer());
        } catch (AgentException $e) {
            $this->agentError = __('The disk could not be measured: :reason', ['reason' => ($e->reason ?: $e->getMessage())]);

            return;
        }
        $this->dispatch('toast', message: __('Disk usage measured.'));
    }

    public function saveInfo(Customers $customers, DiskQuotas $quotas): void
    {
        $customer = $this->customer();
        $this->email = mb_strtolower(trim($this->email));
        $this->diskGb = $this->diskGb === null ? null : str_replace(',', '.', trim($this->diskGb));
        $this->validate([
            'diskMode' => ['required', Rule::in(['package', 'custom', 'unlimited'])],
            'diskGb' => ['exclude_unless:diskMode,custom', 'required', 'numeric', 'min:0.1', 'max:100000'],
            'company' => ['nullable', 'max:120'],
            'name' => ['required', 'max:100'],
            'email' => ['required', 'email', 'max:190', Rule::unique('users', 'email')->ignore($customer->user?->id)],
            'phone' => ['nullable', 'max:40', 'regex:/^[0-9+() .-]+$/'],
            'notes' => ['nullable', 'max:5000'],
            'packageId' => ['required', Rule::exists('packages', 'id')],
        ], [
            'email.unique' => __('A panel account with this email address already exists.'),
            'phone.regex' => __('The phone number is not valid.'),
        ], ['company' => __('company name'), 'name' => __('contact person'), 'email' => 'email', 'phone' => 'phone', 'notes' => 'notes', 'packageId' => 'package', 'diskGb' => __('disk limit')]);

        $packageChanged = $customer->package_id !== (int) $this->packageId;
        $disk = [
            'disk_override' => $this->diskMode !== 'package',
            'disk_override_mb' => $this->diskMode === 'custom' ? (int) round((float) $this->diskGb * 1024) : null,
        ];
        $diskChanged = $packageChanged || $disk['disk_override'] !== $customer->disk_override || $disk['disk_override_mb'] !== $customer->disk_override_mb;
        $customer->update([
            'company' => trim($this->company) ?: null,
            'name' => trim($this->name),
            'email' => $this->email,
            'phone' => trim($this->phone) ?: null,
            'notes' => trim($this->notes) ?: null,
            'package_id' => $this->packageId,
            ...$disk,
        ]);
        // 登录账户使用相同的姓名和地址。
        $customer->user?->update(['name' => $customer->name, 'email' => $customer->email]);
        Quotas::forget();
        if ($packageChanged) {
            // 新套餐的 PHP 内存限制会应用到站点。
            ApplySitePhp::forCustomer($customer);
        }
        if ($diskChanged) {
            try {
                $quotas->sync($customer->fresh());
            } catch (AgentException) {
                // cpx:disk-quota 会在五分钟内应用。
            }
        }
        $this->dispatch('toast', message: __('Customer details saved.'));
    }

    public function newInvite(Customers $customers): void
    {
        $this->inviteLink = route('invitation', $customers->newInvite($this->customer()));
    }

    public function closeInvite(): void
    {
        $this->inviteLink = null;
    }

    public function openSuspend(): void
    {
        $this->reason = '';
        $this->suspending = true;
    }

    public function suspend(Customers $customers): void
    {
        $this->validate(['reason' => ['nullable', 'max:200']]);
        $customers->suspend($this->customer(), trim($this->reason) ?: null);
        $this->suspending = false;
        $this->dispatch('toast', message: __('Customer suspended. Their sites show the suspension page.'), source: $this->getId(),
            undo: ['method' => 'unsuspend', 'args' => []]);
    }

    public function unsuspend(Customers $customers): void
    {
        $customers->unsuspend($this->customer());
        $this->dispatch('toast', message: __('Customer is active again.'));
    }

    public function openDelete(): void
    {
        $this->reset('confirmName', 'deleteSites');
        $this->resetValidation();
        $this->deleting = true;
    }

    public function delete(Customers $customers): void
    {
        $customer = $this->customer();
        if ($this->confirmName !== $customer->username) {
            $this->addError('confirmName', __('Type the system user exactly.'));

            return;
        }
        $customers->delete($customer, $this->deleteSites);
        Quotas::forget();
        session()->flash('toast', __(':name will be deleted. You can undo it from the list within :undo_seconds minutes.', ['name' => $customer->displayName(), 'undo_seconds' => (Customers::UNDO_SECONDS / 60)]));
        $this->redirectRoute('customers.index', navigate: true);
    }

    public function openAttach(): void
    {
        $this->accountId = $this->freeAccounts()->first()?->id;
        $this->resetValidation();
        $this->attaching = true;
    }

    public function attach(Customers $customers): void
    {
        $account = $this->freeAccounts()->firstWhere('id', $this->accountId);
        if ($account === null) {
            $this->addError('accountId', __('Choose an account to link.'));

            return;
        }
        $customers->attach($this->customer(), $account);
        Quotas::forget();
        $this->attaching = false;
        $this->dispatch('toast', message: __('Account :name and its sites were linked to the customer.', ['name' => $account->name]), source: $this->getId(),
            undo: ['method' => 'undoAttach', 'args' => [$account->id]]);
    }

    public function undoAttach(int $accountId, Customers $customers): void
    {
        $account = SystemUser::where('customer_id', $this->customerId)->find($accountId);
        if ($account !== null) {
            $customers->detach($this->customer(), $account);
            Quotas::forget();
        }
    }

    public function detach(int $accountId, Customers $customers): void
    {
        $account = SystemUser::where('customer_id', $this->customerId)->find($accountId);
        if ($account === null) {
            return;
        }
        $customers->detach($this->customer(), $account);
        Quotas::forget();
        $this->dispatch('toast', message: __('Account :name was unlinked from the customer; its sites stay on the server.', ['name' => $account->name]), source: $this->getId(),
            undo: ['method' => 'undoDetach', 'args' => [$account->id]]);
    }

    public function undoDetach(int $accountId, Customers $customers): void
    {
        $account = SystemUser::whereNull('customer_id')->find($accountId);
        if ($account !== null) {
            $customers->attach($this->customer(), $account);
            Quotas::forget();
        }
    }

    public function render(Quotas $quotas, DiskQuotas $diskQuotas): View
    {
        $customer = $this->customer();
        if ($customer === null) {
            return view('livewire.customers.gone');
        }

        return view('livewire.customers.show', [
            'customer' => $customer,
            'report' => $quotas->report($customer),
            'measuredAt' => $customer->systemUsers()->max('disk_measured_at'),
            'accounts' => $customer->systemUsers()->with(['sites' => fn ($q) => $q->whereDoesntHave('preview')->with('certificate', 'laravelApp')->orderBy('domain')])->orderBy('name')->get(),
            'freeAccounts' => $this->attaching ? $this->freeAccounts() : collect(),
            'packages' => Package::orderBy('id')->get(),
            'enforcing' => $diskQuotas->enforcing(),
        ])->title($customer->displayName().' · Cpx');
    }

    /**
     * 不属于任何客户且至少拥有一个站点的账户。
     *
     * @return Collection<int, SystemUser>
     */
    private function freeAccounts()
    {
        return SystemUser::whereNull('customer_id')
            ->whereHas('sites', fn ($q) => $q->whereDoesntHave('preview'))
            ->with(['sites' => fn ($q) => $q->orderBy('domain')])
            ->orderBy('name')
            ->get();
    }

    private function fillInfo(): void
    {
        $c = $this->customer();
        $this->company = (string) $c->company;
        $this->name = $c->name;
        $this->email = $c->email;
        $this->phone = (string) $c->phone;
        $this->notes = (string) $c->notes;
        $this->packageId = $c->package_id;
        $this->diskMode = ! $c->disk_override ? 'package' : ($c->disk_override_mb === null ? 'unlimited' : 'custom');
        $this->diskGb = $c->disk_override_mb === null ? null : rtrim(rtrim(number_format($c->disk_override_mb / 1024, 1, '.', ''), '0'), '.');
    }

    private function customer(): ?Customer
    {
        return Customer::with('package', 'user')->find($this->customerId);
    }
}
