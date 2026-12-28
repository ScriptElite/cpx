<?php

namespace App\Jobs;

use App\Enums\DeploymentStatus;
use App\Enums\LaravelAppStatus;
use App\Models\LaravelApp;
use App\Models\LaravelDeployment;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Services\Cloudflare\CloudflareException;
use App\Services\Cloudflare\CloudflareSettings;
use App\Services\Cloudflare\CloudflareZones;
use App\Services\Laravel\AppTemplates;
use App\Services\Laravel\Backups;
use App\Services\Laravel\LaravelApps;
use App\Services\Laravel\Processes;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 通过 agent 部署 Laravel 应用的一个版本，agent 会把进度写入该部署的
 * 运行日志，然后记录结果。
 *
 * 应用的首次发布（其安装，或迁移到发布模式的站点上发现的应用）还会
 * 把站点指向 laravel/current/public，启动其队列 worker 和调度器，然后
 * 才检查其健康状况，因为此前站点提供的是别的服务。
 */
class DeployLaravelApp implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 1950;

    public function __construct(public LaravelDeployment $deployment) {}

    public function handle(AgentClient $agent, Processes $processes, Backups $backups): void
    {
        $deployment = $this->deployment->fresh(['app.site.systemUser', 'app.site.certificate', 'app.workers', 'app.previewOf.site']);
        if ($deployment === null || $deployment->status !== DeploymentStatus::Queued) {
            return;
        }
        $app = $deployment->app;
        if ($app->status === LaravelAppStatus::Removing) {
            $deployment->update(['status' => DeploymentStatus::Failed, 'error' => __('The application is being removed.'), 'finished_at' => now()]);

            return;
        }
        $first = ! $app->isManaged() || $app->current_release === null;
        $deployment->update(['status' => DeploymentStatus::Running, 'started_at' => now()]);

        // 安全网：本次部署的迁移执行之前的数据库。
        if (! $first && $deployment->kind === 'deploy' && $app->backup_before_deploy) {
            $backup = $backups->createNow($app, ['database'], 'deploy', note: __('Before deployment #:number', ['number' => $deployment->number]));
            if ($backup->status !== 'succeeded') {
                $reason = rtrim(__('The pre-deployment database backup failed: :error', ['error' => trim((string) $backup->error)]));
                $this->fail($app, $deployment, $reason.(str_ends_with($reason, '.') ? ' ' : '. ')
                    .__('Nothing was deployed. To deploy without a backup, untick "Back up the database before every deployment" under Deployments.'));

                return;
            }
        }

        try {
            $result = $agent->call('laravel.deploy', $this->spec($app, $deployment, $first), config('cpx.agent.deploy_timeout'));
        } catch (AgentException $e) {
            $this->fail($app, $deployment, $e->reason ?: $e->getMessage());

            return;
        }

        $health = $result['health'] ?? null;
        $problem = (string) ($result['problem'] ?? '');
        $deployment->fill([
            'commit' => ($result['commit'] ?? '') ?: $deployment->commit,
            'message' => ($result['message'] ?? '') ?: ($app->repository === null ? __('New project: :package', ['package' => $app->package]) : null),
            'release' => $result['release'] ?? (string) $deployment->number,
        ]);
        $app->fill([
            'laravel_version' => ($result['laravel'] ?? '') ?: $app->laravel_version,
            'php_requirement' => ($result['php_requirement'] ?? '') ?: $app->php_requirement,
            'package_manager' => ($result['package_manager'] ?? '') ?: $app->package_manager,
            'current_release' => ($result['current'] ?? '') ?: $app->current_release,
        ]);

        if ($first) {
            $problem = $this->goLive($agent, $processes, $app, $health);
        }
        // 应用模板的一次性安装命令，写入同一份日志，在首次发布生效后执行。
        if ($first && $problem === '' && ! ($result['rolled_back'] ?? false) && $app->template_setup !== null) {
            $problem = (string) app(AppTemplates::class)->runSetup($app, $deployment->run);
        }
        if ($app->app_template_id !== null && ! ($result['rolled_back'] ?? false)) {
            $app->template_version = $app->template?->ref_type === 'tag' ? $deployment->ref : ($deployment->commit ? substr($deployment->commit, 0, 7) : $app->template_version);
        }

        $deployment->fill([
            'health_status' => $health['status'] ?? null,
            'health_ms' => $health['ms'] ?? null,
            'status' => match (true) {
                (bool) ($result['rolled_back'] ?? false) => DeploymentStatus::RolledBack,
                $problem !== '' => DeploymentStatus::Unhealthy,
                default => DeploymentStatus::Succeeded,
            },
            'error' => $problem !== '' ? $problem : null,
            'finished_at' => now(),
        ])->save();
        $app->fill(['last_error' => null, 'install_env' => null])->save();

        // Cloudflare 后面的访客会看到新版本，而不是缓存的页面。
        if ($deployment->status === DeploymentStatus::Succeeded && $app->site !== null && app(CloudflareSettings::class)->purgeAfterDeploy()) {
            try {
                app(CloudflareZones::class)->purge($app->site);
            } catch (CloudflareException $e) {
                // 不在 Cloudflare，或令牌无法清除缓存：该版本仍然有效。
                Log::info('Cloudflare cache not purged after deploy: '.$e->getMessage());
            }
        }

        // 新预览环境的空数据库会写入种子数据。
        if ($first && $app->isPreview() && $deployment->status === DeploymentStatus::Succeeded && $app->previewOf?->preview_seed) {
            app(LaravelApps::class)->runCommand($app, 'artisan', 'db:seed --force');
        }
    }

    /**
     * 首次发布之后：站点开始提供该版本，worker 和调度器启动，然后运行
     * 健康检查。返回发现的问题（如果有）。
     *
     * @param  array<string, mixed>|null  $health  设置为检查结果
     */
    private function goLive(AgentClient $agent, Processes $processes, LaravelApp $app, ?array &$health): string
    {
        $site = $app->site;
        $app->fill([
            'path' => LaravelApp::MANAGED_PATH,
            'status' => LaravelAppStatus::Active,
            'installed_at' => $app->installed_at ?? now(),
        ])->save();
        $problems = [];
        try {
            $site->update(['web_root' => $app->webRoot()]);
            $result = $agent->call('site.apply', $site->agentSpec(), config('cpx.agent.job_timeout'));
            $site->update(['document_root' => $result['document_root'] ?? $site->document_root]);
        } catch (AgentException $e) {
            $problems[] = __('The site could not be switched to the new release: :reason', ['reason' => ($e->reason ?: $e->getMessage())]);
        }
        try {
            $processes->apply($app);
            $app->update(['processes_state' => 'ok', 'processes_error' => null]);
        } catch (AgentException $e) {
            $app->update(['processes_state' => 'failed', 'processes_error' => $e->reason ?: $e->getMessage()]);
            $problems[] = __('Queue workers or the scheduler could not be started.');
        }
        if ($problems === []) {
            try {
                $health = $agent->call('laravel.health', ['domain' => $site->domain, 'path' => $app->health_path], config('cpx.agent.job_timeout'));
                if (! ($health['ok'] ?? false)) {
                    $problems[] = __('Health check failed: :reason', ['reason' => ($health['status'] ?? 0) ? 'HTTP '.$health['status'] : ($health['error'] ?? __('no response'))]);
                }
            } catch (AgentException $e) {
                $problems[] = __('The health check could not run: :reason', ['reason' => ($e->reason ?: $e->getMessage())]);
            }
        }

        return implode('; ', $problems);
    }

    /**
     * @return array<string, mixed>
     */
    private function spec(LaravelApp $app, LaravelDeployment $deployment, bool $first): array
    {
        return $app->target() + [
            'run' => $deployment->run,
            'release' => (string) $deployment->number,
            'source' => $app->repository !== null
                ? ['type' => 'git', 'repository' => $app->repository, 'ref' => (string) ($deployment->ref ?? '')]
                : ['type' => 'create', 'package' => $app->package ?? 'laravel/laravel'],
            'build' => [
                'frontend' => $deployment->frontend,
                'package_manager' => (string) $app->package_manager,
                'migrate' => $deployment->migrate,
            ],
            'hooks' => $app->hookScripts(),
            'env' => (object) ($first ? ($app->install_env ?? []) : []),
            // 在站点上发现的应用会带上它自己的 .env 和 storage。
            'seed_from' => $app->isManaged() ? '' : $app->path,
            // 首次发布在站点开始提供它之后才检查。
            'health' => $first ? null : ['path' => $app->health_path],
            'rollback' => $app->auto_rollback,
            'keep' => $app->keep_releases,
            // 预览环境使用其应用的部署密钥拉取代码。
            'key_from' => $app->isPreview() ? (string) $app->previewOf?->site?->domain : '',
        ];
    }

    private function fail(LaravelApp $app, LaravelDeployment $deployment, string $error): void
    {
        $deployment->update(['status' => DeploymentStatus::Failed, 'error' => $error, 'finished_at' => now()]);
        if ($deployment->kind === 'install') {
            $app->update(['status' => LaravelAppStatus::Failed, 'last_error' => $error]);
        }
    }

    public function failed(?Throwable $e): void
    {
        $deployment = $this->deployment->fresh('app');
        if ($deployment !== null && $deployment->status->isBusy()) {
            $this->fail($deployment->app, $deployment, $e?->getMessage() ?? __('The deployment was interrupted.'));
        }
    }
}
