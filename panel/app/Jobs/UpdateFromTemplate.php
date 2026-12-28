<?php

namespace App\Jobs;

use App\Enums\DeploymentStatus;
use App\Enums\LaravelAppStatus;
use App\Models\LaravelApp;
use App\Services\Laravel\LaravelApps;
use App\Services\Laravel\Maintenance;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Str;

/**
 * 将从 Git 模板安装的应用更新到模板指定的版本：访客会看到维护页面，
 * 新版本随之部署（使用模板的备份、迁移、钩子，以及在无法启动时回到较早的发布版本），
 * 然后撤下维护页面。
 *
 * 多个任务会在链中依次运行；启用 $stopOnFailure 时，第一个失败的会停止其余任务，
 * 因此有问题的版本只影响一个站点。
 */
class UpdateFromTemplate implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 2400;

    public function __construct(public LaravelApp $app, public ?string $triggeredBy = null, public bool $stopOnFailure = false) {}

    public function handle(LaravelApps $apps, Maintenance $maintenance): void
    {
        $app = $this->app->fresh(['site.systemUser', 'template']);
        $template = $app?->template;
        if ($app === null || $template === null || $template->isPackage() || $app->status !== LaravelAppStatus::Active || $app->hasRunningDeployment()) {
            return;
        }
        // 模板当前所述内容就是本次更新带来的内容。
        $app->update([
            'branch' => $template->ref,
            'hooks' => $template->hookScripts(),
            'migrate' => $template->migrate,
            'frontend' => $template->frontend,
            'package_manager' => $template->package_manager ?: $app->package_manager,
            'backup_before_deploy' => $template->update_backup,
            'auto_rollback' => $template->update_rollback,
        ]);

        $down = $template->update_maintenance && ! $app->maintenance_on;
        $allow = $app->maintenance_allow;
        if ($down) {
            // 健康检查来自服务器本身。
            $maintenance->down($app, 'cpx', [
                'maintenance_secret' => $app->maintenance_secret ?: Str::random(24),
                'maintenance_retry' => $app->maintenance_retry ?: 60,
                'maintenance_allow' => trim($allow."\n127.0.0.1\n::1"),
                'maintenance_html' => $app->maintenance_html,
            ]);
        }

        $deployment = $apps->newDeploy($app, $template->ref, $this->triggeredBy ?? __('Template :name', ['name' => $template->name]));
        app()->call([new DeployLaravelApp($deployment), 'handle']);

        if ($down) {
            $app->refresh();
            $maintenance->up($app);
            $app->update(['maintenance_allow' => $allow]);
        }
        $status = $deployment->fresh()?->status;
        if ($this->stopOnFailure && $status !== DeploymentStatus::Succeeded) {
            // 链中其余任务不会运行。
            $this->chained = [];
        }
    }
}
