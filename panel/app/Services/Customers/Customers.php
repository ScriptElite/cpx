<?php

namespace App\Services\Customers;

use App\Enums\MailDomainStatus;
use App\Enums\SiteStatus;
use App\Jobs\ProvisionSite;
use App\Jobs\PurgeCustomer;
use App\Jobs\SyncDatabaseUsers;
use App\Jobs\SyncFtpAccounts;
use App\Jobs\SyncLaravelProcesses;
use App\Jobs\SyncMailDomain;
use App\Jobs\SyncSshAccess;
use App\Models\Customer;
use App\Models\MailDomain;
use App\Models\Site;
use App\Models\SystemUser;
use App\Models\User;
use App\Support\Hostnames;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * 创建、暂停和删除客户，以及把账号（连同其站点）归入或移出
 * 客户。
 */
class Customers
{
    /** 已删除的客户可被恢复的时间，单位为秒。 */
    public const UNDO_SECONDS = 600;

    /**
     * 创建客户及其登录账号，账号等待邀请被接受。返回该客户
     * 和邀请链接的令牌。
     *
     * @param  array{company?: ?string, name: string, email: string, phone?: ?string, username: string, package_id: int}  $data
     * @return array{0: Customer, 1: string}
     */
    public function create(array $data): array
    {
        $invite = Str::random(48);
        $customer = DB::transaction(function () use ($data, $invite) {
            $customer = Customer::create([
                'package_id' => $data['package_id'],
                'company' => $data['company'] ?? null,
                'name' => $data['name'],
                'email' => $data['email'],
                'phone' => $data['phone'] ?? null,
                'username' => $data['username'],
            ]);
            User::forceCreate([
                'customer_id' => $customer->id,
                'name' => $data['name'],
                'email' => $data['email'],
                'password' => Hash::make(Str::random(40)),
                'is_admin' => false,
                'invite_token' => hash('sha256', $invite),
                'invited_at' => now(),
            ]);
            // 之后为该客户创建的站点会归入此账号下。
            $account = SystemUser::firstOrCreate(['name' => $data['username']]);
            if ($account->customer_id === null) {
                $account->update(['customer_id' => $customer->id]);
            }

            return $customer;
        });

        return [$customer, $invite];
    }

    /**
     * 新的邀请链接：客户用它设置密码。
     */
    public function newInvite(Customer $customer): string
    {
        $invite = Str::random(48);
        $customer->user?->forceFill(['invite_token' => hash('sha256', $invite), 'invited_at' => now()])->save();

        return $invite;
    }

    /**
     * 客户的新站点所归入的账号：即其账号，首次使用时创建。
     */
    public function account(Customer $customer): SystemUser
    {
        $account = SystemUser::firstOrCreate(['name' => $customer->username], ['customer_id' => $customer->id]);
        if ($account->customer_id === null) {
            $account->update(['customer_id' => $customer->id]);
        }

        return $account;
    }

    /**
     * 基于 $from 生成一个空闲的 Linux 账号名。
     */
    public function suggestUsername(string $from): string
    {
        // "Café Union Ltd." 会变成 "cafeunion"。
        $words = array_values(array_filter(preg_split('/[^a-z0-9]+/', Str::lower(Str::ascii($from))) ?: []));
        $base = Hostnames::suggestUser(implode('', array_slice($words, 0, 2)).'.x');
        $name = $base;
        for ($i = 2; SystemUser::where('name', $name)->exists() || Customer::withTrashed()->where('username', $name)->exists(); $i++) {
            $name = Str::limit($base, 29, '').$i;
        }

        return $name;
    }

    public function suspend(Customer $customer, ?string $reason = null): void
    {
        if ($customer->suspended_at !== null) {
            return;
        }
        $customer->update(['suspended_at' => now(), 'suspend_reason' => $reason]);
        $this->apply($customer);
    }

    public function unsuspend(Customer $customer): void
    {
        if ($customer->suspended_at === null) {
            return;
        }
        $customer->update(['suspended_at' => null, 'suspend_reason' => null]);
        $this->apply($customer);
    }

    /**
     * 把一个账号及其所有站点移交给该客户。
     */
    public function attach(Customer $customer, SystemUser $account): void
    {
        $before = $account->customer?->isSuspended() ?? false;
        $account->update(['customer_id' => $customer->id]);
        if ($before !== $customer->isSuspended()) {
            $this->apply($customer, $account);
        }
    }

    /**
     * 从该客户处移走一个账号（及其站点）；此后它不属于任何人，
     * 只有管理员可见。
     */
    public function detach(Customer $customer, SystemUser $account): void
    {
        if ($account->customer_id !== $customer->id) {
            return;
        }
        $account->update(['customer_id' => null]);
        if ($customer->isSuspended()) {
            $this->applyAccount($account->fresh());
        }
    }

    /**
     * 在撤销窗口之后删除客户。在此之前其登录会失效，其站点会显示
     * 暂停页面。当 $withSites 为真时，其站点（连同邮件、DNS 和 Laravel 应用）
     * 也会被删除；否则它们会留在服务器上但无归属。
     */
    public function delete(Customer $customer, bool $withSites): void
    {
        $customer->update(['delete_sites' => $withSites]);
        $customer->delete();
        $this->apply($customer);
        PurgeCustomer::dispatch($customer->id)->delay(now()->addSeconds(self::UNDO_SECONDS));
    }

    public function restore(Customer $customer): bool
    {
        if (! $customer->trashed()) {
            return false;
        }
        $customer->restore();
        $customer->update(['delete_sites' => null]);
        $this->apply($customer);

        return true;
    }

    /**
     * 让服务器跟随客户的状态：每个站点、邮件域、Laravel 应用、
     * 数据库用户、SFTP 账号和 SSH 访问都会重新应用，
     * 无论是否暂停。
     */
    public function apply(Customer $customer, ?SystemUser $only = null): void
    {
        $accounts = $only ? collect([$only]) : SystemUser::where('customer_id', $customer->id)->get();
        foreach ($accounts as $account) {
            $this->applyAccount($account);
        }
    }

    private function applyAccount(SystemUser $account): void
    {
        SyncDatabaseUsers::dispatch($account->id);
        SyncFtpAccounts::dispatch($account->id);
        SyncSshAccess::dispatch($account->id);
        foreach (Site::with('laravelApp')->where('system_user_id', $account->id)->get() as $site) {
            if ($site->status === SiteStatus::Deleting) {
                continue;
            }
            if ($site->status === SiteStatus::Active) {
                $site->update(['status' => SiteStatus::Provisioning]);
            }
            ProvisionSite::dispatch($site);
            if ($site->laravelApp !== null) {
                SyncLaravelProcesses::dispatch($site->laravelApp);
            }
            $mail = MailDomain::where('site_id', $site->id)->where('status', '!=', MailDomainStatus::Deleting)->first();
            if ($mail !== null) {
                $mail->update(['status' => MailDomainStatus::Syncing]);
                SyncMailDomain::dispatch($mail);
            }
        }
    }
}
