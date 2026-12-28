<?php

namespace App\Jobs;

use App\Enums\DeploymentStatus;
use App\Enums\LaravelAppStatus;
use App\Enums\SiteStatus;
use App\Models\LaravelApp;
use App\Models\LaravelDeployment;
use App\Models\LaravelPreview;
use App\Models\Site;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Services\Dns\Zones;
use App\Services\Laravel\EnvFile;
use App\Services\Laravel\Previews;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * 搭建预览环境：在同一账户和 PHP 版本下创建站点 <name>.<domain>，
 * 若该域名的区域托管在此处则添加其 DNS 记录（因而也签发其证书），
 * 然后在该站点上安装一个 Laravel 应用：用预览分支安装，使用该应用
 * 的部署密钥，并使用由该应用的 .env 生成的 .env。
 */
class CreateLaravelPreview implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(public LaravelPreview $preview) {}

    public function handle(AgentClient $agent, Zones $zones): void
    {
        $preview = $this->preview->fresh(['app.site.systemUser', 'app.site.certificate']);
        if ($preview === null || $preview->status !== 'creating') {
            return;
        }
        $parent = $preview->app;
        try {
            $files = $agent->call('laravel.env.get', $parent->agentApp(), config('cpx.agent.job_timeout'));
        } catch (AgentException $e) {
            $this->fail($preview, __('The application\'s .env file could not be read: :reason', ['reason' => ($e->reason ?: $e->getMessage())]));

            return;
        }

        $domain = $preview->domain();
        // 重试时沿用第一次创建的站点。
        $site = Site::find($preview->site_id) ?? DB::transaction(fn () => $parent->site->systemUser->sites()->create([
            'domain' => $domain,
            'aliases' => [],
            'php_version' => $parent->site->php_version,
            'web_server' => $parent->site->web_server,
            'status' => SiteStatus::Provisioning,
        ]));
        $preview->update(['site_id' => $site->id]);
        // 只是应用区域中的一条记录；DNS 托管在别处的域名需要在那边
        // 配置一条通配符记录。
        if ($zones->parentZone($domain) !== null) {
            $zones->forSite($site);
        }
        ProvisionSite::dispatchSync($site);
        $site->refresh()->load('systemUser');
        if ($site->status !== SiteStatus::Active) {
            $this->fail($preview, __('The preview site could not be created: :last_error', ['last_error' => $site->last_error]));

            return;
        }

        $env = Previews::env($parent, $preview, $site, EnvFile::values((string) ($files['env'] ?? '')));
        $app = LaravelApp::create([
            'site_id' => $site->id,
            'preview_of_id' => $parent->id,
            'path' => LaravelApp::MANAGED_PATH,
            'status' => LaravelAppStatus::Installing,
            'source' => 'git',
            'repository' => $parent->repository,
            'branch' => $preview->branch,
            'frontend' => $parent->frontend,
            'package_manager' => $parent->package_manager,
            'migrate' => true,
            'hooks' => $parent->hooks,
            'health_path' => $parent->health_path,
            'auto_rollback' => false,
            'keep_releases' => 2,
            'scheduler' => false,
            'install_env' => $env,
        ]);
        $preview->update(['preview_app_id' => $app->id, 'status' => 'active']);
        $deployment = LaravelDeployment::create([
            'laravel_app_id' => $app->id,
            'number' => 1,
            'kind' => 'install',
            'status' => DeploymentStatus::Queued,
            'ref' => $preview->branch,
            'triggered_by' => $preview->created_by,
            'run' => 'install-'.Str::lower(Str::random(12)),
            'migrate' => true,
            'frontend' => $parent->frontend,
        ]);
        DeployLaravelApp::dispatch($deployment);
    }

    private function fail(LaravelPreview $preview, string $error): void
    {
        $preview->update(['status' => 'failed', 'error' => $error]);
    }

    public function failed(?Throwable $e): void
    {
        $preview = $this->preview->fresh();
        if ($preview !== null && $preview->status === 'creating') {
            $this->fail($preview, $e?->getMessage() ?? __('The preview environment could not be set up.'));
        }
    }
}
