<?php

namespace App\Jobs;

use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Services\Databases\DatabaseServers;
use App\Services\Settings\PanelSettings;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * 通过 agent 逐个安装（或修复）数据库服务器，然后为它们安装 Web 数据库管理器。
 * agent 在某个失败步骤中安装的服务器会被 agent 再次移除；之前的服务器保留。
 *
 * 进度保存在 "databases.setup" 设置中（见 DatabaseServers）：
 * 正在运行的步骤，随后是就绪或失败及错误信息。
 */
class SetupDatabaseServers implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    /** 在较慢的镜像源上安装软件包可能耗时较久。 */
    public int $timeout = 1800;

    /**
     * @param  list<string>  $products  mysql、mariadb 和/或 postgresql
     * @param  array<string, string>  $versions  产品 => 新服务器使用的主版本（留空：使用 agent 的默认值）
     */
    public function __construct(public array $products, public array $versions = []) {}

    public function handle(AgentClient $agent, DatabaseServers $servers): void
    {
        $servers->saveSetup(['state' => 'installing', 'products' => $this->products, 'error' => null]);
        try {
            foreach ($this->products as $product) {
                $servers->saveSetup(['step' => $product]);
                $agent->call('db.server.install', ['product' => $product, ...(isset($this->versions[$product]) ? ['version' => $this->versions[$product]] : [])], 840);
            }
            $servers->saveSetup(['step' => 'manager']);
            $agent->call('db.manager.setup', app(PanelSettings::class)->managerSetupParams(), 840);
        } catch (AgentException $e) {
            $servers->status();
            $servers->saveSetup(['state' => 'failed', 'error' => $e->reason]);

            return;
        }
        // 记录当前已安装的产品。
        $servers->status();
        $servers->saveSetup(['state' => 'ready', 'step' => null, 'error' => null, 'setup_at' => now()->toIso8601String()]);
    }
}
