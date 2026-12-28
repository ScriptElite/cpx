<?php

namespace App\Jobs;

use App\Enums\SiteStatus;
use App\Models\Customer;
use App\Models\Site;
use App\Models\SystemUser;
use App\Services\Customers\Customers;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * 在撤销窗口结束后完成客户的删除：若要求删除其站点则一并删除
 * （包括邮件、DNS 和 Laravel 应用，每个都先备份），否则站点保留，
 * 并在没有所有者的情况下重新提供服务。登录账户随客户一起删除。
 */
class PurgeCustomer implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(public int $customerId) {}

    public function handle(Customers $customers): void
    {
        $customer = Customer::onlyTrashed()->find($this->customerId);
        if ($customer === null || $customer->deleted_at->gt(now()->subSeconds(Customers::UNDO_SECONDS - 5))) {
            // 期间已恢复，或已恢复后又被删除：由后一次删除自己的任务
            // 完成处理。
            return;
        }
        $accounts = SystemUser::where('customer_id', $customer->id)->get();
        foreach ($accounts as $account) {
            if ($account->uid === null && $account->sites()->doesntExist()) {
                // 为客户预留，但从未在服务器上使用过。
                $account->delete();

                continue;
            }
            if ($customer->delete_sites) {
                foreach (Site::where('system_user_id', $account->id)->where('status', '!=', SiteStatus::Deleting)->get() as $site) {
                    $site->update(['status' => SiteStatus::Deleting]);
                    DeleteSite::dispatch($site, removeUser: true, removeZone: true, removeMail: true, removeDatabases: true, backup: true);
                }
            }
            $account->update(['customer_id' => null]);
            if (! $customer->delete_sites) {
                // 不再处于暂停状态：站点重新提供服务。
                $customers->apply($customer, $account->fresh());
            }
        }
        $customer->user()->delete();
        $customer->forceDelete();
    }
}
