<?php

namespace App\Jobs;

use App\Enums\CertificateStatus;
use App\Enums\DeploymentStatus;
use App\Enums\LaravelAppStatus;
use App\Enums\SiteStatus;
use App\Models\LaravelApp;
use App\Models\LaravelDeployment;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Services\Git\GitAccounts;
use App\Services\Git\GitProviderException;
use App\Services\Laravel\AppTemplates;
use App\Services\Laravel\Processes;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * 在站点就绪后为其安装应用模板：先创建新站点并为其获取证书
 * （这样 APP_URL 以 https:// 开头）。
 *
 * Git 模板会变成其仓库的一次部署（安装命令在首次发布后运行，
 * 参见 DeployLaravelApp）。包模板会被下载并解压到 app/，运行其
 * 安装命令，然后站点开始以 app/public 提供服务，并启动其 worker
 * 和调度器。
 */
class InstallFromTemplate implements ShouldQueue
{
    use Queueable;

    /** 等待站点也计入尝试次数：每次 15 秒。 */
    public int $tries = 60;

    public int $timeout = 2400;

    /** 用于等待证书签发的最多尝试次数。 */
    private const CERTIFICATE_WAIT = 12;

    public function __construct(public LaravelDeployment $deployment) {}

    public function handle(AgentClient $agent, AppTemplates $templates, GitAccounts $accounts, Processes $processes): void
    {
        $deployment = $this->deployment->fresh(['app.site.systemUser', 'app.site.certificate', 'app.site.certificates', 'app.template.gitAccount']);
        if ($deployment === null || $deployment->status !== DeploymentStatus::Queued) {
            return;
        }
        $app = $deployment->app;
        $site = $app->site;
        if ($app->status !== LaravelAppStatus::Installing) {
            return;
        }
        if ($site->status === SiteStatus::Failed || $site->status === SiteStatus::Deleting) {
            $this->fail($app, $deployment, __('The site could not be created; the application was not installed.'));

            return;
        }
        if ($site->status !== SiteStatus::Active
            || ($site->pendingCertificate()?->status === CertificateStatus::Issuing && $this->attempts() <= self::CERTIFICATE_WAIT)) {
            $this->release(15);

            return;
        }
        $template = $app->template;
        if ($template === null) {
            $this->fail($app, $deployment, __('The template was deleted; the application could not be installed.'));

            return;
        }

        try {
            $db = $templates->database($app, $template);
        } catch (AgentException $e) {
            $this->fail($app, $deployment, __('The database could not be created: :reason', ['reason' => $e->reason ?: $e->getMessage()]));

            return;
        }
        $app->refresh();
        $values = $templates->values($app, $db);

        if (! $template->isPackage()) {
            $this->deployFromGit($agent, $templates, $accounts, $app, $deployment, $db, $values);

            return;
        }
        $this->installPackage($agent, $templates, $processes, $app, $deployment, $values);
    }

    /**
     * @param  array<string, string>|null  $db
     * @param  array<string, string>  $values
     */
    private function deployFromGit(AgentClient $agent, AppTemplates $templates, GitAccounts $accounts, LaravelApp $app, LaravelDeployment $deployment, ?array $db, array $values): void
    {
        $template = $app->template;
        $site = $app->site;
        if ($template->private && $app->deploy_key === null) {
            try {
                $key = (string) ($agent->call('laravel.key', $app->target(), config('cpx.agent.job_timeout'))['public_key'] ?? '');
            } catch (AgentException $e) {
                $this->fail($app, $deployment, __('The deploy key could not be created: :reason', ['reason' => $e->reason ?: $e->getMessage()]));

                return;
            }
            $app->update(['deploy_key' => $key]);
            if ($template->gitAccount !== null && $template->remote_repository !== null) {
                try {
                    $id = $accounts->addDeployKey($template->gitAccount, $template->remote_repository, $accounts->keyTitle($site->domain), $key);
                    $app->update(['git_account_id' => $template->git_account_id, 'remote_repository' => $template->remote_repository, 'remote_key_id' => $id]);
                } catch (GitProviderException $e) {
                    $this->fail($app, $deployment, __('Could not add the deploy key to the repository: :reason', ['reason' => $e->getMessage()]));

                    return;
                }
            }
        }
        $app->update(['install_env' => $templates->env($app, $template, $db, $values)]);
        // 部署在此任务内直接执行：DeployLaravelApp 与从 Laravel 页面
        // 安装时的工作相同。
        app()->call([new DeployLaravelApp($deployment), 'handle']);
    }

    /**
     * @param  array<string, string>  $values
     */
    private function installPackage(AgentClient $agent, AppTemplates $templates, Processes $processes, LaravelApp $app, LaravelDeployment $deployment, array $values): void
    {
        $template = $app->template;
        $site = $app->site;
        $deployment->update(['status' => DeploymentStatus::Running, 'started_at' => now()]);
        try {
            $download = $templates->packageDownload($template);
        } catch (GitProviderException $e) {
            $this->fail($app, $deployment, __('Release package not found: :reason', ['reason' => $e->getMessage()]));

            return;
        }
        $env = filled($template->env_template) ? $templates->env($app, $template, ($app->template_setup ?? [])['db'] ?? null, $values) : [];
        try {
            $result = $agent->call('laravel.package.install', $app->agentApp() + [
                'run' => $deployment->run,
                'url' => $download['url'],
                'headers' => (object) $download['headers'],
                'sha256' => $download['sha256'],
                'env' => (object) $env,
                'files' => $templates->files($app),
                'version_file' => $template->version_file ?: 'VERSION',
                // 重试会替换失败尝试已解压的内容。
                'replace' => $deployment->number > 1,
            ], config('cpx.agent.deploy_timeout'));
        } catch (AgentException $e) {
            $this->fail($app, $deployment, $e->reason ?: $e->getMessage());

            return;
        }
        $version = ($result['version'] ?? '') ?: $template->latest_version;
        $deployment->update(['ref' => $version]);

        // 安装命令会保留已填写的答案直到成功，因此“重试”可以再次运行它们。
        $setup = $app->template_setup;
        $problem = $templates->runSetup($app, $deployment->run);
        if ($problem !== null) {
            $app->update(['template_setup' => $setup]);
            $this->fail($app, $deployment, $problem);

            return;
        }

        $app->fill([
            'status' => LaravelAppStatus::Active,
            'installed_at' => now(),
            'template_version' => $version,
            'last_error' => null,
        ])->save();
        $problems = [];
        try {
            $site->update(['web_root' => $app->webRoot()]);
            $applied = $agent->call('site.apply', $site->agentSpec(), config('cpx.agent.job_timeout'));
            $site->update(['document_root' => $applied['document_root'] ?? $site->document_root]);
        } catch (AgentException $e) {
            $problems[] = __('Could not point the site at the application: :reason', ['reason' => $e->reason ?: $e->getMessage()]);
        }
        try {
            $processes->apply($app->fresh(['site.systemUser', 'workers']));
            $app->update(['processes_state' => 'ok', 'processes_error' => null]);
        } catch (AgentException $e) {
            $app->update(['processes_state' => 'failed', 'processes_error' => $e->reason ?: $e->getMessage()]);
            $problems[] = __('Queue workers or the scheduler could not be started.');
        }
        $health = null;
        if ($problems === []) {
            try {
                $health = $agent->call('laravel.health', ['domain' => $site->domain, 'path' => $app->health_path], config('cpx.agent.job_timeout'));
                if (! ($health['ok'] ?? false)) {
                    $problems[] = __('Health check failed: :reason', ['reason' => ($health['status'] ?? 0) ? 'HTTP '.$health['status'] : ($health['error'] ?? __('no response'))]);
                }
            } catch (AgentException $e) {
                $problems[] = __('The health check could not run: :reason', ['reason' => $e->reason ?: $e->getMessage()]);
            }
        }
        $deployment->update([
            'status' => $problems === [] ? DeploymentStatus::Succeeded : DeploymentStatus::Unhealthy,
            'error' => $problems === [] ? null : implode('; ', $problems),
            'health_status' => $health['status'] ?? null,
            'health_ms' => $health['ms'] ?? null,
            'finished_at' => now(),
        ]);
    }

    private function fail(LaravelApp $app, LaravelDeployment $deployment, string $error): void
    {
        $deployment->update(['status' => DeploymentStatus::Failed, 'error' => $error, 'finished_at' => now(), 'started_at' => $deployment->started_at ?? now()]);
        $app->update(['status' => LaravelAppStatus::Failed, 'last_error' => $error]);
    }

    public function failed(?Throwable $e): void
    {
        $deployment = $this->deployment->fresh('app');
        if ($deployment !== null && $deployment->status->isBusy()) {
            $this->fail($deployment->app, $deployment, $e?->getMessage() ?? __('The install was interrupted.'));
        }
    }
}
