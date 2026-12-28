<?php

namespace Tests\Feature;

use App\Jobs\IssuePanelCertificate;
use App\Jobs\ProvisionSite;
use App\Jobs\SetupDnsServer;
use App\Jobs\SyncDnsZone;
use App\Livewire\Setup\SetupWizard;
use App\Models\Certificate;
use App\Models\DnsZone;
use App\Models\Setting;
use App\Models\Site;
use App\Models\User;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Services\Backups\BackupSettings;
use App\Services\Dns\DnsSettings;
use App\Services\Security\Firewall;
use App\Services\Settings\Notifications;
use App\Services\Setup\FirstRun;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\Support\FakeAgent;
use Tests\TestCase;

/**
 * 首次运行：install.sh 打印的一次性安装链接、它创建的
 * 第一个管理员、安装向导以及概览的清单。
 */
class SetupTest extends TestCase
{
    use RefreshDatabase;

    private FakeAgent $agent;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        config(['cpx.disk_paths' => []]);
        $this->agent = new FakeAgent([
            'system.addresses' => ['ipv4' => ['203.0.113.10', '203.0.113.11'], 'ipv6' => ['2001:db8::10']],
            'system.info' => ['hostname' => 'srv-sh-01.cpx.test', 'timezone' => 'UTC'],
            'system.timezones' => ['Europe/Berlin', 'Asia/Shanghai', 'UTC'],
            'system.timezone.set' => fn ($p) => ['timezone' => $p['timezone']],
            'system.hostname.set' => fn ($p) => ['hostname' => $p['hostname']],
            'ssh.status' => ['installed' => true, 'ports' => [2222], 'root_login' => 'prohibit-password', 'password_auth' => true],
            'firewall.rules.apply' => ['enabled' => true],
            'php.versions' => ['8.4', '8.3'],
        ]);
        $this->app->instance(AgentClient::class, $this->agent);
    }

    private function link(): string
    {
        $this->artisan('cpx:setup-url', ['--json' => true])->assertSuccessful();

        // 命令自身的输出不会被 artisan() 捕获；用同样的方式
        // 创建一个新令牌。
        return app(FirstRun::class)->newToken()['token'];
    }

    public function test_the_command_prints_a_link_on_the_servers_address(): void
    {
        $this->artisan('cpx:setup-url')
            ->expectsOutputToContain('https://203.0.113.10:8443/install/')
            ->assertSuccessful();
        $saved = Setting::get('setup.token');
        $this->assertSame(64, strlen($saved['hash']));
        $this->assertTrue(now()->addHours(23)->lt($saved['expires_at']));
    }

    public function test_the_link_creates_the_first_administrator_and_opens_the_wizard(): void
    {
        $token = $this->link();
        $this->get('/login')->assertOk()->assertSee('This panel is not set up yet.')->assertSee('sudo cpx setup-url');
        $this->get('/install/'.$token)->assertOk()->assertSee('Create the administrator account');

        $this->post('/install/'.$token, [
            'name' => '李明', 'email' => 'Jane@Example.com', 'password' => 'correct-horse-battery',
            'password_confirmation' => 'correct-horse-battery', 'locale' => 'en',
        ])->assertRedirect('/install');

        $admin = User::sole();
        $this->assertAuthenticatedAs($admin);
        $this->assertSame('jane@example.com', $admin->email);
        $this->assertTrue($admin->isFullAdmin());
        $this->assertTrue(Hash::check('correct-horse-battery', $admin->password));
        $this->assertSame('en', Setting::get('panel.locale'));
        $this->assertNull(Setting::get('setup.token'));

        // 该链接只能使用一次。
        auth()->logout();
        $this->get('/install/'.$token)->assertStatus(410)->assertSee('This panel is already set up');
        $this->post('/install/'.$token, ['name' => 'X', 'email' => 'x@example.test', 'password' => 'another-long-password', 'password_confirmation' => 'another-long-password', 'locale' => 'zh'])->assertStatus(410);
        $this->assertSame(1, User::count());
        $this->get('/login')->assertDontSee('sudo cpx setup-url');
    }

    public function test_a_new_server_s_setup_page_is_english_until_chinese_is_picked(): void
    {
        config(['cpx.locale' => null]);
        $token = $this->link();

        $this->get('/install/'.$token, ['Accept-Language' => 'zh-CN,zh;q=0.9'])->assertOk()
            ->assertSee('Create the administrator account')
            ->assertSee('<option value="en" selected>', false)
            ->assertSee('?lang=__LANG__', false);

        // 选择中文后页面立即以中文刷新，账户也会将服务器语言设为中文。
        $this->get('/install/'.$token.'?lang=zh')->assertOk()
            ->assertSee('创建管理员账户')
            ->assertSee('<option value="zh" selected>', false);
        $this->post('/install/'.$token, [
            'name' => '李明', 'email' => 'jane@example.test', 'password' => 'correct-horse-battery',
            'password_confirmation' => 'correct-horse-battery', 'locale' => 'zh',
        ])->assertRedirect('/install');
        $this->assertSame('zh', Setting::get('panel.locale'));
        $this->get('/install')->assertOk()->assertSee('服务器');
    }

    public function test_a_wrong_old_or_expired_link_says_how_to_get_a_new_one(): void
    {
        $old = $this->link();
        $new = app(FirstRun::class)->newToken()['token'];
        $this->get('/install/'.$old)->assertStatus(410)->assertSee('sudo cpx setup-url');
        $this->get('/install/'.str_repeat('a', 48))->assertStatus(410);

        $this->travel(25)->hours();
        $this->get('/install/'.$new)->assertStatus(410)->assertSee('The setup link does not work');
    }

    public function test_the_password_must_be_long_and_confirmed(): void
    {
        $token = $this->link();
        $this->from('/install/'.$token)->post('/install/'.$token, [
            'name' => '李明', 'email' => 'jane@example.test', 'password' => 'short', 'password_confirmation' => 'short', 'locale' => 'zh',
        ])->assertSessionHasErrors('password');
        $this->assertSame(0, User::count());
    }

    public function test_no_link_once_an_administrator_exists(): void
    {
        User::factory()->create(['role' => 'full']);
        $this->artisan('cpx:setup-url')->assertFailed();
        $this->assertNull(Setting::get('setup.token'));
        $this->artisan('cpx:setup-url', ['--json' => true])->expectsOutputToContain('"error"')->assertFailed();
    }

    public function test_a_customer_login_does_not_count_as_an_administrator(): void
    {
        User::factory()->create(['is_admin' => false]);
        $this->assertTrue(app(FirstRun::class)->needsAdministrator());
        $this->artisan('cpx:setup-url')->assertSuccessful();
    }

    public function test_the_wizard_saves_each_step_through_the_settings_it_belongs_to(): void
    {
        $admin = User::factory()->create(['role' => 'full', 'email' => 'jane@example.com']);
        $this->actingAs($admin);

        $wizard = Livewire::test(SetupWizard::class)
            ->assertSet('step', 'server')
            ->assertSet('ipv4', '203.0.113.10')
            ->assertSet('ns1', 'ns1.cpx.test')
            ->set('hostname', 'srv1')
            ->call('save')
            ->assertHasErrors('hostname')
            ->set('hostname', 'srv1.example.com')
            ->set('timezone', 'Asia/Shanghai')
            ->call('save')
            ->assertHasNoErrors()
            ->assertSet('step', 'nameservers');
        $this->assertSame([['hostname' => 'srv1.example.com']], $this->agent->called('system.hostname.set'));
        $this->assertSame([['timezone' => 'Asia/Shanghai']], $this->agent->called('system.timezone.set'));
        $this->assertSame('203.0.113.10', app(DnsSettings::class)->ipv4());

        // 建议会跟随服务器的新名称。
        $wizard->assertSet('domain', 'example.com')
            ->assertSet('ns1', 'ns1.example.com')
            ->assertSet('ns2', 'ns2.example.com')
            ->assertSee('glue')
            ->set('ns2Ip', '203.0.113.11')
            ->call('save')
            ->assertHasNoErrors()
            ->assertSet('step', 'panel');
        $this->assertSame(['ns1.example.com', 'ns2.example.com'], app(DnsSettings::class)->nameservers());
        Queue::assertPushed(SetupDnsServer::class);
        $zone = DnsZone::where('name', 'example.com')->sole();
        $records = $zone->records()->get()->map(fn ($r) => $r->name.' '.$r->type.' '.$r->content)->all();
        $this->assertContains('ns1 A 203.0.113.10', $records);
        $this->assertContains('ns2 A 203.0.113.11', $records);
        $this->assertContains('srv1 A 203.0.113.10', $records);
        Queue::assertPushed(SyncDnsZone::class);

        // 该域名也是一个站点，属于管理员，位于同一区域。
        $site = Site::where('domain', 'example.com')->sole();
        $this->assertSame('example', $site->systemUser->name);
        $this->assertSame('8.4', $site->php_version);
        $this->assertSame(['www.example.com'], $site->aliases);
        $this->assertSame($site->id, $zone->fresh()->site_id);
        Queue::assertPushed(ProvisionSite::class);

        // 除非另行选择，面板会以服务器自身名称打开。
        $wizard->assertSet('panelMode', 'hostname')
            ->assertSee('https://srv1.example.com:8443')
            ->call('save')
            ->assertSet('step', 'notifications');
        $this->assertSame('srv1.example.com', Setting::get('panel.hostname'));
        Queue::assertPushed(IssuePanelCertificate::class);

        $wizard->assertSet('emails', 'jane@example.com')
            ->set('emails', 'jane@example.com, bad')
            ->call('save')
            ->assertHasErrors('emails')
            ->set('emails', 'jane@example.com, ops@example.com')
            ->call('save')
            ->assertSet('step', 'firewall');
        $this->assertSame(['jane@example.com', 'ops@example.com'], app(Notifications::class)->settings()['emails']);

        $wizard->call('save')->assertHasNoErrors()->assertSet('step', 'defaults');
        $this->assertTrue(app(Firewall::class)->enabled());
        $apply = $this->agent->called('firewall.rules.apply')[0];
        $this->assertTrue($apply['enabled']);
        $this->assertContains('2222', array_column($apply['rules'], 'ports'), 'SSH stays open on its real port');
        $this->assertArrayHasKey('protect', $apply);

        $wizard->set('channel', 'beta')->call('save')->assertSet('step', 'backups');
        $this->assertSame('beta', Setting::get('updates.channel'));

        $wizard->set('backupTime', '25:00')->call('save')->assertHasErrors('backupTime')
            ->set('backupTime', '02:30')->call('save')->assertSet('step', 'summary')
            ->assertSee('Finish setup');
        $this->assertSame('02:30', app(BackupSettings::class)->schedule()['time']);

        $states = collect(app(FirstRun::class)->checklist())->pluck('state', 'step')->all();
        $this->assertSame(['server' => 'done', 'nameservers' => 'done', 'panel' => 'done', 'notifications' => 'done', 'firewall' => 'done', 'defaults' => 'done', 'backups' => 'done'], $states);

        $this->get('/')->assertSee('First-run setup');
        $wizard->call('finish')->assertRedirect(route('dashboard'));
        $this->assertTrue(app(FirstRun::class)->completed());
        $this->get('/')->assertDontSee('Continue the wizard');
    }

    public function test_steps_can_be_left_for_later_and_stay_on_genel_bakis(): void
    {
        $admin = User::factory()->create(['role' => 'full']);
        $this->actingAs($admin);

        Livewire::test(SetupWizard::class)
            ->call('skip')->assertSet('step', 'nameservers')
            ->call('skip')->assertSet('step', 'panel')
            ->call('back')->assertSet('step', 'nameservers')
            ->call('go', 'summary')->assertSet('step', 'summary')
            ->call('go', 'nowhere')->assertSet('step', 'summary');

        $states = collect(app(FirstRun::class)->checklist())->pluck('state', 'step');
        $this->assertSame('skipped', $states['server']);
        $this->assertSame('open', $states['panel']);
        $this->assertSame(7, app(FirstRun::class)->openCount() + 2);
        $this->get('/')->assertOk()->assertSee('First-run setup')->assertSee('Continue the wizard')->assertSee('Left for later');
    }

    public function test_a_server_set_up_before_the_wizard_counts_what_is_in_place(): void
    {
        $admin = User::factory()->create(['role' => 'full']);
        $this->actingAs($admin);
        app(DnsSettings::class)->save(['nameservers' => ['ns1.coffee.example.com', 'ns2.coffee.example.com']]);
        Setting::put('panel.hostname', 'panel.coffee.example.com');
        Certificate::create(['kind' => 'panel', 'name' => 'panel', 'domains' => ['panel.coffee.example.com'], 'source' => Certificate::LETS_ENCRYPT, 'status' => 'active', 'not_after' => now()->addMonths(2)]);

        $states = collect(app(FirstRun::class)->checklist())->keyBy('step');
        $this->assertSame('done', $states['nameservers']['state']);
        $this->assertSame('ns1.coffee.example.com, ns2.coffee.example.com', $states['nameservers']['detail']);
        $this->assertSame('done', $states['panel']['state']);
        $this->assertSame('open', $states['firewall']['state']);
    }

    public function test_the_panel_can_open_on_another_name_or_only_on_its_ip_address(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'full']));
        Site::factory()->create(['domain' => 'yonetim.example.com']);
        Setting::put('mail.hostname', 'mail.example.com');

        $wizard = Livewire::test(SetupWizard::class)->call('go', 'panel')
            ->set('panelMode', 'custom')
            ->call('save')->assertHasErrors('panelHostname')
            ->set('panelHostname', 'yonetim.example.com')
            ->call('save')->assertHasErrors('panelHostname')
            ->set('panelHostname', 'mail.example.com')
            ->call('save')->assertHasErrors('panelHostname')
            ->set('panelHostname', 'Cpx.Example.com')
            ->call('save')->assertHasNoErrors()->assertSet('step', 'notifications');
        $this->assertSame('cpx.example.com', Setting::get('panel.hostname'));
        Queue::assertPushed(IssuePanelCertificate::class);

        // 只有 https://<IP>:<port>：没有名称，也没有证书请求。
        Queue::fake();
        $wizard->call('go', 'panel')
            ->assertSet('panelMode', 'custom')
            ->set('panelMode', 'ip')
            ->assertSee('https://203.0.113.10:8443')
            ->call('save')->assertHasNoErrors()->assertSet('step', 'notifications');
        $this->assertNull(Setting::get('panel.hostname'));
        Queue::assertNotPushed(IssuePanelCertificate::class);
        Livewire::test(SetupWizard::class)->assertSet('panelMode', 'ip');
        $this->assertSame('IP address and port', collect(app(FirstRun::class)->checklist())->keyBy('step')['panel']['detail']);
    }

    public function test_the_name_servers_step_can_leave_the_site_out(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'full']));
        Setting::put('server.hostname', 'srv1.coffee.example.com');

        Livewire::test(SetupWizard::class)->call('go', 'nameservers')
            ->assertSet('domain', 'coffee.example.com')
            ->assertSet('createSite', true)
            ->assertSee('Create a site for coffee.example.com')
            ->set('createSite', false)
            ->call('save')->assertHasNoErrors()->assertSet('step', 'panel');
        $this->assertTrue(DnsZone::where('name', 'coffee.example.com')->exists());
        $this->assertFalse(Site::where('domain', 'coffee.example.com')->exists());

        // 已存在的站点会保持原状。
        Site::factory()->create(['domain' => 'coffee.example.com']);
        Livewire::test(SetupWizard::class)->call('go', 'nameservers')
            ->assertSet('createSite', false)
            ->assertSee('Already in Sites.')
            ->call('save')->assertHasNoErrors();
        $this->assertSame(1, Site::where('domain', 'coffee.example.com')->count());

        // 服务器上没有 PHP 时，该步骤会说明，而不是稍后失败。
        Site::query()->delete();
        $this->agent->answers['php.versions'] = [];
        Livewire::test(SetupWizard::class)->call('go', 'nameservers')
            ->set('createSite', true)
            ->call('save')->assertHasErrors('createSite')->assertSet('step', 'nameservers');
    }

    public function test_each_name_server_can_have_its_own_address(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'full']));
        Setting::put('server.hostname', 'srv1.coffee.example.com');
        $records = fn () => DnsZone::where('name', 'coffee.example.com')->sole()->records()->where('name', 'like', 'ns%')
            ->orderBy('name')->orderBy('type')->get()->map(fn ($r) => $r->name.' '.$r->type.' '.$r->content)->all();

        Livewire::test(SetupWizard::class)->call('go', 'nameservers')
            ->assertSeeHtml('id="ns1-ip"')
            ->assertSeeHtml('id="ns2-ip"')
            ->set('createSite', false)
            ->set('ns1Ip', '203.0.113')
            ->call('save')->assertHasErrors('ns1Ip')
            ->set('ns1Ip', '203.0.113.10')
            ->set('ns2Ip', '198.51.100.20')
            ->call('save')->assertHasNoErrors()->assertSet('step', 'panel');
        // 服务器自身地址是默认值，不会被单独保留。
        $this->assertSame(['ns2.coffee.example.com' => '198.51.100.20'], app(DnsSettings::class)->nameserverIps());
        $this->assertSame(['ns1 A 203.0.113.10', 'ns1 AAAA 2001:db8::10', 'ns2 A 198.51.100.20'], $records());

        // 返回该步骤会显示地址，并移动首次创建的区域
        // 的记录。
        Livewire::test(SetupWizard::class)->call('go', 'nameservers')
            ->assertSet('ns1Ip', '')
            ->assertSet('ns2Ip', '198.51.100.20')
            ->assertSee('198.51.100.20')
            ->set('ns2Ip', '198.51.100.30')
            ->call('save')->assertHasNoErrors();
        $this->assertSame(['ns1 A 203.0.113.10', 'ns1 AAAA 2001:db8::10', 'ns2 A 198.51.100.30'], $records());
    }

    public function test_the_second_name_servers_address_from_an_older_wizard_is_kept(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'full']));
        app(DnsSettings::class)->save(['nameservers' => ['ns1.coffee.example.com', 'ns2.coffee.example.com'], 'ipv4' => '203.0.113.10']);
        Setting::put('setup.ns2_ip', '198.51.100.20');

        $this->assertSame(['ns2.coffee.example.com' => '198.51.100.20'], app(DnsSettings::class)->nameserverIps());
        $this->assertSame('198.51.100.20', app(DnsSettings::class)->nameserverIp('NS2.coffee.example.com.'));
        $this->assertSame('203.0.113.10', app(DnsSettings::class)->nameserverIp('ns1.coffee.example.com'));
        Livewire::test(SetupWizard::class)->call('go', 'nameservers')->assertSet('ns2Ip', '198.51.100.20');
    }

    public function test_only_full_administrators_open_the_wizard(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'support']));
        $this->get('/install')->assertForbidden();
        $this->get('/')->assertDontSee('First-run setup');

        $this->actingAs(User::factory()->create(['role' => 'full']));
        $this->get('/install')->assertOk()->assertSee('The server\'s name, address and time');
        $this->get(route('settings.general'))->assertSee(route('setup'));
    }

    public function test_the_firewall_step_shows_the_agents_refusal(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'full']));
        $this->agent->answers['firewall.rules.apply'] = AgentException::rpcError('firewall.rules.apply', AgentException::INVALID_PARAMS, 'these rules would cut your own connection to the panel');

        Livewire::test(SetupWizard::class, ['step' => 'firewall'])
            ->call('save')
            ->assertHasErrors('firewall')
            ->assertSet('step', 'firewall');
        $this->assertFalse(app(Firewall::class)->enabled());
    }

    public function test_a_full_administrators_first_sign_in_opens_the_wizard_once(): void
    {
        User::factory()->create(['email' => 'jane@example.test', 'password' => 'correct-horse-battery', 'role' => 'full']);
        $this->post('/login', ['email' => 'jane@example.test', 'password' => 'correct-horse-battery'])->assertRedirect('/install');
        $this->post('/logout');
        $this->post('/login', ['email' => 'jane@example.test', 'password' => 'correct-horse-battery'])->assertRedirect('/');
    }
}
