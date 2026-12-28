<?php

namespace App\Jobs;

use App\Enums\SiteStatus;
use App\Models\Customer;
use App\Models\Site;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

/**
 * 当站点所继承的设置发生变化后，重新写入站点的 PHP-FPM 池：
 * 客户站点禁用运行的函数，或套餐的 PHP 限制。服务器拒绝的站点
 * 保留其原有的池；这一情况会记入日志，站点本身不做改动。
 */
class ApplySitePhp implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 3600;

    /**
     * @param  list<int>|null  $siteIds  null：所有客户的站点
     */
    public function __construct(public ?array $siteIds = null) {}

    /**
     * 属于某个客户的所有站点。
     */
    public static function forCustomers(): void
    {
        self::dispatch();
    }

    public static function forCustomer(Customer $customer): void
    {
        $ids = Site::whereHas('systemUser', fn ($u) => $u->where('customer_id', $customer->id))->pluck('id')->all();
        if ($ids !== []) {
            self::dispatch($ids);
        }
    }

    public function handle(AgentClient $agent): void
    {
        $query = Site::with('systemUser.customer.package', 'certificate')->where('status', SiteStatus::Active);
        $this->siteIds === null
            ? $query->whereHas('systemUser', fn ($u) => $u->whereNotNull('customer_id'))
            : $query->whereKey($this->siteIds);
        foreach ($query->orderBy('id')->get() as $site) {
            try {
                $agent->call('site.apply', $site->agentSpec(), config('cpx.agent.job_timeout'));
            } catch (AgentException $e) {
                Log::warning("PHP settings of {$site->domain} could not be applied: {$e->getMessage()}");
            }
        }
    }
}
