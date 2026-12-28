<?php

namespace App\Console\Commands;

use App\Services\Agent\AgentException;
use App\Services\Cloudflare\CloudflareRanges;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * 由调度器每周运行一次：获取 Cloudflare 代理连接所用的地址并交给代理，
 * 代理据此信任这些地址以获取访客真实地址，且永不封锁它们。
 */
#[Signature('cpx:cloudflare-ips')]
#[Description('Update the list of Cloudflare proxy addresses')]
class UpdateCloudflareRanges extends Command
{
    public function handle(CloudflareRanges $ranges): int
    {
        try {
            $n = $ranges->update();
        } catch (AgentException $e) {
            $this->warn($e->getMessage());

            return self::FAILURE;
        }
        $this->info("{$n} Cloudflare ranges.");

        return self::SUCCESS;
    }
}
