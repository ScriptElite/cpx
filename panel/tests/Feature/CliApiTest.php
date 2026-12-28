<?php

namespace Tests\Feature;

use App\Enums\DeploymentStatus;
use App\Livewire\Account\AccountSecurity;
use App\Livewire\Account\CliApprove;
use App\Livewire\Laravel\Sections\Access;
use App\Livewire\Settings\ApiKeyIndex;
use App\Models\ApiKey;
use App\Models\CliLogin;
use App\Models\Customer;
use App\Models\LaravelApiToken;
use App\Models\LaravelApp;
use App\Models\LaravelDeployment;
use App\Models\Mailbox;
use App\Models\MailDomain;
use App\Models\Setting;
use App\Models\Site;
use App\Models\SystemUser;
use App\Models\User;
use App\Services\Agent\AgentClient;
use App\Services\Cli\CliLogins;
use App\Services\Customers\Customers;
use App\Services\Databases\DatabaseServers;
use App\Services\Mail\MailSettings;
use App\Services\Settings\ApiKeys;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\Support\FakeAgent;
use Tests\TestCase;

/**
 * cpx 命令行：通过浏览器登录，其密钥
 * 以使用者本人的角色行事，以及它使用的
 * /api/v1 中用于托管和 Laravel 应用的部分。
 */
class CliApiTest extends TestCase
{
    use RefreshDatabase;

    private FakeAgent $agent;

    private User $admin;

    private Customer $customer;

    private Site $mine;

    private Site $theirs;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->agent = new FakeAgent([
            'php.versions' => ['8.4', '8.3'],
            'system.addresses' => ['ipv4' => ['203.0.113.10'], 'ipv6' => []],
            'mail.status' => ['installed' => true, 'configured' => true, 'running' => true, 'services' => []],
            'dns.status' => ['installed' => true, 'running' => true],
            'laravel.status' => ['exists' => true, 'processes' => [], 'workers' => [], 'releases' => [['name' => '1'], ['name' => '2']], 'info' => ['packages' => []]],
            'laravel.probe' => fn (array $p) => match ($p['kind']) {
                'queues' => ['sizes' => [['connection' => '', 'queue' => 'default', 'size' => 4]], 'failed' => 1],
                'failed' => [['id' => 'a1', 'connection' => 'database', 'queue' => 'default', 'job' => 'App\\Jobs\\SendInvoice', 'error' => 'boom', 'failed_at' => '2026-10-20 08:00:00']],
                default => [],
            },
            'laravel.env.get' => ['env' => "APP_NAME=Cargo\nAPP_DEBUG=false\n", 'example' => "APP_NAME=\nAPP_KEY=\n"],
            'laravel.env.set' => ['cached' => true, 'output' => '', 'restarted' => true],
            'laravel.logs' => ['files' => [['name' => 'laravel.log', 'size' => 120]], 'file' => 'laravel.log', 'truncated' => false,
                'content' => "[2026-10-20 08:00:00] production.ERROR: Payment failed\n[2026-10-20 08:01:00] production.INFO: Done\n"],
            'laravel.maintenance' => ['exit_code' => 0, 'ms' => 120],
            'laravel.run' => ['exit_code' => 0, 'output' => ''],
            'service.list' => ['services' => [
                ['unit' => 'nginx', 'name' => 'Nginx', 'group' => 'hosting', 'state' => 'active', 'sub_state' => 'running', 'enabled' => 'enabled'],
                ['unit' => 'ssh', 'name' => 'SSH', 'group' => 'system', 'state' => 'active', 'sub_state' => 'running', 'enabled' => 'enabled', 'protected' => 'SSH durdurulamaz.'],
            ]],
        ]);
        $this->app->instance(AgentClient::class, $this->agent);
        Setting::put('mail.hostname', 'mail.example.net');
        app(MailSettings::class)->saveServer(['state' => 'ready', 'setup_at' => now()->toIso8601String(), 'webmail_url' => 'https://mail.example.net/', 'certificate' => '']);

        $this->admin = User::factory()->create(['name' => '李明', 'role' => 'full']);
        $this->customer = Customer::factory()->withLogin()->create(['company' => '咖啡工坊', 'username' => 'coffee']);
        $this->mine = Site::factory()->for(app(Customers::class)->account($this->customer))->create(['domain' => 'coffeeshop.com']);
        $other = Customer::factory()->withLogin()->create(['username' => 'clinic']);
        $this->theirs = Site::factory()->for(app(Customers::class)->account($other))->create(['domain' => 'blueclinic.com']);
    }

    private function cliKey(User $user, string $scope = 'write'): string
    {
        return app(ApiKeys::class)->create($user, 'Command line: laptop', $scope, [], now()->addYear(), ApiKey::CLI, 'laptop')[1];
    }

    /**
     * @return array<string, string>
     */
    private function bearer(string $plain, string $lang = 'zh'): array
    {
        return ['Authorization' => 'Bearer '.$plain, 'Accept' => 'application/json', 'Accept-Language' => $lang];
    }

    private function laravelApp(string $domain = 'api.fastcargo.com'): LaravelApp
    {
        $site = Site::factory()->for(SystemUser::factory()->state(['name' => 'fastcargo']))->create(['domain' => $domain, 'web_root' => 'laravel/current/public']);

        return LaravelApp::factory()->for($site)->create();
    }

    public function test_signing_in_through_the_browser_gives_the_key_once(): void
    {
        $start = $this->postJson('/api/v1/cli/login', ['client' => 'jane-mbp'])->assertCreated();
        $code = $start->json('code');
        $this->assertMatchesRegularExpression('/^[A-HJ-NP-Z2-9]{4}-[A-HJ-NP-Z2-9]{4}$/', $code);
        $this->assertStringContainsString('/cli/approve?code='.$code, $start->json('url'));
        $device = $start->json('device');

        $this->postJson('/api/v1/cli/login/token', ['device' => $device])->assertStatus(202)->assertJsonPath('status', 'pending');
        $this->postJson('/api/v1/cli/login/token', ['device' => 'wrong'])->assertStatus(410);

        $this->actingAs($this->admin);
        $this->get('/cli/approve?code='.$code)->assertOk()->assertSee('jane-mbp')->assertSee($code);
        Livewire::test(CliApprove::class)
            ->set('typed', strtolower(str_replace('-', '', $code)))
            ->call('lookup')
            ->assertSet('code', $code)
            ->set('scope', 'write')
            ->call('approve')
            ->assertSet('done', 'approved');

        $got = $this->postJson('/api/v1/cli/login/token', ['device' => $device])->assertOk()
            ->assertJsonPath('status', 'approved')
            ->assertJsonPath('email', $this->admin->email);
        $key = ApiKey::sole();
        $this->assertSame(ApiKey::CLI, $key->kind);
        $this->assertSame('jane-mbp', $key->client);
        $this->assertSame(hash('sha256', $got->json('key')), $key->token_hash);
        $this->assertTrue($key->expires_at->between(now()->addDays(364), now()->addDays(366)));
        $this->assertNull(CliLogin::sole()->secret);

        // 仅一次。
        $this->postJson('/api/v1/cli/login/token', ['device' => $device])->assertStatus(410);

        $this->getJson('/api/v1/me', $this->bearer($got->json('key')))->assertOk()
            ->assertJsonPath('data.kind', 'key')
            ->assertJsonPath('data.account', 'admin')
            ->assertJsonPath('data.key.kind', 'cli')
            ->assertJsonPath('data.key.scope', 'write');
    }

    public function test_a_sign_in_can_be_refused_and_expires(): void
    {
        [$login, $device] = app(CliLogins::class)->start('bilinmeyen', '198.51.100.7');
        $this->actingAs($this->admin);
        Livewire::test(CliApprove::class, ['code' => $login->code])
            ->assertSee('198.51.100.7')
            ->call('deny')
            ->assertSet('done', 'denied');
        $this->postJson('/api/v1/cli/login/token', ['device' => $device])->assertForbidden()->assertJsonPath('status', 'denied');
        $this->assertSame(0, ApiKey::count());

        [$late, $device] = app(CliLogins::class)->start('late', null);
        $this->travel(11)->minutes();
        $this->postJson('/api/v1/cli/login/token', ['device' => $device])->assertStatus(410);
        Livewire::test(CliApprove::class)->set('typed', $late->code)->call('lookup')->assertHasErrors('typed');
    }

    public function test_logout_closes_only_a_command_line_key(): void
    {
        $cli = $this->cliKey($this->admin);
        $panel = app(ApiKeys::class)->create($this->admin, 'Billing', 'write', [], null)[1];

        $this->deleteJson('/api/v1/me', [], $this->bearer($panel))->assertOk()->assertJsonPath('closed', false);
        $this->deleteJson('/api/v1/me', [], $this->bearer($cli))->assertNoContent();
        $this->getJson('/api/v1/me', $this->bearer($cli))->assertUnauthorized();
        $this->getJson('/api/v1/me', $this->bearer($panel))->assertOk();
    }

    public function test_a_read_only_administrator_gets_a_read_only_key(): void
    {
        $viewer = User::factory()->create(['name' => '李明', 'role' => 'readonly']);
        [$login, $device] = app(CliLogins::class)->start('jane-pc', null);
        $this->actingAs($viewer);
        Livewire::test(CliApprove::class, ['code' => $login->code])
            ->assertSet('scope', 'read')
            ->set('scope', 'write')
            ->call('approve')
            ->assertSet('done', 'approved');
        $plain = $this->postJson('/api/v1/cli/login/token', ['device' => $device])->assertOk()->json('key');
        $this->assertSame('read', ApiKey::sole()->scope);

        $this->getJson('/api/v1/sites', $this->bearer($plain))->assertOk();
        $this->getJson('/api/v1/services', $this->bearer($plain))->assertOk();
        $this->postJson('/api/v1/sites', ['domain' => 'new.com'], $this->bearer($plain))->assertForbidden();
    }

    public function test_a_read_only_administrators_own_key_cannot_change_even_with_write_scope(): void
    {
        $viewer = User::factory()->create(['role' => 'readonly']);
        $plain = $this->cliKey($viewer, 'write');
        $this->getJson('/api/v1/me', $this->bearer($plain))->assertJsonPath('data.key.scope', 'read');
        $this->deleteJson('/api/v1/sites/coffeeshop.com', [], $this->bearer($plain))->assertForbidden();
    }

    public function test_viewing_as_a_customer_cannot_approve_a_sign_in(): void
    {
        [$login] = app(CliLogins::class)->start('x', null);
        $this->actingAs($this->admin)->post(route('customers.impersonate', $this->customer))->assertRedirect();
        Livewire::test(CliApprove::class, ['code' => $login->code])
            ->call('approve')
            ->assertHasErrors('scope');
        $this->assertSame(0, ApiKey::count());
    }

    public function test_a_customers_key_sees_and_changes_only_their_own_hosting(): void
    {
        $plain = $this->cliKey($this->customer->user);
        $this->getJson('/api/v1/me', $this->bearer($plain))->assertOk()
            ->assertJsonPath('data.account', 'customer')
            ->assertJsonPath('data.customer', '咖啡工坊');

        $this->getJson('/api/v1/sites', $this->bearer($plain))->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.domain', 'coffeeshop.com');
        $this->getJson('/api/v1/sites/blueclinic.com', $this->bearer($plain))->assertNotFound()
            ->assertJsonPath('message', 'There is no site blueclinic.com.');
        $this->getJson('/api/v1/sites/blueclinic.com', $this->bearer($plain, 'en-US'))->assertNotFound()
            ->assertJsonPath('message', 'There is no site blueclinic.com.');
        $this->getJson('/api/v1/sites/blueclinic.com/ssl', $this->bearer($plain))->assertNotFound();
        $this->getJson('/api/v1/sites/blueclinic.com/domains', $this->bearer($plain))->assertNotFound();
        $this->deleteJson('/api/v1/sites/blueclinic.com', [], $this->bearer($plain))->assertNotFound();

        foreach (['/api/v1/server', '/api/v1/customers', '/api/v1/packages', '/api/v1/services'] as $uri) {
            $this->getJson($uri, $this->bearer($plain))->assertForbidden();
        }

        $this->postJson('/api/v1/sites', ['domain' => 'newshop.com', 'customer_id' => Customer::where('username', 'clinic')->value('id')], $this->bearer($plain))
            ->assertStatus(202);
        $this->assertSame($this->customer->id, Site::where('domain', 'newshop.com')->sole()->customer()?->id);
    }

    public function test_a_suspended_customers_key_is_refused(): void
    {
        $plain = $this->cliKey($this->customer->user);
        $this->customer->update(['suspended_at' => now()]);
        $this->getJson('/api/v1/sites', $this->bearer($plain))->assertForbidden();
        $this->getJson('/api/v1/me', $this->bearer($plain))->assertForbidden();
    }

    public function test_the_package_decides_dns_mail_and_backups(): void
    {
        $plain = $this->cliKey($this->customer->user);
        $this->customer->package->update(['allow_dns' => false, 'allow_mail' => false, 'allow_backups' => false]);
        $this->getJson('/api/v1/dns/zones', $this->bearer($plain))->assertForbidden()
            ->assertJsonPath('message', 'Your plan does not include DNS editing.');
        $this->getJson('/api/v1/mail/domains', $this->bearer($plain))->assertForbidden();
        $this->getJson('/api/v1/backups', $this->bearer($plain))->assertForbidden();
        $this->getJson('/api/v1/databases', $this->bearer($plain))->assertOk();
    }

    public function test_a_member_key_reaches_only_its_applications(): void
    {
        $app = $this->laravelApp();
        $member = User::factory()->member()->create();
        $app->members()->create(['user_id' => $member->id, 'role' => 'viewer']);
        $plain = $this->cliKey($member);

        $this->getJson('/api/v1/me', $this->bearer($plain))->assertJsonPath('data.account', 'member');
        $this->getJson('/api/v1/apps', $this->bearer($plain))->assertOk()->assertJsonPath('data.0.domain', 'api.fastcargo.com');
        $this->getJson('/api/v1/sites', $this->bearer($plain))->assertForbidden();
        $this->getJson('/api/v1/apps/api.fastcargo.com', $this->bearer($plain))->assertOk();
        $this->getJson('/api/v1/apps/api.fastcargo.com/logs', $this->bearer($plain))->assertOk();
        // 只读用户既不能部署，也不能读取环境变量。
        $this->postJson('/api/v1/apps/api.fastcargo.com/deploy', [], $this->bearer($plain))->assertForbidden();
        $this->getJson('/api/v1/apps/api.fastcargo.com/env', $this->bearer($plain))->assertForbidden();
        $this->getJson('/api/v1/apps/'.$this->mine->domain, $this->bearer($plain))->assertNotFound();

        $app->members()->where('user_id', $member->id)->update(['role' => 'developer']);
        $this->postJson('/api/v1/apps/api.fastcargo.com/deploy', [], $this->bearer($plain))->assertStatus(202);
        $this->assertSame($member->name, LaravelDeployment::latest('id')->first()->triggered_by);
    }

    public function test_an_application_token_deploys_and_only_an_operate_token_does_more(): void
    {
        $app = $this->laravelApp();
        $deploy = LaravelApiToken::issue($app, 'GitHub Actions')[1];
        $operate = LaravelApiToken::issue($app, 'Developer', null, 'operate')[1];

        $this->getJson('/api/v1/me', $this->bearer($deploy))->assertOk()
            ->assertJsonPath('data.kind', 'token')
            ->assertJsonPath('data.role', 'deploy')
            ->assertJsonPath('data.app', 'api.fastcargo.com');
        $this->getJson('/api/v1/apps/blueclinic.com', $this->bearer($deploy))->assertForbidden();

        $this->postJson('/api/v1/apps/api.fastcargo.com/deploy', ['ref' => 'main'], $this->bearer($deploy))->assertStatus(202);
        $this->getJson('/api/v1/apps/api.fastcargo.com/deployments', $this->bearer($deploy))->assertOk()->assertJsonPath('data.0.triggered_by', 'API: GitHub Actions');
        $this->getJson('/api/v1/apps/api.fastcargo.com/env', $this->bearer($deploy))->assertForbidden()
            ->assertJsonPath('message', 'This token is for deploying only; create a token with Developer rights under Access and API.');
        $this->postJson('/api/v1/apps/api.fastcargo.com/maintenance', ['down' => true], $this->bearer($deploy))->assertForbidden();
        $this->postJson('/api/v1/apps/api.fastcargo.com/queues/restart', [], $this->bearer($deploy))->assertForbidden();

        $this->getJson('/api/v1/apps/api.fastcargo.com/env', $this->bearer($operate))->assertOk()
            ->assertJsonPath('data.values.APP_NAME', 'Cargo')
            ->assertJsonPath('data.missing', ['APP_KEY']);
        $this->patchJson('/api/v1/apps/api.fastcargo.com/env', ['set' => ['APP_DEBUG' => 'true'], 'unset' => ['APP_NAME']], $this->bearer($operate))->assertOk();
        $written = $this->agent->called('laravel.env.set');
        $this->assertCount(1, $written);
        $this->assertStringContainsString('APP_DEBUG=true', $written[0]['content']);
        $this->assertStringNotContainsString('APP_NAME', $written[0]['content']);
        $this->patchJson('/api/v1/apps/api.fastcargo.com/env', ['set' => ['1BAD' => 'x']], $this->bearer($operate))->assertUnprocessable();
    }

    public function test_commands_need_the_shell_feature_for_a_customer_and_run_with_their_output(): void
    {
        $app = $this->laravelApp();
        $operate = LaravelApiToken::issue($app, 'Developer', null, 'operate')[1];

        $this->postJson('/api/v1/apps/api.fastcargo.com/commands', ['tool' => 'artisan', 'command' => 'migrate:status'], $this->bearer($operate))
            ->assertStatus(202)
            ->assertJsonPath('data.command', 'migrate:status');
        $this->postJson('/api/v1/apps/api.fastcargo.com/commands', ['tool' => 'bash', 'command' => 'ls'], $this->bearer($operate))->assertUnprocessable();
    }

    public function test_queues_maintenance_and_logs_for_an_application(): void
    {
        $app = $this->laravelApp();
        $operate = LaravelApiToken::issue($app, 'Developer', null, 'operate')[1];

        $this->getJson('/api/v1/apps/api.fastcargo.com/queues', $this->bearer($operate))->assertOk();
        $this->getJson('/api/v1/apps/api.fastcargo.com/queues/failed', $this->bearer($operate))->assertOk()->assertJsonPath('data.0.id', 'a1');
        $this->postJson('/api/v1/apps/api.fastcargo.com/queues/restart', [], $this->bearer($operate))->assertOk();
        $this->postJson('/api/v1/apps/api.fastcargo.com/queues/retry', ['id' => 'a1'], $this->bearer($operate))->assertOk();

        $this->postJson('/api/v1/apps/api.fastcargo.com/maintenance', ['down' => true, 'secret' => 'secret-path'], $this->bearer($operate))->assertOk()
            ->assertJsonPath('data.down', true)
            ->assertJsonPath('data.bypass_url', 'http://api.fastcargo.com/secret-path');
        $this->postJson('/api/v1/apps/api.fastcargo.com/maintenance', ['down' => true, 'mode' => 'app'], $this->bearer($operate))->assertOk();
        $this->assertNotEmpty($this->agent->called('laravel.maintenance'));

        $this->getJson('/api/v1/apps/api.fastcargo.com/logs?level=error', $this->bearer($operate))->assertOk()
            ->assertJsonCount(1, 'data.entries')
            ->assertJsonPath('data.entries.0.message', 'Payment failed');
    }

    public function test_rollback_goes_back_to_a_release_still_on_disk(): void
    {
        $app = $this->laravelApp();
        $app->update(['current_release' => '2']);
        LaravelDeployment::create(['laravel_app_id' => $app->id, 'number' => 1, 'release' => '1', 'kind' => 'deploy', 'status' => DeploymentStatus::Succeeded, 'run' => 'deploy-1', 'triggered_by' => '李明']);
        LaravelDeployment::create(['laravel_app_id' => $app->id, 'number' => 2, 'release' => '2', 'kind' => 'deploy', 'status' => DeploymentStatus::Succeeded, 'run' => 'deploy-2', 'triggered_by' => '李明']);
        $token = LaravelApiToken::issue($app, 'CI')[1];

        $this->postJson('/api/v1/apps/api.fastcargo.com/rollback', ['to' => 2], $this->bearer($token))->assertStatus(409);
        $this->postJson('/api/v1/apps/api.fastcargo.com/rollback', [], $this->bearer($token))->assertStatus(202);

        // 回滚到版本 1 的那个被标记为线上版本，部署 1 本身不算。
        LaravelDeployment::create(['laravel_app_id' => $app->id, 'number' => 4, 'release' => '1', 'kind' => 'rollback', 'status' => DeploymentStatus::Succeeded, 'run' => 'rollback-4']);
        $app->update(['current_release' => '1']);
        $live = collect($this->getJson('/api/v1/apps/api.fastcargo.com/deployments', $this->bearer($token))->assertOk()->json('data'))
            ->where('live', true)->pluck('deployment')->all();
        $this->assertSame([4], $live);
    }

    public function test_domains_ssl_and_databases_of_a_site(): void
    {
        $plain = $this->cliKey($this->customer->user);
        $this->postJson('/api/v1/sites/coffeeshop.com/subdomains', ['name' => 'blog'], $this->bearer($plain))->assertCreated()
            ->assertJsonPath('data.subdomains.0.name', 'blog.coffeeshop.com')
            ->assertJsonPath('data.subdomains.0.root', 'subdomains/blog');
        $this->postJson('/api/v1/sites/coffeeshop.com/subdomains', ['name' => 'bad names'], $this->bearer($plain))->assertUnprocessable();
        $this->postJson('/api/v1/sites/coffeeshop.com/redirects', ['source' => '/old', 'target' => 'https://coffeeshop.com/new'], $this->bearer($plain))->assertCreated();
        $this->getJson('/api/v1/sites/coffeeshop.com/domains', $this->bearer($plain))->assertOk()->assertJsonCount(1, 'data.redirects');
        $this->deleteJson('/api/v1/sites/coffeeshop.com/domains?name=blog', [], $this->bearer($plain))->assertOk()->assertJsonCount(0, 'data.subdomains');

        $this->getJson('/api/v1/sites/coffeeshop.com/ssl', $this->bearer($plain))->assertOk()->assertJsonPath('data.site', 'coffeeshop.com');
        $this->getJson('/api/v1/certificates', $this->bearer($plain))->assertOk()->assertJsonCount(1, 'data');

        $this->postJson('/api/v1/databases', ['site' => 'coffeeshop.com', 'name' => 'shop'], $this->bearer($plain))->assertUnprocessable()
            ->assertJsonPath('message', 'No database server is installed on this server.');
        Setting::put('databases.products', ['mysql' => 'mysql']);
        $this->app->forgetInstance(DatabaseServers::class);
        $created = $this->postJson('/api/v1/databases', ['site' => 'coffeeshop.com', 'name' => 'shop'], $this->bearer($plain))->assertCreated()
            ->assertJsonPath('data.name', 'coffee_shop')
            ->assertJsonPath('data.users.0.name', 'coffee_shop');
        $this->assertNotEmpty($created->json('data.connection'));
        $this->assertSame([['server' => 'mysql', 'name' => 'coffee_shop', 'site' => 'coffeeshop.com']], $this->agent->called('db.database.create'));
        $this->getJson('/api/v1/databases', $this->bearer($plain))->assertJsonCount(1, 'data');
        $this->postJson('/api/v1/databases', ['site' => 'blueclinic.com', 'name' => 'x'], $this->bearer($plain))->assertNotFound();
    }

    public function test_mail_mailboxes_get_a_password_made_once(): void
    {
        $plain = $this->cliKey($this->customer->user);
        $this->postJson('/api/v1/mail/domains', ['name' => 'blueclinic.com'], $this->bearer($plain))->assertForbidden();
        $this->postJson('/api/v1/mail/domains', ['name' => 'coffeeshop.com'], $this->bearer($plain))->assertStatus(202);

        $box = $this->postJson('/api/v1/mail/domains/coffeeshop.com/mailboxes', ['name' => 'orders'], $this->bearer($plain))->assertCreated()
            ->assertJsonPath('data.address', 'orders@coffeeshop.com');
        $password = $box->json('data.password');
        $this->assertGreaterThanOrEqual(12, strlen($password));
        $this->assertNotSame($password, Mailbox::sole()->password_hash ?? null);
        $this->postJson('/api/v1/mail/domains/coffeeshop.com/mailboxes', ['name' => 'info', 'password' => '123'], $this->bearer($plain))->assertUnprocessable();

        $this->putJson('/api/v1/mail/domains/coffeeshop.com/forwarders/*', ['to' => ['boss@gmail.com']], $this->bearer($plain))->assertCreated()
            ->assertJsonPath('data.address', '*@coffeeshop.com');
        $this->getJson('/api/v1/mail/domains/coffeeshop.com', $this->bearer($plain))->assertOk()
            ->assertJsonCount(1, 'data.mailboxes')
            ->assertJsonCount(1, 'data.forwarders');
        $this->deleteJson('/api/v1/mail/domains/coffeeshop.com/mailboxes/orders', [], $this->bearer($plain))->assertNoContent();

        MailDomain::factory()->create(['name' => 'blueclinic.com', 'site_id' => $this->theirs->id]);
        $this->getJson('/api/v1/mail/domains/blueclinic.com', $this->bearer($plain))->assertNotFound();
    }

    public function test_only_administrators_back_up_the_whole_server(): void
    {
        $plain = $this->cliKey($this->customer->user);
        $this->postJson('/api/v1/backups', [], $this->bearer($plain))->assertForbidden()
            ->assertJsonPath('message', 'Only administrators can back up the whole server; name a site.');
        $this->postJson('/api/v1/backups', ['site' => 'blueclinic.com'], $this->bearer($plain))->assertNotFound();
        $this->getJson('/api/v1/backups', $this->bearer($plain))->assertOk()->assertJsonCount(0, 'data');

        $this->mine->update(['provisioned_at' => now()]);
        $id = $this->postJson('/api/v1/backups', ['site' => 'coffeeshop.com'], $this->bearer($plain))->assertAccepted()->json('data.id');
        $this->getJson('/api/v1/backups', $this->bearer($plain))->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $id);
        $this->getJson('/api/v1/backups?site=coffeeshop.com', $this->bearer($plain))->assertOk()->assertJsonCount(1, 'data');
        $this->getJson("/api/v1/backups/{$id}", $this->bearer($plain))->assertOk()->assertJsonPath('data.id', $id);
        $this->getJson("/api/v1/backups/{$id}", $this->bearer($this->cliKey(Customer::where('username', 'clinic')->first()->user)))->assertNotFound();
    }

    public function test_services_are_listed_and_protected_ones_are_not_stopped(): void
    {
        $plain = $this->cliKey($this->admin);
        $this->getJson('/api/v1/services', $this->bearer($plain))->assertOk();
        $this->getJson('/api/v1/services/yok.service', $this->bearer($plain))->assertNotFound();
        $this->postJson('/api/v1/services/ssh/stop', [], $this->bearer($plain))->assertStatus(409);
    }

    public function test_customers_are_shown_and_suspended_by_number(): void
    {
        $plain = $this->cliKey($this->admin);
        $this->getJson("/api/v1/customers/{$this->customer->id}", $this->bearer($plain))->assertOk()
            ->assertJsonPath('data.id', $this->customer->id);
        $this->getJson('/api/v1/customers/999', $this->bearer($plain, 'en'))->assertNotFound()
            ->assertJsonPath('message', 'There is no customer number 999.');
        $this->postJson("/api/v1/customers/{$this->customer->id}/suspend", ['reason' => 'Payment'], $this->bearer($plain))->assertOk();
        $this->assertNotNull($this->customer->fresh()->suspended_at);
        $this->postJson("/api/v1/customers/{$this->customer->id}/unsuspend", [], $this->bearer($plain))->assertOk();
        $this->assertNull($this->customer->fresh()->suspended_at);
    }

    public function test_me_names_the_role_and_key_in_the_readers_language(): void
    {
        $plain = $this->cliKey($this->admin);
        $this->getJson('/api/v1/me', $this->bearer($plain, 'en'))->assertOk()
            ->assertJsonPath('data.role_name', 'Full administrator')
            ->assertJsonPath('data.key.name', 'Command line: laptop');
    }

    public function test_command_line_keys_are_closed_from_account_security_with_undo(): void
    {
        $this->cliKey($this->admin);
        app(ApiKeys::class)->create($this->admin, 'Billing', 'write', [], null);
        $key = ApiKey::where('kind', ApiKey::CLI)->sole();

        $this->actingAs($this->admin);
        $this->get('/account/security')->assertOk()->assertSee('laptop')->assertSee('Command line');
        Livewire::test(AccountSecurity::class)
            ->call('closeCli', $key->id)
            ->assertDispatched('toast', undo: ['method' => 'reopenCli', 'args' => [$key->id]]);
        $this->assertNotNull($key->fresh()->revoked_at);
        Livewire::test(AccountSecurity::class)->call('reopenCli', $key->id);
        $this->assertNull($key->fresh()->revoked_at);

        // API 密钥列表只显示面板自身的密钥。
        Livewire::test(ApiKeyIndex::class)->assertSee('Billing')->assertDontSee('laptop');
    }

    public function test_an_application_token_is_made_with_its_ability(): void
    {
        $app = $this->laravelApp();
        $this->actingAs($this->admin);
        Livewire::withoutLazyLoading()->test(Access::class, ['appId' => $app->id])
            ->call('openToken')
            ->set('tokenName', 'Developer')
            ->set('tokenAbility', 'operate')
            ->call('createToken')
            ->assertHasNoErrors();
        $this->assertSame('operate', LaravelApiToken::sole()->ability);
    }

    public function test_the_server_serves_the_installer_and_the_binaries(): void
    {
        $dir = sys_get_temp_dir().'/cpx-cli-'.uniqid();
        mkdir($dir);
        file_put_contents($dir.'/install-cli.sh', "#!/bin/sh\nSOURCE='https://github.com/x'\necho ok\n");
        file_put_contents($dir.'/cpx-cli-linux-amd64', 'ELF');
        config(['cpx.cli_downloads' => $dir]);

        $script = $this->get('/cli/install.sh')->assertOk();
        $this->assertStringContainsString("SOURCE='".url('/cli/download')."'", $script->getContent());
        $this->get('/cli/download/cpx-cli-linux-amd64')->assertOk();
        $this->get('/cli/download/cpx-cli-darwin-arm64')->assertNotFound();
        $this->get('/cli/download/..%2Fpanel.json')->assertNotFound();

        // 从 git 检出的内容会提供仓库中的脚本。
        config(['cpx.cli_downloads' => $dir.'/yok']);
        $script = $this->get('/cli/install.sh')->assertOk()->getContent();
        $this->assertStringContainsString("SOURCE='".url('/cli/download')."'", $script);
        $this->assertStringNotContainsString('github.com/ScriptElite/cpx/releases', explode("\n", explode('SOURCE=', $script, 2)[1])[0]);
    }

    public function test_cli_key_signs_the_command_line_in_on_the_server(): void
    {
        $this->assertSame(0, Artisan::call('cpx:cli-key', ['--client' => 'server (root)']));
        $out = json_decode(trim(Artisan::output()), true);
        $this->assertStringStartsWith(ApiKeys::PREFIX, $out['key']);
        $this->assertSame($this->admin->email, $out['email']);
        $this->assertSame('server (root)', ApiKey::sole()->client);

        $this->assertSame(1, Artisan::call('cpx:cli-key', ['--email' => 'yok@example.com']));
    }
}
