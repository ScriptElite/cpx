<?php

namespace App\Services\Customers;

use App\Models\SystemUser;
use App\Services\Agent\AgentClient;
use Illuminate\Support\Collection;

/**
 * 测量每个账号的主目录，以及其中每个站点的文件夹所占用
 * 的磁盘。流量配额的计数来自统计
 * （StatsCollector）。
 */
class Usage
{
    public function __construct(private readonly AgentClient $agent) {}

    /**
     * 测量 $accounts 的主目录（为 null 时为服务器上创建的所有
     * 账号）并存储结果。返回测量的数量。
     *
     * @param  Collection<int, SystemUser>|null  $accounts
     */
    public function measureDisk(?Collection $accounts = null): int
    {
        $accounts ??= SystemUser::whereNotNull('uid')->get();
        $count = 0;
        foreach ($accounts->filter(fn (SystemUser $a) => $a->uid !== null)->chunk(500) as $chunk) {
            $result = (array) $this->agent->call('usage.disk', ['users' => $chunk->pluck('name')->values()->all()], config('cpx.agent.job_timeout'));
            foreach ($chunk as $account) {
                if (isset($result[$account->name])) {
                    $measured = (array) $result[$account->name];
                    $account->update(['disk_bytes' => (int) $measured['bytes'], 'disk_measured_at' => now()]);
                    foreach ($account->sites()->get(['id', 'domain']) as $site) {
                        $site->update(['disk_bytes' => (int) ($measured['sites'][$site->domain] ?? 0)]);
                    }
                    $count++;
                }
            }
        }
        Quotas::forget();

        return $count;
    }
}
