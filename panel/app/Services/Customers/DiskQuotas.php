<?php

namespace App\Services\Customers;

use App\Enums\MailDomainStatus;
use App\Jobs\SyncMailDomain;
use App\Models\Customer;
use App\Models\MailDomain;
use App\Models\Setting;
use App\Models\Site;
use App\Models\SystemUser;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * 使用文件系统的用户配额（agent 的 quota.* 方法）强制执行客户的磁盘
 * 限额，因此无论通过文件管理器、SFTP、PHP 还是 Git 写入，都无法
 * 超出套餐。
 *
 * 客户的限额涵盖其文件、邮件、数据库和 Laravel 备份（Quotas::usage）。
 * 只有文件归客户的 Linux 用户所有，因此每个用户得到的限额是其文件
 * 当前用量加上整个限额的剩余部分：对于只有一个账号的常见客户，
 * 就是限额减去邮件、数据库和备份。达到限额时，每个账号都被限制在
 * 其当前用量（写入会以 "Disk quota exceeded" 失败），客户的邮件域会以
 * "mailbox full" 延迟接收来信，直到腾出空间。限额每五分钟重算一次
 * （cpx:disk-quota），并在任何会改变它们的操作之后立即重算。
 *
 * 无客户的账号以及磁盘不限的客户不受限制。在无法使用配额的情况下
 * （其他文件系统、不支持配额的内核），或管理员选择仅警告时，
 * 限额仍保留为此前的警告状态。
 */
class DiskQuotas
{
    /** agent 最近一次的 quota.status，附带 checked_at。 */
    public const STATUS = 'disk_quota.status';

    /** 管理员是否希望强制执行限额（默认为是）。 */
    public const ENFORCE = 'disk_quota.enforce';

    /** 开启配额期间设置：其开始的时间。 */
    public const ENABLING = 'disk_quota.enabling';

    /** 上次开启配额失败的原因（若有）。 */
    public const ERROR = 'disk_quota.error';

    public function __construct(private readonly AgentClient $agent, private readonly Quotas $quotas) {}

    /**
     * 最近一次已知状态：state（on、off、unsupported 或 unknown）、
     * reason、detail、mount、device、fstype、enabled_at、checked_at。
     *
     * @return array<string, mixed>
     */
    public function status(): array
    {
        return (array) Setting::get(self::STATUS, ['state' => 'unknown']);
    }

    /**
     * 询问 agent 并记住回答。
     *
     * @return array<string, mixed>
     */
    public function refreshStatus(): array
    {
        $status = (array) $this->agent->call('quota.status') + ['checked_at' => now()->toIso8601String()];
        Setting::put(self::STATUS, $status);

        return $status;
    }

    public function wanted(): bool
    {
        return (bool) Setting::get(self::ENFORCE, true);
    }

    /**
     * 当本服务器当前已强制执行限额时为 true。
     */
    public function enforcing(): bool
    {
        return $this->wanted() && ($this->status()['state'] ?? null) === 'on';
    }

    /**
     * 当配额正在开启时为 true（已死掉的任务会在 35 分钟后被忽略）。
     */
    public function enabling(): bool
    {
        $since = Setting::get(self::ENABLING);

        return $since !== null && Carbon::parse($since)->gt(now()->subMinutes(35));
    }

    /**
     * 为包含 /home 的文件系统开启配额（可能需要数分钟：会安装
     * 软件包并统计每个文件），然后应用限额。无法使用配额的
     * 文件系统会体现在状态里；失败会抛出异常。
     *
     * @return array<string, mixed>
     */
    public function enable(): array
    {
        Setting::put(self::ENABLING, now()->toIso8601String());
        try {
            $status = (array) $this->agent->call('quota.enable', [], config('cpx.agent.component_timeout'));
            Setting::put(self::STATUS, $status + ['checked_at' => now()->toIso8601String()]);
            Setting::put(self::ERROR, null);
            Setting::put(self::ENFORCE, true);
        } catch (AgentException $e) {
            Setting::put(self::ERROR, $e->reason ?: $e->getMessage());
            throw $e;
        } finally {
            Setting::put(self::ENABLING, null);
        }
        $this->sync();

        return $status;
    }

    /**
     * 强制执行限额或保持仅警告，并立即应用。
     */
    public function setWanted(bool $enforce): void
    {
        Setting::put(self::ENFORCE, $enforce);
        $this->sync();
    }

    /**
     * 使每个账号的限额以及每个客户的完整状态与用量和限额
     * 保持一致。$only 将工作限制在单个客户（在其套餐或限额变化后），
     * 并跳过向 agent 询问状态。
     */
    public function sync(?Customer $only = null): void
    {
        $status = $only === null ? $this->refreshStatus() : $this->status();
        $enforce = $this->wanted() && ($status['state'] ?? null) === 'on';

        $accounts = SystemUser::whereNotNull('uid')
            ->when($only, fn ($q) => $q->where('customer_id', $only->id))
            ->with('customer.package')->get();

        if (! $enforce) {
            // 此前设置的限额会被取消；不再拒绝任何操作。
            $limited = $accounts->filter(fn (SystemUser $a) => $a->quota_limit_bytes !== null);
            if ($limited->isNotEmpty() && ($status['state'] ?? null) === 'on') {
                $this->agent->call('quota.set', ['limits' => $limited->mapWithKeys(fn (SystemUser $a) => [$a->name => 0])->all()], config('cpx.agent.job_timeout'));
            }
            SystemUser::whereIn('id', $limited->pluck('id'))->update(['quota_limit_bytes' => null]);
            Customer::whereNotNull('disk_full_at')->when($only, fn ($q) => $q->whereKey($only->id))->get()
                ->each(fn (Customer $c) => $this->markFull($c, false));
            Quotas::forget();

            return;
        }

        $report = $accounts->isEmpty() ? [] : (array) $this->agent->call('quota.report', ['users' => $accounts->pluck('name')->values()->all()], config('cpx.agent.job_timeout'));
        // 文件系统所统计的就是其所限制的。
        foreach ($accounts as $account) {
            if (isset($report[$account->name])) {
                $account->update(['disk_bytes' => (int) ((array) $report[$account->name])['bytes'], 'disk_measured_at' => now()]);
            }
        }

        $limits = [];
        foreach ($accounts->groupBy(fn (SystemUser $a) => (int) $a->customer_id) as $customerId => $group) {
            $customer = $customerId ? $group->first()->customer : null;
            $limit = $customer?->diskLimit();
            $left = null;
            if ($customer !== null && $limit !== null) {
                $used = (int) $this->quotas->usage($customer)['disk'];
                $left = max(0, $limit - $used);
                $this->markFull($customer, $used >= $limit);
            } elseif ($customer !== null) {
                $this->markFull($customer, false);
            }
            foreach ($group as $account) {
                if (! isset($report[$account->name])) {
                    continue; // 尚未在服务器上
                }
                $now = (array) $report[$account->name];
                // 至少一个字节：0 对 agent 而言表示“无限制”。
                $want = $left === null ? 0 : max(1, (int) $now['bytes'] + $left);
                if (self::kib($want) !== self::kib((int) $now['limit'])) {
                    $limits[$account->name] = $want;
                }
                if ($account->quota_limit_bytes !== ($want ?: null)) {
                    $account->update(['quota_limit_bytes' => $want ?: null]);
                }
            }
        }
        if ($limits !== []) {
            $this->agent->call('quota.set', ['limits' => $limits], config('cpx.agent.job_timeout'));
        }
        Quotas::forget();
    }

    /**
     * 在强制执行限额时磁盘已满的客户：其文件
     * 无法增长，来信会等待。
     *
     * @return Collection<int, Customer>
     */
    public function fullCustomers(): Collection
    {
        return $this->enforcing() ? Customer::whereNotNull('disk_full_at')->orderBy('disk_full_at')->get() : collect();
    }

    /**
     * 当配额曾经开启而如今不再开启时为 true（重启进入不含配额模块的
     * 内核，或有人执行了 quotaoff），尽管管理员希望其开启。
     */
    public function broken(): bool
    {
        $status = $this->status();

        return $this->wanted() && ($status['state'] ?? null) !== 'on' && ! empty($status['enabled_at']);
    }

    /**
     * 记录客户的磁盘是否已满；当状态发生变化时，
     * 重新发送其邮件域，以便拒绝或重新接收来信。
     */
    private function markFull(Customer $customer, bool $full): void
    {
        if ($full === ($customer->disk_full_at !== null)) {
            return;
        }
        $customer->update(['disk_full_at' => $full ? now() : null]);
        $siteIds = Site::whereIn('system_user_id', SystemUser::where('customer_id', $customer->id)->select('id'))->pluck('id');
        MailDomain::whereIn('site_id', $siteIds)->where('status', '!=', MailDomainStatus::Deleting)->get()
            ->each(function (MailDomain $domain) {
                $domain->update(['status' => MailDomainStatus::Syncing]);
                SyncMailDomain::dispatch($domain);
            });
    }

    private static function kib(int $bytes): int
    {
        return $bytes === 0 ? 0 : max(1, intdiv($bytes + 1023, 1024));
    }
}
