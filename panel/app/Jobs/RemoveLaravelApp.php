<?php

namespace App\Jobs;

use App\Enums\LaravelAppStatus;
use App\Models\LaravelApp;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Services\Git\GitAccounts;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * 从站点中移除 Laravel 应用：其队列工作进程、调度器和 Redis 实例停止运行，
 * 站点重新提供 public_html；启用 $removeFiles 时，laravel/ 下的 releases、
 * 共享 .env 和 storage 会被删除。在站点上发现的应用则保留其文件原位不动。
 * 通过已连接账户添加到仓库中的部署密钥和 Webhook（由 Cpx 添加）会从仓库中移除。
 */
class RemoveLaravelApp implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(public LaravelApp $app, public bool $removeFiles = false) {}

    public function handle(AgentClient $agent): void
    {
        $app = $this->app->fresh(['site.systemUser', 'site.certificate']);
        if ($app === null) {
            return;
        }
        $site = $app->site;
        // 预览环境先处理：每个预览环境本身就是一个站点。
        foreach ($app->previews()->with('site', 'app.site')->get() as $preview) {
            $preview->update(['status' => 'deleting']);
            DeleteLaravelPreview::dispatchSync($preview);
        }
        if ($app->previews()->exists()) {
            $app->update(['status' => LaravelAppStatus::Failed, 'last_error' => __('The preview environments could not be deleted; delete them in the Previews section first.')]);

            return;
        }
        try {
            $agent->call('laravel.remove', $app->target() + ['remove_files' => $this->removeFiles && $app->isManaged()], config('cpx.agent.job_timeout'));
            // Redis 实例是站点级的（cpx-redis-<domain>），移除 Laravel 应用
            // 不应连同其删除；这里只清理 laravel_apps 上遗留的旧字段。
            if ($app->redis_port !== null || $app->redis_password !== null) {
                $app->update(['redis_port' => null, 'redis_password' => null, 'redis_memory_mb' => null]);
            }
            if ($site->web_root !== null) {
                $site->update(['web_root' => null]);
                $result = $agent->call('site.apply', $site->agentSpec(), config('cpx.agent.job_timeout'));
                $site->update(['document_root' => $result['document_root'] ?? $site->document_root]);
            }
        } catch (AgentException $e) {
            $app->update(['status' => LaravelAppStatus::Failed, 'last_error' => $e->reason ?: $e->getMessage()]);

            return;
        }
        app(GitAccounts::class)->unlink($app);
        $app->delete();
    }
}
