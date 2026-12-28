<?php

namespace App\Livewire\Sites;

use App\Livewire\Attributes\ForCustomers;
use App\Models\Database;
use App\Models\FtpAccount;
use App\Models\Site;
use App\Services\Databases\DatabaseServers;
use App\Services\Dns\DnsSettings;
use App\Services\Files\FtpAccounts;
use App\Services\Files\SshAccess;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * 连接信息：在一张卡片上显示需要填入 SFTP 程序、应用数据库设置或终端的
 * 内容。密码不会被保存，因此卡片会链接到设置新密码的位置。
 */
#[Layout('components.layouts.app')]
#[ForCustomers]
class SiteConnection extends Component
{
    public int $siteId;

    public function mount(int $site): void
    {
        $this->siteId = Site::visibleTo(auth()->user())->findOrFail($site)->id;
    }

    public function render(FtpAccounts $ftp, SshAccess $ssh, DatabaseServers $servers, DnsSettings $dns): View
    {
        $site = Site::visibleTo(auth()->user())->with('systemUser.customer.package')->findOrFail($this->siteId);
        $account = $site->systemUser;
        $user = auth()->user();

        return view('livewire.sites.connection', [
            'site' => $site,
            'account' => $account,
            'ip' => $dns->ipv4(),
            'port' => $ftp->port(),
            'ftpAccounts' => FtpAccount::where('site_id', $site->id)->with('site')->orderBy('name')->get(),
            'databases' => Database::where('site_id', $site->id)->with('users')->orderBy('name')->get(),
            'serverLabels' => collect([DatabaseServers::MYSQL, DatabaseServers::POSTGRESQL])->mapWithKeys(fn ($s) => [$s => $servers->label($s)]),
            'ssh' => $user->allows('ssh') ? $ssh->connection($site, $account) : null,
            'sshAccess' => $account->ssh_access,
        ])->title(__('Connection details · :domain · Cpx', ['domain' => $site->domain]));
    }
}
