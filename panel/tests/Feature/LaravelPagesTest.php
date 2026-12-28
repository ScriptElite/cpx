<?php

namespace Tests\Feature;

use App\Enums\DeploymentStatus;
use App\Enums\LaravelAppStatus;
use App\Jobs\DeployLaravelApp;
use App\Jobs\ProvisionSite;
use App\Jobs\RemoveLaravelApp;
use App\Jobs\RunLaravelCommand;
use App\Jobs\SyncLaravelProcesses;
use App\Livewire\Laravel\LaravelIndex;
use App\Livewire\Laravel\LaravelShow;
use App\Livewire\Laravel\Sections\Access;
use App\Livewire\Laravel\Sections\Backups;
use App\Livewire\Laravel\Sections\Commands;
use App\Livewire\Laravel\Sections\Deployments;
use App\Livewire\Laravel\Sections\Environment;
use App\Livewire\Laravel\Sections\Logs;
use App\Livewire\Laravel\Sections\Maintenance;
use App\Livewire\Laravel\Sections\Overview;
use App\Livewire\Laravel\Sections\Previews;
use App\Livewire\Laravel\Sections\Processes;
use App\Livewire\Laravel\Sections\Queues;
use App\Livewire\Laravel\Sections\Scheduler;
use App\Models\LaravelApp;
use App\Models\LaravelDeployment;
use App\Models\Site;
use App\Models\SystemUser;
use App\Models\User;
use App\Services\Agent\AgentClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Mockery;
use Mockery\MockInterface;
use Tests\TestCase;

class LaravelPagesTest extends TestCase
{
    use RefreshDatabase;

    private MockInterface $agent;

    private string $env = "APP_NAME=Cargo\nAPP_KEY=base64:abc\nDB_PASSWORD=secret\n";

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::factory()->create(['name' => '李明']));
        Queue::fake();
        // 各区块是懒加载的；测试每次请求它们时都关闭懒加载（该标记在每个请求后重置）。
        $this->agent = Mockery::mock(AgentClient::class);
        $this->agent->shouldReceive('call')->andReturnUsing(fn (string $method, array $params = []) => $this->answer($method, $params))->byDefault();
        $this->app->instance(AgentClient::class, $this->agent);
    }

    /**
     * 健康的 dry-run Agent 会给出的答案。
     *
     * @param  array<string, mixed>  $params
     */
    private function answer(string $method, array $params): mixed
    {
        return match ($method) {
            'php.versions' => ['8.2', '8.3', '8.4', '8.5'],
            'laravel.health' => ['ok' => true, 'status' => 200, 'ms' => 41],
            'laravel.status' => [
                'exists' => true, 'current' => '2', 'releases' => [['name' => '2'], ['name' => '1']],
                'maintenance' => null, 'workers' => [['worker' => 'default', 'unit' => 'cpx-queue-api.fastcargo.app_default@1.service', 'state' => 'active']],
                'schedule' => ['enabled' => true, 'last_run' => now()->subSeconds(30)->toIso8601String(), 'tasks' => [['command' => 'inspire', 'at' => now()->format('Y-m-d H:i:s'), 'duration' => '4.21ms', 'ok' => true]]],
                'processes' => [['name' => 'horizon', 'unit' => 'cpx-proc-api.fastcargo.app_horizon.service', 'enabled' => true, 'state' => 'active']],
                'info' => ['laravel' => '13.6.0', 'packages' => ['laravel/horizon' => 'v5.40.1', 'laravel/reverb' => 'v1.6.2']],
            ],
            'laravel.probe' => match ($params['kind']) {
                'about' => ['laravel' => '13.6.0', 'environment' => 'production', 'debug' => false, 'queue' => 'database', 'cache' => 'database', 'database' => 'sqlite', 'session' => 'database'],
                'queues' => ['sizes' => [['connection' => '', 'queue' => 'default', 'size' => 15]], 'failed' => 3,
                    'default' => 'database', 'connections' => ['sync', 'database', 'beanstalkd', 'sqs', 'redis', 'deferred', 'background', 'failover']],
                'failed' => [['id' => '5f0c', 'connection' => 'database', 'queue' => 'default', 'job' => 'App\Jobs\SendManifest', 'error' => 'ConnectionException: timeout', 'failed_at' => '2026-10-18 21:00:00']],
                'schedule' => [['key' => '3f1b2c4d5e6f7a80', 'command' => 'inspire', 'description' => '', 'expression' => '0 * * * *', 'next' => now()->addHour()->toIso8601String(), 'timezone' => 'UTC'],
                    ['key' => '9c8b7a6f5e4d3c21', 'command' => 'reports:daily', 'description' => 'Daily report', 'expression' => '0 2 * * *', 'next' => now()->addDay()->toIso8601String(), 'timezone' => 'UTC']],
            },
            'laravel.env.get' => ['env' => $this->env, 'example' => "APP_NAME=\nAPP_URL=\n"],
            'laravel.env.set' => ['cached' => true, 'output' => '', 'restarted' => true],
            'laravel.logs' => ['files' => [['name' => 'laravel-2026-10-18.log', 'size' => 120]], 'file' => 'laravel-2026-10-18.log',
                'content' => "[2026-10-18 21:05:13] production.ERROR: The shipping service could not be reached\n#0 trace\n[2026-10-18 21:06:00] production.INFO: Synced\n", 'truncated' => false],
            'laravel.run.read' => ['data' => "\$ php artisan about\nok\n", 'offset' => 22, 'size' => 22],
            'laravel.key' => ['public_key' => 'ssh-ed25519 AAAAC3Nza cpx@api.fastcargo.app'],
            'laravel.maintenance' => ['exit_code' => 0, 'ms' => 120],
            'laravel.queue.restart' => [],
            'laravel.scan' => [['domain' => 'blueclinic.com', 'path' => 'public_html/booking', 'laravel' => '11.45.0', 'php_requirement' => '^8.4', 'package_manager' => 'npm']],
            default => throw new \RuntimeException("unexpected agent call {$method}"),
        };
    }

    private function laravelApp(array $attributes = []): LaravelApp
    {
        $site = Site::factory()->for(SystemUser::factory()->state(['name' => 'fastcargo']))->create(['domain' => 'api.fastcargo.app', 'web_root' => 'laravel/current/public']);
        $app = LaravelApp::factory()->for($site)->create($attributes + ['current_release' => '2']);
        $app->workers()->create(['name' => 'default']);

        return $app;
    }

    public function test_list_shows_apps_with_version_branch_and_workers(): void
    {
        $app = $this->laravelApp(['php_requirement' => '^8.5']);
        LaravelDeployment::create(['laravel_app_id' => $app->id, 'number' => 2, 'kind' => 'deploy', 'status' => DeploymentStatus::Succeeded, 'release' => '2', 'run' => 'deploy-2', 'finished_at' => now()]);

        $this->get(route('laravel.index'))->assertOk()
            ->assertSee('api.fastcargo.app')
            ->assertSee('13.6')
            ->assertSee('main')
            ->assertSee('1 worker')
            ->assertSee('composer.json wants PHP ^8.5, the site has PHP 8.4');
    }

    public function test_install_wizard_installs_a_new_project(): void
    {
        $site = Site::factory()->create(['domain' => 'coffee.example.com']);
        Site::factory()->create(['domain' => 'taken.com'])->laravelApp()->create(['path' => LaravelApp::MANAGED_PATH, 'status' => LaravelAppStatus::Active, 'source' => 'create']);

        $page = Livewire::withoutLazyLoading()->test(LaravelIndex::class)->call('openInstall')
            ->assertSet('siteId', $site->id)
            ->assertSet('phpVersion', '8.4')
            ->assertViewHas('sites', fn ($sites) => $sites->pluck('domain')->all() === ['coffee.example.com']);

        $page->set('source', 'git')->call('install')->assertHasErrors(['repository' => 'required_if']);
        $page->set('source', 'create')->set('phpVersion', '8.2')->call('install')->assertHasErrors('phpVersion');
        $page->set('phpVersion', '8.4')->set('kit', 'react')->set('database', 'sqlite')->call('install')->assertHasNoErrors()->assertRedirect();

        $app = $site->laravelApp()->sole();
        $this->assertSame('laravel/react-starter-kit', $app->package);
        Queue::assertPushed(DeployLaravelApp::class);
    }

    public function test_private_repository_shows_the_deploy_key_before_installing(): void
    {
        $site = Site::factory()->for(SystemUser::factory()->state(['name' => 'fastcargo']))->create(['domain' => 'api.fastcargo.app']);
        $this->agent->shouldReceive('call')->once()->with('laravel.key', ['domain' => 'api.fastcargo.app', 'user' => 'fastcargo', 'php_version' => '8.4'], Mockery::any())
            ->andReturn(['public_key' => 'ssh-ed25519 AAAAC3Nza cpx@api.fastcargo.app']);

        $page = Livewire::withoutLazyLoading()->test(LaravelIndex::class)->call('openInstall', $site->id)
            ->set('source', 'git')->set('repository', 'fastcargo/api')->set('private', true)->set('database', 'none')
            ->call('install')
            ->assertSet('step', 'key')
            ->assertSee('ssh-ed25519 AAAAC3Nza');
        $this->assertSame(0, LaravelApp::count());

        $page->call('install')->assertRedirect();
        $app = LaravelApp::sole();
        $this->assertSame('git@github.com:fastcargo/api.git', $app->repository);
        $this->assertSame('ssh-ed25519 AAAAC3Nza cpx@api.fastcargo.app', $app->deploy_key);
    }

    public function test_scan_finds_apps_and_adopts_them_with_undo(): void
    {
        $site = Site::factory()->create(['domain' => 'blueclinic.com', 'php_version' => '8.3']);

        $page = Livewire::withoutLazyLoading()->test(LaravelIndex::class)->call('scan')
            ->assertSee('blueclinic.com')
            ->assertSee('The application needs PHP ^8.4')
            ->assertSee('it is fixed when connecting');
        $page->call('adopt', 0)->assertDispatched('toast');

        $app = $site->laravelApp()->sole();
        $this->assertSame('public_html/booking', $app->path);
        $this->assertSame('public_html/booking/public', $site->fresh()->web_root);

        $page->call('undoAdopt', $app->id, null);
        $this->assertSame(0, LaravelApp::count());
        $this->assertNull($site->fresh()->web_root);
        // ProvisionSite 是唯一的：排队的那一个会应用最终的 Web 根目录。
        Queue::assertPushed(ProvisionSite::class);
    }

    public function test_health_shows_the_preferred_address_and_when_it_was_checked(): void
    {
        $app = $this->laravelApp();
        $answers = [
            ['ok' => true, 'status' => 200, 'ms' => 38, 'url' => 'https://www.api.fastcargo.app/up'],
            ['ok' => false, 'status' => 301, 'ms' => 4, 'url' => 'http://api.fastcargo.app/up', 'location' => 'https://other.example/up'],
        ];
        $this->agent->shouldReceive('call')->with('laravel.health', Mockery::any(), Mockery::any())->andReturnUsing(function () use (&$answers) {
            return array_shift($answers);
        });

        $page = Livewire::withoutLazyLoading()->test(Overview::class, ['appId' => $app->id])
            ->assertSee('200 · 38 ms')
            ->assertSee('https://www.api.fastcargo.app/up')
            ->assertSee('Kontrol ediliyor')
            ->assertSee(now()->format('H:i'));
        $page->call('checkHealth')
            ->assertSee('301')
            ->assertSee('Redirects to another address: https://other.example/up');
    }

    public function test_app_page_and_every_section_render(): void
    {
        $app = $this->laravelApp();
        LaravelDeployment::create(['laravel_app_id' => $app->id, 'number' => 2, 'kind' => 'deploy', 'status' => DeploymentStatus::Succeeded, 'release' => '2', 'commit' => str_repeat('c', 40), 'run' => 'deploy-2', 'finished_at' => now()]);
        LaravelDeployment::create(['laravel_app_id' => $app->id, 'number' => 1, 'kind' => 'install', 'status' => DeploymentStatus::Succeeded, 'release' => '1', 'run' => 'install-1', 'finished_at' => now()->subDay()]);

        $this->get(route('laravel.show', $app))->assertOk()
            ->assertSee('Overview')->assertSee('Previews')->assertSee('Access & API')->assertDontSee('Coming in later versions')
            ->assertSee('Run command');

        Livewire::withoutLazyLoading()->test(Overview::class, ['appId' => $app->id])->assertSee('200 · 41 ms')->assertSee('#2 · ccccccc')->assertSee('15 waiting · 1 workers')->assertSee('3 failed jobs');
        Livewire::withoutLazyLoading()->test(Deployments::class, ['appId' => $app->id])->assertSee('fastcargo/api')->assertSee('Return to this release')->assertSee($app->webhookUrl());
        Livewire::withoutLazyLoading()->test(Environment::class, ['appId' => $app->id])->assertSee('APP_NAME')->assertSet('rows.0', ['key' => 'APP_NAME', 'value' => 'Cargo']);
        Livewire::withoutLazyLoading()->test(Commands::class, ['appId' => $app->id])->assertSee('php artisan')->assertSee('migrate --force');
        Livewire::withoutLazyLoading()->test(Queues::class, ['appId' => $app->id])->assertSee('Running')->assertSee('15');
        Livewire::withoutLazyLoading()->test(Scheduler::class, ['appId' => $app->id])->assertSee('inspire')->assertSee('0 * * * *')->assertSee('Succeeded');
        Livewire::withoutLazyLoading()->test(Logs::class, ['appId' => $app->id])->assertSee('The shipping service could not be reached')
            ->set('level', 'error')->assertDontSee('Synced');
        Livewire::withoutLazyLoading()->test(Maintenance::class, ['appId' => $app->id])->assertSee('Application open')->assertSee('Put into maintenance mode');
        Livewire::withoutLazyLoading()->test(Previews::class, ['appId' => $app->id])->assertSee('pr-{numara}.api.fastcargo.app')->assertSee('No preview environments');
        Livewire::withoutLazyLoading()->test(Processes::class, ['appId' => $app->id])->assertSee('Horizon')->assertSee('Octane')->assertSee('composer require laravel/octane');
        Livewire::withoutLazyLoading()->test(Backups::class, ['appId' => $app->id])->assertSee('No backups yet')->assertSee('Back up now');
        Livewire::withoutLazyLoading()->test(Access::class, ['appId' => $app->id])->assertSee('李明')->assertSee('Server administrator')->assertSee(route('api.deploy', 'api.fastcargo.app'));
    }

    public function test_install_progress_streams_the_log(): void
    {
        $app = $this->laravelApp(['status' => LaravelAppStatus::Installing, 'current_release' => null]);
        LaravelDeployment::create(['laravel_app_id' => $app->id, 'number' => 1, 'kind' => 'install', 'status' => DeploymentStatus::Running, 'run' => 'install-abc']);

        $page = Livewire::withoutLazyLoading()->test(LaravelShow::class, ['app' => $app->id])->assertSee('Installing')->assertDontSee('Overview');
        $this->assertSame(['data' => "\$ php artisan about\nok\n", 'offset' => 22, 'more' => false, 'done' => false], $page->instance()->readRun('install-abc', 0));
        $this->assertNull($page->instance()->readRun('someone-elses-run', 0));
    }

    public function test_deploy_from_the_page_header(): void
    {
        $app = $this->laravelApp();

        Livewire::withoutLazyLoading()->test(LaravelShow::class, ['app' => $app->id])
            ->call('openDeploy')->assertSet('deploying', true)->assertSet('ref', 'main')
            ->set('ref', 'release/2.8')->set('migrate', false)
            ->call('deploy')
            ->assertSet('section', 'deployments')
            ->assertDispatched('show-deploy-log');

        $deployment = $app->deployments()->sole();
        $this->assertSame('release/2.8', $deployment->ref);
        $this->assertFalse($deployment->migrate);
        $this->assertSame('李明', $deployment->triggered_by);
        Queue::assertPushed(DeployLaravelApp::class);

        // 没有仓库就没有可部署的内容。
        $app->update(['repository' => null]);
        Livewire::withoutLazyLoading()->test(LaravelShow::class, ['app' => $app->id])->call('openDeploy')->assertSet('deploying', false);
    }

    public function test_env_save_keeps_history_and_can_be_undone(): void
    {
        $app = $this->laravelApp();
        Livewire::withoutLazyLoading()->test(Environment::class, ['appId' => $app->id])->call('addRow', 'bad key')->call('save')->assertHasErrors('rows.3.key');

        $this->agent->shouldReceive('call')->once()->with('laravel.env.set', Mockery::on(fn ($p) => $p['content'] === "APP_NAME='Fast Cargo'\nAPP_KEY=base64:abc\nDB_PASSWORD=secret\n\nAPP_URL=https://api.fastcargo.app\n"), Mockery::any())
            ->andReturn(['cached' => true]);

        $page = Livewire::withoutLazyLoading()->test(Environment::class, ['appId' => $app->id])
            ->set('rows.0.value', 'Fast Cargo')
            ->call('addRow', 'APP_URL')
            ->set('rows.3.value', 'https://api.fastcargo.app')
            ->call('save')
            ->assertHasNoErrors()
            ->assertDispatched('toast', message: '.env saved, config:cache refreshed.');

        $version = $app->envVersions()->sole();
        $this->assertSame($this->env, $version->content);
        $this->assertSame('APP_URL added, APP_NAME changed', $version->summary);
        $this->assertNotSame($this->env, $version->getRawOriginal('content'), 'stored encrypted');

        $this->agent->shouldReceive('call')->once()->with('laravel.env.set', Mockery::on(fn ($p) => $p['content'] === $this->env), Mockery::any())->andReturn(['cached' => true]);
        $page->call('restore', $version->id);
        $this->assertSame(2, $app->envVersions()->count());

    }

    public function test_commands_run_in_the_background(): void
    {
        $app = $this->laravelApp();

        Livewire::withoutLazyLoading()->test(Commands::class, ['appId' => $app->id])
            ->set('command', 'php artisan migrate:status')
            ->call('run')
            ->assertHasNoErrors();
        $command = $app->commands()->sole();
        $this->assertSame(['artisan', 'migrate:status'], [$command->tool, $command->command]);
        Queue::assertPushed(RunLaravelCommand::class);

        Livewire::withoutLazyLoading()->test(Commands::class, ['appId' => $app->id])->set('tool', 'node')->set('packageManager', 'pnpm')->set('command', 'run build')->call('run');
        $this->assertSame('pnpm', $app->commands()->latest('id')->first()->tool);

        Livewire::withoutLazyLoading()->test(Commands::class, ['appId' => $app->id])->set('command', 'about --only="env')->call('run')->assertHasErrors('command');
        Livewire::withoutLazyLoading()->test(Commands::class, ['appId' => $app->id])->set('command', 'route:list')->call('saveCommand');
        $this->assertContains('route:list', $app->fresh()->saved_commands['artisan']);
    }

    public function test_queue_workers_scale_and_apply(): void
    {
        $app = $this->laravelApp();
        $worker = $app->workers()->sole();

        Livewire::withoutLazyLoading()->test(Queues::class, ['appId' => $app->id])->call('scale', $worker->id, 1)->call('scale', $worker->id, 1);
        $this->assertSame(3, $worker->fresh()->processes);
        $this->assertSame('syncing', $app->fresh()->processes_state);
        Queue::assertPushed(SyncLaravelProcesses::class);

        Livewire::withoutLazyLoading()->test(Queues::class, ['appId' => $app->id])->call('openWorker')
            ->set('form.name', 'Reports')->set('form.queue', 'reports, default')->set('form.timeout', 900)
            ->call('saveWorker')->assertHasNoErrors();
        $this->assertSame('reports,default', $app->workers()->where('name', 'reports')->sole()->queue);

        $this->agent->shouldReceive('call')->once()->with('laravel.run', Mockery::on(fn ($p) => $p['args'] === ['queue:retry', '5f0c'] && ! isset($p['run'])), Mockery::any())->andReturn(['exit_code' => 0]);
        Livewire::withoutLazyLoading()->test(Queues::class, ['appId' => $app->id])->call('openFailed')->assertSee('App\Jobs\SendManifest')->call('failedAction', 'retry', '5f0c');
    }

    public function test_a_worker_cannot_use_a_queue_connection_the_application_does_not_have(): void
    {
        $app = $this->laravelApp();
        $worker = $app->workers()->sole();

        // 队列连接字段中的数据库连接名会被拒绝。
        Livewire::withoutLazyLoading()->test(Queues::class, ['appId' => $app->id])->call('openWorker', $worker->id)
            ->assertSet('connections', ['sync', 'database', 'beanstalkd', 'sqs', 'redis', 'deferred', 'background', 'failover'])
            ->assertSee('Default (database)')
            ->set('form.connection', 'pgsql')->call('saveWorker')
            ->assertHasErrors('form.connection')
            ->assertSee('The application has no queue connection named pgsql')
            ->assertSee('pgsql is the name of a database connection');
        $this->assertNull($worker->fresh()->connection);
        Queue::assertNotPushed(SyncLaravelProcesses::class);

        Livewire::withoutLazyLoading()->test(Queues::class, ['appId' => $app->id])->call('openWorker', $worker->id)
            ->set('form.connection', 'redis')->call('saveWorker')->assertHasNoErrors();
        $this->assertSame('redis', $worker->fresh()->connection);

        // 在检查前保存的 worker 会显示无法启动的原因，点一下
        // 就能把它恢复到默认连接，并支持撤销。
        $worker->update(['connection' => 'pgsql']);
        $app->refresh()->update(['processes_state' => 'ok']);
        Livewire::withoutLazyLoading()->test(Queues::class, ['appId' => $app->id])
            ->assertSee('No connection')
            ->assertSee('The worker cannot start:')
            ->assertSee('Use the default connection')
            ->call('useDefaultConnection', $worker->id)
            ->assertDispatched('toast')
            ->call('restoreConnection', $worker->id, 'pgsql');
        $this->assertSame('pgsql', $worker->fresh()->connection);

        Livewire::withoutLazyLoading()->test(Queues::class, ['appId' => $app->id])->call('useDefaultConnection', $worker->id);
        $this->assertNull($worker->fresh()->connection);
        Livewire::withoutLazyLoading()->test(Queues::class, ['appId' => $app->id])->assertDontSee('The worker cannot start:');
    }

    public function test_workers_reach_the_server_with_their_own_queue_connection(): void
    {
        $app = $this->laravelApp();
        $app->workers()->create(['name' => 'mail', 'connection' => 'redis', 'queue' => 'mail']);
        $sent = null;
        $this->agent->shouldReceive('call')->with('laravel.queue.apply', Mockery::any(), Mockery::any())
            ->andReturnUsing(function (string $method, array $params) use (&$sent) {
                $sent = $params['workers'];

                return [];
            });
        $this->agent->shouldReceive('call')->with(Mockery::anyOf('laravel.schedule.apply', 'laravel.process.apply'), Mockery::any(), Mockery::any())->andReturn([]);

        // 从数据库加载时，Eloquent 自身的 $connection 是
        // 面板的数据库连接；它绝不能用于 queue:work。
        (new SyncLaravelProcesses($app))->handle(app(\App\Services\Laravel\Processes::class));

        $this->assertSame(['default' => '', 'mail' => 'redis'], collect($sent)->pluck('connection', 'name')->all());
        $this->assertSame('ok', $app->fresh()->processes_state);
    }

    public function test_a_default_queue_connection_missing_from_the_application_is_shown(): void
    {
        $app = $this->laravelApp();
        $this->agent->shouldReceive('call')->with('laravel.probe', Mockery::on(fn ($p) => $p['kind'] === 'queues'), Mockery::any())
            ->andReturn(['sizes' => [], 'failed' => 0, 'default' => 'rabbitmq', 'connections' => ['sync', 'database']]);

        Livewire::withoutLazyLoading()->test(Queues::class, ['appId' => $app->id])
            ->assertSee('QUEUE_CONNECTION=rabbitmq in .env is not defined in the application\'s config/queue.php.')
            ->assertDontSee('Use the default connection');
    }

    public function test_scheduler_and_maintenance(): void
    {
        $app = $this->laravelApp(['scheduler' => false]);
        Livewire::withoutLazyLoading()->test(Scheduler::class, ['appId' => $app->id])->call('toggle');
        $this->assertTrue($app->fresh()->scheduler);
        Queue::assertPushed(SyncLaravelProcesses::class);

        Livewire::withoutLazyLoading()->test(Scheduler::class, ['appId' => $app->id])->call('runNow', 'inspire')->assertDispatched('show-section', section: 'commands');
        $this->assertSame('inspire', $app->commands()->sole()->command);

        $this->agent->shouldReceive('call')->once()->with('laravel.maintenance', Mockery::on(fn ($p) => $p['down'] === true && $p['secret'] === 'ekip-girisi-2026' && $p['retry'] === 30), Mockery::any())
            ->andReturn(['exit_code' => 0]);
        Livewire::withoutLazyLoading()->test(Maintenance::class, ['appId' => $app->id])->set('mode', 'app')->set('secret', 'ekip-girisi-2026')->set('retry', 30)->call('down')->assertHasNoErrors();
        $this->assertSame('ekip-girisi-2026', $app->fresh()->maintenance_secret);
    }

    public function test_single_scheduled_tasks_turn_off_and_back_on(): void
    {
        // 应用已不再拥有的键会在途中被丢弃。
        $app = $this->laravelApp(['skipped_tasks' => ['00000000deadbeef']]);
        $section = Livewire::withoutLazyLoading()->test(Scheduler::class, ['appId' => $app->id])
            ->call('toggleTask', '9c8b7a6f5e4d3c21')
            ->assertDispatched('toast', message: 'reports:daily will no longer run.');
        $this->assertSame(['9c8b7a6f5e4d3c21'], $app->fresh()->skipped_tasks);
        Queue::assertPushed(SyncLaravelProcesses::class);
        $section->assertSee('Off')->assertSee('reports:daily');

        // 撤销会调用同一个切换并将其重新打开。
        $section->call('toggleTask', '9c8b7a6f5e4d3c21')->assertDispatched('toast', message: 'reports:daily will run on schedule again.');
        $this->assertSame([], $app->fresh()->skipped_tasks);

        // 未知或格式错误的键不会产生任何更改。
        $section->call('toggleTask', 'ffffffffffffffff')->call('toggleTask', 'inspire');
        $this->assertSame([], $app->fresh()->skipped_tasks);
    }

    public function test_the_scheduler_tells_the_agent_which_tasks_to_skip(): void
    {
        $app = $this->laravelApp(['scheduler' => true, 'skipped_tasks' => ['9c8b7a6f5e4d3c21']]);
        $this->agent->shouldReceive('call')->once()->with('laravel.schedule.apply', Mockery::on(fn ($p) => $p['enabled'] === true && $p['skip'] === ['9c8b7a6f5e4d3c21']), Mockery::any())->andReturn([]);
        $this->agent->shouldReceive('call')->with(Mockery::anyOf('laravel.queue.apply', 'laravel.process.apply'), Mockery::any(), Mockery::any())->andReturn([]);
        app(\App\Services\Laravel\Processes::class)->apply($app);
    }

    public function test_removing_needs_the_domain_typed(): void
    {
        $app = $this->laravelApp();

        Livewire::withoutLazyLoading()->test(LaravelShow::class, ['app' => $app->id])->call('openRemove')->set('confirmDomain', 'wrong')->call('remove')->assertHasErrors('confirmDomain');
        Queue::assertNotPushed(RemoveLaravelApp::class);

        Livewire::withoutLazyLoading()->test(LaravelShow::class, ['app' => $app->id])->call('openRemove')->set('confirmDomain', 'api.fastcargo.app')->call('remove');
        $this->assertSame(LaravelAppStatus::Removing, $app->fresh()->status);
        Queue::assertPushed(RemoveLaravelApp::class, fn ($job) => $job->removeFiles);
    }

    public function test_site_page_links_to_the_laravel_tool(): void
    {
        $app = $this->laravelApp();
        $other = Site::factory()->create(['domain' => 'coffee.example.com']);

        $this->get(route('sites.show', $app->site))->assertOk()->assertSee(route('laravel.show', $app), false)->assertSee('Laravel 13.6')
            ->assertSee(route('laravel.show', [$app, 'section' => 'deployments']), false);
        $this->get(route('sites.show', $other))->assertOk()->assertSee(route('laravel.index', ['site' => $other->id]), false);
    }
}
