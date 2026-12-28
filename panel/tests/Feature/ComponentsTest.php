<?php

namespace Tests\Feature;

use App\Jobs\DeleteSite;
use App\Jobs\ProvisionSite;
use App\Jobs\RemoveLaravelApp;
use App\Jobs\RunComponentOperation;
use App\Jobs\SetupDatabaseServers;
use App\Jobs\SetupMailServer;
use App\Livewire\Components\ComponentIndex;
use App\Livewire\Databases\DatabaseIndex;
use App\Livewire\Laravel\Sections\Environment;
use App\Livewire\Sites\SiteIndex;
use App\Livewire\Sites\SitePhp;
use App\Models\Backup;
use App\Models\ComponentOperation;
use App\Models\Customer;
use App\Models\Database;
use App\Models\LaravelApp;
use App\Models\LaravelProcess;
use App\Models\Setting;
use App\Models\Site;
use App\Models\User;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Services\Components\Components;
use App\Services\Customers\Customers;
use App\Services\Databases\DatabaseServers;
use App\Services\Dns\Zones;
use App\Services\Mail\MailSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\Support\FakeAgent;
use Tests\TestCase;

/**
 * 软件管理：列出、带实时进度安装、拒绝
 * 移除正在使用的内容、数据库服务器、ModSecurity 设置；站点的
 * PHP 版本与 Web 服务器（Nginx 或 Nginx + Apache）；Laravel 的 Redis。
 */
class ComponentsTest extends TestCase
{
    use RefreshDatabase;

    private FakeAgent $agent;

    /** @var array<string, array<string, mixed>> 按 id 索引的 component.list */
    private array $components = [];

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->components = [
            'nginx' => ['id' => 'nginx', 'installed' => true, 'version' => '1.24.0-2ubuntu7', 'latest' => '1.24.0-2ubuntu7.1', 'running' => true, 'units' => ['nginx'], 'required' => 'Cpx serves every site with Nginx'],
            'apache' => ['id' => 'apache', 'installed' => false, 'running' => false],
            'php8.4' => ['id' => 'php8.4', 'installed' => true, 'version' => '8.4.13', 'running' => true, 'units' => ['php8.4-fpm'], 'used_by' => ['webmail (Roundcube)']],
            'php8.3' => ['id' => 'php8.3', 'installed' => true, 'version' => '8.3.6', 'running' => true, 'units' => ['php8.3-fpm']],
            'mysql' => ['id' => 'mysql', 'installed' => true, 'version' => '8.0.43', 'running' => true, 'units' => ['mysql']],
            'mariadb' => ['id' => 'mariadb', 'installed' => false, 'running' => false],
            'postgresql' => ['id' => 'postgresql', 'installed' => false, 'running' => false],
            'redis' => ['id' => 'redis', 'installed' => true, 'version' => '7.0.15', 'running' => true],
            'memcached' => ['id' => 'memcached', 'installed' => false, 'running' => false],
            'node24' => ['id' => 'node24', 'installed' => true, 'version' => '24.10.0', 'running' => true, 'default' => true],
            'composer' => ['id' => 'composer', 'installed' => true, 'version' => '2.8.12', 'running' => true],
            'modsecurity' => ['id' => 'modsecurity', 'installed' => true, 'version' => '3.3.5-2', 'running' => true, 'settings' => ['mode' => 'detect', 'paranoia' => 1]],
        ];
        $this->agent = new FakeAgent([
            'component.list' => fn () => ['components' => array_values($this->components), 'checked_at' => now()->subHours(3)->toIso8601String()],
            'component.install' => ['action' => 'install', 'status' => []],
            'component.run.read' => ['data' => "▸ 正在安装软件包：apache2\n$ apt-get install apache2\n✓ 安装完成\n", 'offset' => 60, 'size' => 60, 'done' => true],
            'component.check' => ['components' => []],
            'component.configure' => [],
            'php.versions' => ['8.3', '8.4'],
            'site.apply' => ['document_root' => '/home/coffee/web/coffeeshop.com/public_html'],
            'db.status' => ['servers' => ['mysql' => ['installed' => true, 'product' => 'mysql', 'running' => true]], 'manager' => ['configured' => true]],
            'redis.apply' => ['unit' => 'cpx-redis-coffeeshop.com.service'],
            'redis.remove' => ['removed' => true],
            'laravel.env.get' => ['env' => "APP_NAME=咖啡工坊\nCACHE_STORE=database\n", 'example' => null],
            'laravel.env.set' => ['cached' => true],
            'laravel.queue.apply' => [],
            'laravel.schedule.apply' => [],
            'laravel.process.apply' => [],
        ]);
        $this->app->instance(AgentClient::class, $this->agent);
        $this->actingAs(User::factory()->create());
    }

    private function site(array $attributes = []): Site
    {
        $site = Site::factory()->create(['domain' => 'coffeeshop.com', 'php_version' => '8.4', 'status' => 'active', ...$attributes]);
        $site->systemUser->update(['name' => 'coffee']);

        return $site;
    }

    public function test_lists_components_by_tab_with_status_and_usage(): void
    {
        $this->site();

        $this->get('/software')->assertOk()
            ->assertSee('Software')
            ->assertSee('Nginx')
            ->assertSee('Update available')
            ->assertSee('1.24.0-2ubuntu7.1')
            ->assertSee('Required. Cpx uses Nginx for all sites.')
            ->assertDontSee('PHP 8.4')
            ->assertSee('are now on the Services page')
            ->assertSee('Not installed')
            ->assertSee('Default for new sites')
            ->assertSee('Nginx + Apache + PHP-FPM (Apache is not installed)');

        Livewire::test(ComponentIndex::class)->set('tab', 'other')
            ->assertSee('Redis')
            ->assertSee('Node.js 24 LTS')
            ->assertSee('Used by builds')
            ->assertSee('Monitoring only · level 1')
            ->assertSee('SnappyMail')
            ->assertSee('Comes with the email server.')
            // 此 Agent 版本不认识。
            ->assertSee('The agent does not know this component');

        Livewire::test(ComponentIndex::class)->set('tab', 'databases')
            ->assertSee('MySQL')
            ->assertSee('MySQL is installed; MariaDB cannot be installed at the same time.')
            ->assertSee('phpMyAdmin and Adminer');
    }

    public function test_install_runs_in_the_background_with_its_log(): void
    {
        $page = Livewire::test(ComponentIndex::class)
            ->call('ask', 'apache', 'install')
            ->assertSee('Apache kurulsun mu?')
            ->call('confirm');

        $op = ComponentOperation::sole();
        $this->assertSame(['apache', 'install', 'queued'], [$op->component, $op->action, $op->status]);
        $page->assertSet('operationId', $op->id)->assertSee('Apache kuruluyor');
        Queue::assertPushed(RunComponentOperation::class);

        // 第二个操作要等第一个完成。
        $this->assertSame('Another installation is running. Try again when it finishes.', app(Components::class)->start('memcached', 'install', null));
        // 关闭进度后，页面会说明按钮在等待什么。
        $page->call('closeOperation')
            ->assertSee('Apache is being installed. Started 0 seconds ago. No other install, update or removal can start until it finishes.')
            ->assertSeeHtml('wire:click="show('.$op->id.')"');

        (new RunComponentOperation($op))->handle($this->agent, app(Components::class));
        $this->assertSame([['id' => 'apache', 'run' => $op->run]], $this->agent->called('component.install'));
        $this->assertSame('succeeded', $op->fresh()->status);

        $chunk = $page->instance()->readRun($op->run, 0);
        $this->assertTrue($chunk['done']);
        $this->assertSame('succeeded', $chunk['status']);
        $this->assertStringContainsString('▸ 正在安装软件包', $chunk['data']);
        $this->assertSame([['run' => $op->run, 'offset' => 0]], $this->agent->called('component.run.read'));
        // 另一次运行不能通过本页面读取。
        $this->assertNull($page->instance()->readRun('cnosuchrun', 0));
    }

    public function test_shows_the_version_an_install_would_bring(): void
    {
        $this->components['apache'] += ['candidate' => '2.4.58-1ubuntu8.8', 'candidate_from' => 'archive.ubuntu.com/ubuntu'];
        $this->components['php8.5'] = ['id' => 'php8.5', 'installed' => false, 'running' => false, 'candidate' => '8.5.0-1+ubuntu24.04.1+deb.sury.org+1', 'candidate_from' => 'ppa.launchpadcontent.net/ondrej/php/ubuntu'];

        Livewire::test(ComponentIndex::class)
            ->assertSee('2.4.58-1ubuntu8.8')
            ->assertSee('kurulacak · Ubuntu deposu')
            ->call('ask', 'apache', 'install')
            ->assertSee('Version to install')
            ->assertSee('Ubuntu archive');

        // Node.js 由更新检查来查询；在那之前它是未知的。
        $this->components['node22'] = ['id' => 'node22', 'installed' => false, 'running' => false];
        Livewire::test(ComponentIndex::class)->set('tab', 'other')
            ->call('ask', 'node22', 'install')
            ->assertSee('Not known yet; "Check for updates" finds out.')
            ->assertSee('nodejs.org');

        $this->assertSame(['version' => '8.5.0-1', 'source' => 'packages.sury.org', 'choices' => []], app(Components::class)->candidate('php8.5'));
        $this->assertNull(app(Components::class)->candidate('nginx'));
        $this->assertSame('mirror.example.net', Components::source('nginx', 'mirror.example.net/ubuntu'));
    }

    public function test_database_servers_install_in_a_version_cpx_offers(): void
    {
        $this->components['mysql'] = ['id' => 'mysql', 'installed' => false, 'running' => false, 'candidate' => '9.7.0-1ubuntu24.04', 'candidate_from' => 'repo.mysql.com/apt/ubuntu', 'choices' => [
            ['major' => '9.7', 'default' => true, 'version' => '9.7.0-1ubuntu24.04', 'from' => 'repo.mysql.com/apt/ubuntu'],
            ['major' => '8.4', 'version' => '8.4.7-1ubuntu24.04', 'from' => 'repo.mysql.com/apt/ubuntu'],
        ]];
        $this->components['mariadb'] += ['choices' => [['major' => '12.3', 'default' => true], ['major' => '11.8']]];
        $this->components['postgresql'] += ['candidate' => '18.1-1.pgdg24.04+2', 'candidate_from' => 'apt.postgresql.org/pub/repos/apt', 'choices' => [
            ['major' => '18', 'default' => true, 'version' => '18.1-1.pgdg24.04+2', 'from' => 'apt.postgresql.org/pub/repos/apt'],
        ]];

        $page = Livewire::test(ComponentIndex::class)->set('tab', 'databases')
            ->assertSee('9.7.0-1ubuntu24.04')
            ->assertSee('kurulacak · MySQL deposu (repo.mysql.com)')
            ->assertSee('8.4 can be chosen when installing')
            // 检查之前，MariaDB 的软件包版本未知。
            ->assertSee('12.3 · 11.8')
            ->assertSee('18.1-1.pgdg24.04')
            ->call('ask', 'mysql', 'install')
            ->assertSee('MySQL kurulsun mu?')
            ->assertSee('MySQL 9.7 LTS')
            ->assertSee('MySQL 8.4 LTS')
            ->assertSee('8.4.7-1ubuntu24.04')
            ->assertSet('installVersion', '9.7')
            ->set('installVersion', '8.4')
            ->call('confirm');
        $op = ComponentOperation::sole();
        $this->assertSame(['mysql', 'install', '8.4'], [$op->component, $op->action, $op->detail]);
        $page->assertSee('MySQL 8.4 LTS kuruluyor');
        (new RunComponentOperation($op))->handle($this->agent, app(Components::class));
        $this->assertSame('8.4', $this->agent->called('component.install')[0]['version']);
        $op->delete();

        // Cpx 不提供的版本会被拒绝。
        $this->assertSame('This version of MySQL is not offered.', app(Components::class)->start('mysql', 'install', null, '8.0'));

        Livewire::test(ComponentIndex::class)->set('tab', 'databases')
            ->call('ask', 'mariadb', 'install')
            ->assertSee('Package version not known yet; "Check for updates" finds out.')
            ->assertSee('MariaDB archive (dlm.mariadb.com)');
    }

    public function test_database_server_upgrades_to_the_offered_major_version(): void
    {
        $this->components['postgresql'] = ['id' => 'postgresql', 'installed' => true, 'version' => '16.10-0ubuntu0.24.04.1', 'running' => true, 'units' => ['postgresql@16-main'], 'upgrade' => ['from' => '16', 'to' => '18']];
        $this->agent->answers['db.status'] = ['servers' => ['mysql' => ['installed' => true, 'product' => 'mysql', 'running' => true], 'postgresql' => ['installed' => true, 'product' => 'postgresql', 'running' => true]], 'manager' => ['configured' => true]];
        Database::factory()->create(['server' => DatabaseServers::POSTGRESQL, 'name' => 'coffee_app']);

        $page = Livewire::test(ComponentIndex::class)->set('tab', 'databases')
            ->assertSee('Can be upgraded to PostgreSQL 18')
            ->assertSee('Upgrade version')
            ->call('ask', 'postgresql', 'upgrade')
            ->assertSee('Upgrade to PostgreSQL 18?')
            ->assertSee('1 databases will be backed up and checked')
            ->assertSee('The old cluster is kept, stopped, for 7 days');
        // 只接受 Agent 提供的版本。
        $this->assertSame('An upgrade of PostgreSQL to this version is not offered.', app(Components::class)->start('postgresql', 'upgrade', null, '17'));
        $this->assertSame('This component cannot be managed here.', app(Components::class)->start('nginx', 'upgrade', null, '18'));

        $page->call('confirm');
        $op = ComponentOperation::sole();
        $this->assertSame(['postgresql', 'upgrade', '18'], [$op->component, $op->action, $op->detail]);
        $page->assertSee('Upgrading to PostgreSQL 18.');
        // 耗时较长：它在备份 worker 上运行，绝不与备份同时进行。
        Queue::assertPushed(RunComponentOperation::class, fn ($job) => $job->connection === 'backups' && $job->queue === 'backups' && $job->timeout === 43400);
        $this->assertStringContainsString('Upgrading to PostgreSQL 18.', app(Components::class)->blocker()['text']);

        (new RunComponentOperation($op))->handle($this->agent, app(Components::class));
        $this->assertSame([['id' => 'postgresql', 'run' => $op->run, 'port' => 8443, 'version' => '18']], $this->agent->called('component.upgrade'));
        $this->assertSame('succeeded', $op->fresh()->status);
        $op->delete();

        // 之后会保留旧版本；它会在其他任何操作之前被清理。
        $this->components['postgresql'] = ['id' => 'postgresql', 'installed' => true, 'version' => '18.1-1.pgdg24.04+2', 'running' => true, 'units' => ['postgresql@18-main'],
            'kept' => ['product' => 'postgresql', 'from' => '16', 'to' => '18', 'old' => '16/main', 'dump' => '/var/lib/cpx/backups/databases/upgrade-postgresql-16-to-18-20261028-120000', 'upgraded' => '2026-10-28T12:00:00Z', 'until' => '2026-11-04T12:00:00Z']];
        $page = Livewire::test(ComponentIndex::class)->set('tab', 'databases')
            ->assertSee('PostgreSQL kept until 16 04.11.2026')
            ->assertDontSee('Upgrade version')
            ->assertSee('PostgreSQL 16 left by the upgrade must be removed first.')
            ->call('ask', 'postgresql', 'remove-old')
            ->assertSee('PostgreSQL 16 silinsin mi?')
            ->assertSee("The panel's own PostgreSQL");
        $page->call('confirm');
        $op = ComponentOperation::sole();
        $this->assertSame(['postgresql', 'remove-old', '16'], [$op->component, $op->action, $op->detail]);
        Queue::assertPushed(RunComponentOperation::class, fn ($job) => $job->operation->is($op) && $job->connection === null);
        (new RunComponentOperation($op))->handle($this->agent, app(Components::class));
        $this->assertSame([['id' => 'postgresql', 'run' => $op->run, 'port' => 8443]], $this->agent->called('component.remove-old'));
    }

    public function test_upgrade_waits_for_backups_and_a_running_server(): void
    {
        $this->components['mysql'] += ['upgrade' => ['from' => '8.4', 'to' => '9.7']];
        $components = fn () => app()->make(Components::class);

        $this->components['mysql']['running'] = false;
        $this->assertSame('MySQL is not running. Start it on the Services page first; only a running server is upgraded.', $components()->start('mysql', 'upgrade', null, '9.7'));
        $this->components['mysql']['running'] = true;

        Backup::create(['key' => 'b1', 'scope' => 'server', 'type' => 'full', 'trigger' => 'manual', 'status' => 'running', 'run' => 'bk-1']);
        $this->assertSame('A backup or restore is running. Try again when it has finished.', $components()->start('mysql', 'upgrade', null, '9.7'));
        Backup::query()->delete();

        // 失败的步骤会把旧版本放回；页面会说明这一点。
        $this->agent->answers['component.upgrade'] = AgentException::rpcError('component.upgrade', -32000, 'verify: acme.orders has 9 rows, the dump had 10');
        $op = $components()->start('mysql', 'upgrade', null, '9.7');
        $this->assertInstanceOf(ComponentOperation::class, $op);
        (new RunComponentOperation($op))->handle($this->agent, app(Components::class));
        $this->assertSame(['failed', 'verify: acme.orders has 9 rows, the dump had 10'], [$op->fresh()->status, $op->fresh()->error]);
    }

    public function test_customers_see_the_upgrade_on_their_database_pages(): void
    {
        $this->agent->answers['db.status'] = ['servers' => ['mysql' => ['installed' => true, 'product' => 'mysql', 'upgrading' => true, 'error' => 'the database server is being upgraded']], 'manager' => ['configured' => true]];
        $this->actingAs(Customer::factory()->withLogin()->create(['username' => 'clinic'])->user);

        $this->get(route('databases.index'))->assertOk()
            ->assertSee('MySQL under maintenance: upgrading to a new version')
            ->assertSee('When the upgrade is done everything opens again by itself')
            ->assertDontSee('The database server is not running');

        // 期间 Agent 拒绝的内容会如实显示。
        $e = AgentException::rpcError('db.create', AgentException::DATABASE_UPGRADING, 'the database server is being upgraded to a new major version; try again when it has finished');
        $this->assertSame('The database server is being upgraded to a new version; try again when it has finished.', $e->reason);
    }

    public function test_database_setup_card_offers_the_versions(): void
    {
        $this->components['mysql'] = ['id' => 'mysql', 'installed' => false, 'running' => false, 'choices' => [
            ['major' => '9.7', 'default' => true, 'version' => '9.7.0-1ubuntu24.04', 'from' => 'repo.mysql.com/apt/ubuntu'],
            ['major' => '8.4', 'version' => '8.4.7-1ubuntu24.04', 'from' => 'repo.mysql.com/apt/ubuntu'],
        ]];
        $this->components['postgresql'] += ['choices' => [['major' => '18', 'default' => true, 'version' => '18.1-1.pgdg24.04+2', 'from' => 'apt.postgresql.org/pub/repos/apt']]];
        $this->agent->answers['db.status'] = ['servers' => ['mysql' => ['installed' => false], 'postgresql' => ['installed' => false]], 'manager' => ['configured' => false]];
        $this->actingAs(User::factory()->create(['is_admin' => true]));

        $this->get(route('databases.index'))->assertOk()
            ->assertSee('Install the database server')
            ->assertSee('MySQL 9.7 LTS · 9.7.0-1ubuntu24.04 · MySQL deposu (repo.mysql.com)')
            ->assertSee('MySQL 8.4 LTS · 8.4.7-1ubuntu24.04')
            ->assertSee('Version to install: PostgreSQL 18 · 18.1-1.pgdg24.04 · apt.postgresql.org');

        Livewire::test(DatabaseIndex::class)
            ->set('setupVersions.mysql', '8.0')
            ->call('setupServer')
            ->assertHasErrors('setupVersions');
        Livewire::test(DatabaseIndex::class)
            ->set('setupVersions.mysql', '8.4')
            ->set('setupPostgres', true)
            ->call('setupServer');
        Queue::assertPushed(SetupDatabaseServers::class, fn ($job) => $job->products === ['mysql', 'postgresql'] && $job->versions === ['mysql' => '8.4']);

        $this->agent->answers['db.server.install'] = ['installed' => true];
        $this->agent->answers['db.manager.setup'] = ['configured' => true];
        (new SetupDatabaseServers(['mysql', 'postgresql'], ['mysql' => '8.4']))->handle($this->agent, app(DatabaseServers::class));
        $this->assertSame([['product' => 'mysql', 'version' => '8.4'], ['product' => 'postgresql']], $this->agent->called('db.server.install'));
    }

    public function test_failed_install_reports_the_rollback(): void
    {
        $this->agent->answers['component.install'] = AgentException::rpcError('component.install', -32000, 'apache2ctl configtest: Syntax error');
        $op = app(Components::class)->start('apache', 'install', null);
        (new RunComponentOperation($op))->handle($this->agent, app(Components::class));

        $op->refresh();
        $this->assertSame('failed', $op->status);
        $this->assertSame('apache2ctl configtest: Syntax error', $op->error);
        $chunk = Livewire::test(ComponentIndex::class)->instance()->readRun($op->run, 0);
        $this->assertSame('apache2ctl configtest: Syntax error', $chunk['error']);
        $this->assertTrue($chunk['done']);
    }

    public function test_operation_whose_worker_died_is_closed_from_its_run_log(): void
    {
        // 安装在服务器上已完成，但正是这次安装的
        // 软件包升级重启了等待它的 worker。
        $this->components['postgresql'] = ['id' => 'postgresql', 'installed' => true, 'version' => '18.1', 'running' => true, 'units' => ['postgresql@18-main']];
        $this->agent->answers['db.status'] = ['servers' => ['mysql' => ['installed' => true, 'product' => 'mysql', 'running' => true], 'postgresql' => ['installed' => true, 'product' => 'postgresql', 'running' => true]], 'manager' => ['configured' => true]];
        $this->agent->answers['component.run.read'] = ['data' => "▸ Installing and configuring PostgreSQL\n▸ Preparing web admin (phpMyAdmin, Adminer)\n✓ Installed\n", 'offset' => 90, 'size' => 90, 'done' => true];
        $op = ComponentOperation::create(['component' => 'postgresql', 'action' => 'install', 'run' => 'cstuckpostgres', 'status' => 'running']);
        $this->travel(5)->minutes();

        $this->assertInstanceOf(ComponentOperation::class, app(Components::class)->start('memcached', 'install', null));
        $op->refresh();
        $this->assertSame(['succeeded', null], [$op->status, $op->error]);
        $this->assertNotNull($op->finished_at);
        $this->assertSame('ready', Setting::get('databases.setup')['state']);
        $this->assertSame([['run' => 'cstuckpostgres', 'offset' => 0]], $this->agent->called('component.run.read'));
    }

    public function test_operation_is_closed_only_once_the_agent_is_done_with_it(): void
    {
        $this->agent->answers['component.run.read'] = ['data' => "▸ 正在安装软件包：apache2\n", 'offset' => 30, 'size' => 30, 'done' => false];
        $running = ComponentOperation::create(['component' => 'apache', 'action' => 'install', 'run' => 'capache', 'status' => 'running']);
        $queued = ComponentOperation::create(['component' => 'memcached', 'action' => 'install', 'run' => 'cmemcached']);

        // 刚刚开始：任务即将调用 Agent。
        app(Components::class)->statuses();
        $this->assertSame('running', $running->fresh()->status);

        // Agent 仍在处理它。
        $this->travel(10)->minutes();
        $this->components['apache']['busy'] = 'install';
        app(Components::class)->statuses();
        $this->assertSame('running', $running->fresh()->status);
        $this->assertSame([], $this->agent->called('component.run.read'));

        // Agent 未完成日志就停止了；排队的任务
        // 从未开始。
        unset($this->components['apache']['busy']);
        $this->travel(1)->hours();
        app(Components::class)->statuses();
        $this->assertSame(['failed', 'The operation was interrupted.'], [$running->fresh()->status, $running->fresh()->error]);
        $this->assertSame('failed', $queued->fresh()->status);
    }

    public function test_job_that_dies_after_the_agent_finished_records_the_outcome(): void
    {
        $op = app(Components::class)->start('apache', 'install', null);
        $op->update(['status' => 'running']);
        (new RunComponentOperation($op))->failed(new \RuntimeException('has been attempted too many times.'));
        $this->assertSame('succeeded', $op->fresh()->status);

        $op = ComponentOperation::create(['component' => 'redis', 'action' => 'update', 'run' => 'credis', 'status' => 'running']);
        $this->agent->answers['component.run.read'] = ['data' => "▸ Installing the new version\n✗ apt-get install failed: exit status 100\n", 'offset' => 60, 'size' => 60, 'done' => true];
        (new RunComponentOperation($op))->failed(new \RuntimeException('has been attempted too many times.'));
        $this->assertSame(['failed', 'apt-get install failed: exit status 100'], [$op->fresh()->status, $op->fresh()->error]);
    }

    public function test_component_in_use_cannot_be_removed(): void
    {
        $this->components['apache'] = ['id' => 'apache', 'installed' => true, 'version' => '2.4.58', 'running' => true, 'units' => ['apache2']];
        $this->site(['web_server' => 'apache']);

        Livewire::test(ComponentIndex::class)
            ->assertSee('In use: coffeeshop.com. First move these sites to Nginx + PHP-FPM on the PHP & Web Server page.')
            ->call('ask', 'apache', 'remove')
            ->call('confirm')
            ->assertSet('refused', 'In use: coffeeshop.com. First move these sites to Nginx + PHP-FPM on the PHP & Web Server page.');
        $this->assertSame(0, ComponentOperation::count());

        // PHP 版本：站点以及 Agent 报告的内容。
        $this->assertStringStartsWith('In use: coffeeshop.com, webmail (Roundcube).', app(Components::class)->removalRefusal('php8.4'));
        $this->assertNull(app(Components::class)->removalRefusal('php8.3'));
        $this->assertSame('Required. Cpx uses Nginx for all sites.', app(Components::class)->removalRefusal('nginx'));

        // 数据库服务器：它们的数据库。
        Setting::put('databases.products', ['mysql' => 'mysql']);
        Database::factory()->create(['server' => 'mysql', 'name' => 'coffee_wp']);
        $this->assertStringStartsWith('In use: coffee_wp. First delete the databases', app(Components::class)->removalRefusal('mysql'));

        // 未使用的那一个会被移除。
        $this->assertInstanceOf(ComponentOperation::class, app(Components::class)->start('php8.3', 'remove', null));
    }

    public function test_database_server_install_sets_up_the_web_manager_port(): void
    {
        $this->components['mysql']['installed'] = false;
        Setting::put('databases.manager_port', 8444);
        $op = app(Components::class)->start('postgresql', 'install', null);
        $this->agent->answers['db.status'] = ['servers' => ['mysql' => ['installed' => false], 'postgresql' => ['installed' => true, 'product' => 'postgresql', 'running' => true]], 'manager' => ['configured' => true]];

        (new RunComponentOperation($op))->handle($this->agent, app(Components::class));

        $this->assertSame([['id' => 'postgresql', 'run' => $op->run, 'port' => 8444]], $this->agent->called('component.install'));
        $this->assertSame(['postgresql' => 'postgresql'], Setting::get('databases.products'));
        $this->assertSame('ready', Setting::get('databases.setup')['state']);
    }

    public function test_webmail_switches_between_roundcube_and_snappymail(): void
    {
        $mail = app(MailSettings::class);
        Setting::put('mail.hostname', 'mail.example.net');
        $mail->saveServer(['state' => 'ready', 'setup_at' => now()->toIso8601String(), 'webmail_url' => 'https://mail.example.net/', 'webmail_app' => 'roundcube']);

        $page = Livewire::test(ComponentIndex::class)->set('tab', 'other')
            ->call('ask', 'snappymail', 'install')
            ->assertSee('Roundcube is turned off. Contacts and settings are not carried over')
            ->call('confirm')
            ->assertDispatched('toast', fn ($name, $p) => $p['message'] === 'Turning on SnappyMail.');
        $this->assertTrue($mail->webmail());
        $this->assertSame('snappymail', $mail->webmailApp());
        Queue::assertPushed(SetupMailServer::class, 1);
        // 在服务器配置期间，会安装 SnappyMail 并移除 Roundcube。
        $rows = collect(app(Components::class)->rows('other'))->flatten(1)->keyBy('id');
        $this->assertSame('install', $rows['snappymail']['busy']);
        $this->assertSame('remove', $rows['roundcube']['busy']);

        // 配置完成：SnappyMail 提供服务；更新的 Agent 会带来更新的版本。
        Queue::fake();
        $mail->saveServer(['state' => 'ready', 'webmail_app' => 'snappymail', 'webmail_version' => '2.38.2']);
        $this->agent->answers['mail.status'] = ['webmail_app' => 'snappymail', 'webmail_version' => '2.38.2', 'webmail_latest' => '2.39.0'];
        $page->call('check');
        $rows = collect(app(Components::class)->rows('other'))->flatten(1)->keyBy('id');
        $this->assertTrue($rows['snappymail']['installed']);
        $this->assertFalse($rows['roundcube']['installed']);
        $this->assertSame('2.39.0', $rows['snappymail']['latest']);
        Livewire::test(ComponentIndex::class)->set('tab', 'other')
            ->assertSee('2.38.2')
            ->call('ask', 'snappymail', 'update')
            ->assertSee('Cpx Agent downloads SnappyMail 2.39.0 from GitHub')
            ->call('confirm');
        $this->assertSame('snappymail', $mail->webmailApp());
        Queue::assertPushed(SetupMailServer::class, 1);

        // Roundcube 在未提供服务时无法“移除”；移除 SnappyMail
        // 会关闭 Webmail。
        Queue::fake();
        $mail->saveServer(['state' => 'ready']);
        Livewire::test(ComponentIndex::class)->call('ask', 'roundcube', 'remove')->call('confirm');
        Queue::assertNotPushed(SetupMailServer::class);
        Livewire::test(ComponentIndex::class)->call('ask', 'snappymail', 'remove')->call('confirm');
        $this->assertFalse($mail->webmail());
        Queue::assertPushed(SetupMailServer::class, 1);
    }

    public function test_checks_for_updates_and_configures_modsecurity(): void
    {
        Livewire::test(ComponentIndex::class)
            ->call('check')
            ->assertDispatched('toast')
            ->set('tab', 'other')
            ->call('openSettings')
            ->assertSet('modsecMode', 'detect')
            ->set('modsecMode', 'block')
            ->set('modsecParanoia', 2)
            ->call('saveSettings')
            ->assertDispatched('toast', fn ($name, $p) => ($p['undo']['args'] ?? null) === ['detect', 1]);

        $this->assertSame(1, count($this->agent->called('component.check')));
        $this->assertSame([['id' => 'modsecurity', 'settings' => ['modsecurity_mode' => 'block', 'modsecurity_paranoia' => 2]]], $this->agent->called('component.configure'));
    }

    public function test_default_stack_for_new_sites(): void
    {
        Livewire::test(ComponentIndex::class)
            ->set('defaultStack', 'apache')
            ->call('saveDefault')
            ->assertHasErrors('defaultStack');

        $this->components['apache'] = ['id' => 'apache', 'installed' => true, 'version' => '2.4.58', 'running' => true];
        Livewire::test(ComponentIndex::class)
            ->set('defaultStack', 'apache')
            ->call('saveDefault')
            ->assertHasNoErrors()
            ->assertDispatched('toast', fn ($name, $p) => $p['message'] === 'New sites will open with Nginx + Apache + PHP-FPM.');

        Livewire::test(SiteIndex::class)
            ->call('openCreate')
            ->set('domain', 'coffeeshop.com')
            ->call('create');
        $site = Site::sole();
        $this->assertSame('apache', $site->web_server);
        $this->assertSame('apache', $site->agentSpec()['web_server']);
        Queue::assertPushed(ProvisionSite::class);
    }

    public function test_site_switches_php_version_and_web_server(): void
    {
        $site = $this->site();
        $this->assertArrayNotHasKey('web_server', $site->agentSpec());

        // Apache 安装后才会提供。
        $this->get('/sites/'.$site->id.'/php')->assertOk()->assertSee('PHP & Web Server')->assertSee('Apache is not installed on the server.');
        Livewire::test(SitePhp::class, ['site' => $site->id])
            ->set('webServer', 'apache')
            ->call('save')
            ->assertHasErrors('webServer');

        $this->components['apache'] = ['id' => 'apache', 'installed' => true, 'version' => '2.4.58', 'running' => true];
        Livewire::test(SitePhp::class, ['site' => $site->id])
            ->assertSet('versions', ['8.4', '8.3'])
            ->set('phpVersion', '8.3')
            ->set('webServer', 'apache')
            ->call('save')
            ->assertHasNoErrors()
            ->assertDispatched('toast', fn ($name, $p) => $p['undo']['method'] === 'undo' && $p['undo']['args'] === ['8.4', 'nginx', []])
            ->call('undo', '8.4', 'nginx', []);

        $applied = $this->agent->called('site.apply');
        $this->assertSame(['8.3', 'apache'], [$applied[0]['php_version'], $applied[0]['web_server']]);
        $this->assertSame('8.4', $applied[1]['php_version']);
        $this->assertArrayNotHasKey('web_server', $applied[1]);
        $this->assertSame(['8.4', 'nginx'], [$site->fresh()->php_version, $site->fresh()->web_server]);

        // 服务器拒绝的更改会让站点保持原状。
        $this->agent->answers['site.apply'] = AgentException::rpcError('site.apply', -32000, 'apache2ctl configtest failed');
        Livewire::test(SitePhp::class, ['site' => $site->id])
            ->set('webServer', 'apache')
            ->call('save')
            ->assertSet('webServer', 'nginx')
            ->assertSee('The change could not be applied; the site is running with its previous settings: apache2ctl configtest failed');
        $this->assertSame('nginx', $site->fresh()->web_server);
    }

    public function test_php_change_follows_the_laravel_application(): void
    {
        $site = $this->site();
        LaravelApp::factory()->for($site)->create(['php_requirement' => '^8.4']);

        Livewire::test(SitePhp::class, ['site' => $site->id])
            ->set('phpVersion', '8.3')
            ->call('save')
            ->assertHasErrors('phpVersion');
        $this->assertSame([], $this->agent->called('site.apply'));

        LaravelApp::query()->update(['php_requirement' => '^8.3']);
        Livewire::test(SitePhp::class, ['site' => $site->id])->set('phpVersion', '8.3')->call('save')->assertHasNoErrors();
        // Worker 和调度器使用新的 PHP 运行。
        $this->assertSame('8.3', $this->agent->called('laravel.queue.apply')[0]['php_version']);
    }

    public function test_customer_gets_the_package_php_versions(): void
    {
        $customer = Customer::factory()->withLogin()->create(['username' => 'coffee']);
        $customer->package->update(['php_versions' => ['8.4']]);
        $site = Site::factory()->for(app(Customers::class)->account($customer))->create(['php_version' => '8.4', 'status' => 'active']);
        $other = Site::factory()->create();
        $this->actingAs($customer->user);

        Livewire::test(SitePhp::class, ['site' => $site->id])
            ->assertSet('versions', ['8.4'])
            ->set('phpVersion', '8.3')
            ->call('save')
            ->assertHasErrors('phpVersion');
        $this->get('/sites/'.$other->id.'/php')->assertNotFound();
        $this->get('/sites/'.$site->id)->assertOk()->assertSee('/sites/'.$site->id.'/php');
    }

    public function test_laravel_application_gets_its_own_redis(): void
    {
        $site = $this->site();
        $app = LaravelApp::factory()->for($site)->create();
        LaravelProcess::create(['laravel_app_id' => $app->id, 'kind' => 'octane', 'name' => 'Octane', 'port' => 20000, 'enabled' => true]);
        app(Components::class)->statuses();
        $this->agent->answers['laravel.env.get'] = fn () => ['env' => end($this->agent->answers['_env']) ?: "APP_NAME=咖啡工坊\nCACHE_STORE=database\n", 'example' => null];
        $this->agent->answers['_env'] = [];
        $this->agent->answers['laravel.env.set'] = function ($p) {
            $this->agent->answers['_env'][] = $p['content'];

            return ['cached' => true];
        };

        Livewire::withoutLazyLoading()->test(Environment::class, ['appId' => $app->id])
            ->assertSee('Connect Redis')
            ->call('connectRedis')
            ->assertDispatched('toast', fn ($name, $p) => ($p['undo']['method'] ?? null) === 'undoConnectRedis');

        $app->refresh();
        $this->assertSame(20001, $app->redis_port);
        $applied = $this->agent->called('redis.apply')[0];
        $this->assertSame(['coffeeshop.com', 'coffee', 20001], [$applied['domain'], $applied['user'], $applied['port']]);
        $this->assertSame($app->redis_password, $applied['password']);
        $env = $this->agent->called('laravel.env.set')[0]['content'];
        $this->assertStringContainsString("CACHE_STORE=redis\n", $env);
        $this->assertStringContainsString("QUEUE_CONNECTION=redis\n", $env);
        $this->assertStringContainsString("REDIS_PORT=20001\n", $env);
        $this->assertStringContainsString('REDIS_PASSWORD='.$app->redis_password."\n", $env);
        // 下一个进程会使用另一个端口。
        $this->assertSame(20002, LaravelProcess::freePort());

        Livewire::withoutLazyLoading()->test(Environment::class, ['appId' => $app->id])
            ->assertSee('127.0.0.1:20001')
            ->call('undoConnectRedis');
        $this->assertNull($app->fresh()->redis_port);
        $this->assertSame([['domain' => 'coffeeshop.com']], $this->agent->called('redis.remove'));
        $this->assertStringContainsString("CACHE_STORE=database\n", $this->agent->called('laravel.env.set')[1]['content']);
    }

    public function test_redis_goes_with_the_application_and_the_site(): void
    {
        $site = $this->site();
        $app = LaravelApp::factory()->for($site)->create(['redis_port' => 20005, 'redis_password' => str_repeat('a', 40)]);

        (new RemoveLaravelApp($app))->handle($this->agent);
        $this->assertSame([['domain' => 'coffeeshop.com']], $this->agent->called('redis.remove'));

        $other = Site::factory()->create(['domain' => 'blueclinic.com']);
        LaravelApp::factory()->for($other)->create(['redis_port' => 20006, 'redis_password' => str_repeat('b', 40)]);
        $this->agent->answers['site.delete'] = ['user_removed' => false];
        (new DeleteSite($other))->handle($this->agent, app(Zones::class));
        $this->assertSame('blueclinic.com', $this->agent->called('redis.remove')[1]['domain']);
        // 在站点的账户可以被删除之前。
        $methods = $this->agent->methods();
        $this->assertLessThan(array_search('site.delete', $methods, true), array_keys($methods, 'redis.remove', true)[1]);
    }
}
