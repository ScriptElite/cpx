<?php

namespace App\Console\Commands;

use App\Services\Agent\AgentException;
use App\Services\Stats\StatsCollector;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * 每分钟运行：保存代理自上次运行以来从访问日志和邮件日志中统计的数据。
 */
#[Signature('cpx:stats-collect')]
#[Description('Store the traffic and mail statistics the agent counted')]
class CollectStats extends Command
{
    public function handle(StatsCollector $collector): int
    {
        try {
            $result = $collector->collect();
        } catch (AgentException $e) {
            $this->warn('Agent unavailable: '.$e->getMessage());

            return self::FAILURE;
        }
        if ($result['id'] !== '') {
            $this->info(__(':hours site hour recorded (:id).|:hours site hours recorded (:id).', ['hours' => $result['hours'], 'id' => $result['id']]));
        }

        return self::SUCCESS;
    }
}
