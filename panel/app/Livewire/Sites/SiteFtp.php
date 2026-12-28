<?php

namespace App\Livewire\Sites;

use App\Livewire\Attributes\ForCustomers;
use App\Models\FtpAccount;
use App\Models\Site;
use App\Services\Agent\AgentException;
use App\Services\Customers\Quotas;
use App\Services\Files\FileManager;
use App\Services\Files\FtpAccounts;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * FTP 账户：站点的 SFTP 账户，每个账户都锁定在该站点的某个文件夹中。
 * 新密码只显示一次；删除后有 10 分钟可撤销。
 */
#[Layout('components.layouts.app')]
#[ForCustomers]
class SiteFtp extends Component
{
    public int $siteId;

    public bool $editing = false;

    public ?int $editId = null;

    public string $suffix = '';

    public string $directory = '';

    public string $note = '';

    public bool $changePassword = false;

    public string $password = '';

    /** @var array<string, string>|null 创建或修改密码后仅显示一次 */
    public ?array $credentials = null;

    public ?int $deletingId = null;

    public function mount(int $site): void
    {
        $this->siteId = Site::visibleTo(auth()->user())->findOrFail($site)->id;
    }

    private function site(): Site
    {
        return Site::visibleTo(auth()->user())->with('systemUser.customer.package', 'laravelApp')->findOrFail($this->siteId);
    }

    private function account(int $id): FtpAccount
    {
        return FtpAccount::visibleTo(auth()->user())->where('site_id', $this->siteId)->findOrFail($id);
    }

    public function openCreate(FtpAccounts $accounts): void
    {
        $site = $this->site();
        if ($refusal = $accounts->refusal($site->systemUser)) {
            $this->dispatch('toast', message: $refusal);

            return;
        }
        $this->resetValidation();
        $this->editId = null;
        $this->suffix = '';
        // Laravel 会部署到 public_html 旁边的 releases/：因此是整个
        // 站点文件夹；其他情况则位于 public_html。
        $this->directory = $site->laravelApp ? '' : 'public_html';
        $this->note = '';
        $this->changePassword = true;
        $this->password = FtpAccounts::password();
        $this->editing = true;
    }

    public function openEdit(int $id): void
    {
        $account = $this->account($id);
        $this->resetValidation();
        $this->editId = $account->id;
        $this->suffix = substr($account->name, strlen(FtpAccounts::prefix($account->systemUser)));
        $this->directory = $account->directory;
        $this->note = (string) $account->note;
        $this->changePassword = false;
        $this->password = FtpAccounts::password();
        $this->editing = true;
    }

    public function newPassword(): void
    {
        $this->password = FtpAccounts::password();
    }

    public function save(FtpAccounts $accounts): void
    {
        $site = $this->site();
        $this->directory = trim(trim($this->directory), '/');
        $this->note = trim($this->note);
        $account = $this->editId ? $this->account($this->editId) : null;
        $name = $account?->name ?? FtpAccounts::prefix($site->systemUser).trim($this->suffix);
        $problems = $accounts->problems($site, $name, $this->directory, $account?->id);
        if ($this->changePassword && (strlen($this->password) < 12 || strlen($this->password) > 128 || preg_match('/[\s:]/', $this->password))) {
            $problems['password'] = __('The password must be 12-128 characters; it cannot contain spaces or colons.');
        }
        if (mb_strlen($this->note) > 100) {
            $problems['note'] = __('The note can be 100 characters at most.');
        }
        if ($problems !== []) {
            $this->resetValidation();
            foreach ($problems as $field => $message) {
                $this->addError($field === 'name' ? 'suffix' : $field, $message);
            }

            return;
        }
        if ($account === null && ($refusal = $accounts->refusal($site->systemUser))) {
            $this->addError('suffix', $refusal);

            return;
        }

        $password = $this->changePassword ? $this->password : null;
        try {
            if ($account === null) {
                $account = $accounts->create($site, $name, $this->directory, $password, $this->note ?: null);
            } else {
                $accounts->update($account, $this->directory, $this->note ?: null, $password);
            }
        } catch (AgentException $e) {
            $this->addError('suffix', FileManager::message($e));

            return;
        }
        $this->editing = false;
        if ($password !== null) {
            $this->credentials = [
                'Protocol' => 'SFTP',
                'Server' => $site->domain,
                'Port' => (string) $accounts->port(),
                'User' => $account->name,
                'Password' => $password,
                'Folder' => $account->remoteFolder(),
            ];
        } else {
            $this->dispatch('toast', message: __(':name saved.', ['name' => $account->name]));
        }
    }

    public function confirmDelete(int $id): void
    {
        $this->deletingId = $this->account($id)->id;
    }

    public function delete(FtpAccounts $accounts): void
    {
        if ($this->deletingId === null) {
            return;
        }
        $account = $this->account($this->deletingId);
        $this->deletingId = null;
        try {
            $accounts->delete($account);
        } catch (AgentException $e) {
            $this->dispatch('toast', message: FileManager::message($e));

            return;
        }
        $this->dispatch('toast', message: __(':name deleted; it can no longer connect.', ['name' => $account->name]), source: $this->getId(), undo: ['method' => 'restore', 'args' => [$account->id]]);
    }

    public function restore(FtpAccounts $accounts, int $id): void
    {
        $account = FtpAccount::onlyTrashed()->visibleTo(auth()->user())->where('site_id', $this->siteId)->find($id);
        if ($account === null) {
            return;
        }
        try {
            $accounts->restore($account);
        } catch (AgentException $e) {
            $this->dispatch('toast', message: FileManager::message($e));

            return;
        }
        $this->dispatch('toast', message: __(':name undone.', ['name' => $account->name]));
    }

    public function render(FtpAccounts $accounts): View
    {
        $site = $this->site();
        $customer = $site->customer();
        $usage = $customer ? app(Quotas::class)->report($customer)['ftp_accounts'] : null;

        return view('livewire.sites.ftp', [
            'site' => $site,
            'accounts' => FtpAccount::where('site_id', $site->id)->orderBy('name')->get(),
            'prefix' => FtpAccounts::prefix($site->systemUser),
            'root' => FileManager::root($site),
            'port' => $accounts->port(),
            'usage' => $usage,
            'refusal' => $accounts->refusal($site->systemUser),
        ])->title(__('FTP accounts · :domain · Cpx', ['domain' => $site->domain]));
    }
}
