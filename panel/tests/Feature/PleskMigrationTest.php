<?php

namespace Tests\Feature;

use App\Jobs\PullSiteMigration;
use App\Livewire\Sites\SiteMigrate;
use App\Models\Customer;
use App\Models\Database;
use App\Models\DnsZone;
use App\Models\MailDomain;
use App\Models\Setting;
use App\Models\Site;
use App\Models\SiteMigration;
use App\Models\User;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Services\Mail\MailSettings;
use App\Services\Migrations\SiteMigrations;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\Support\FakeAgent;
use Tests\TestCase;

/**
 * 从另一台服务器迁移 → Plesk 服务器：面板通过 SSH 登录旧
 * 服务器，列出其订阅，将一个复制到此处并像 cPanel 账户那样
 * 迁移。Agent 的答案来自
 * tests/Fixtures/plesk-migration.json，该文件由 Agent 的测试从其
 * 虚构的 Plesk 服务器写入（订阅 cafe.com，包含
 * 附加域名 cafemenu.net、别名 cafe.net 和一个子域名）。
 */
class PleskMigrationTest extends TestCase
{
    use RefreshDatabase;

    private FakeAgent $agent;

    /** @var array<string, mixed> */
    private array $fixture;

    private const KEY = 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIC2Hc7l0hX9F2yTqkQH1z3ZbV1t0Zr2l1o2vYw0ZsB3K cpx-backup@new';

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->fixture = json_decode((string) file_get_contents(base_path('tests/Fixtures/plesk-migration.json')), true);
        $this->agent = new FakeAgent([
            'backup.status' => ['public_key' => self::KEY],
            'migrate.plesk.connect' => $this->fixture['connect'],
            'migrate.plesk.pull' => fn ($p) => ['source' => $p['source'], 'size' => 40960],
            'migrate.inspect' => [...$this->fixture['inspect'], 'free_backups' => 1 << 36, 'free_home' => 1 << 36],
            'migrate.convert' => $this->fixture['convert'],
            'migrate.discard' => ['discarded' => true],
            'backup.member.read' => function ($p) {
                $json = json_encode($this->fixture['meta'][$p['name']]);

                return ['data' => base64_encode($json), 'offset' => strlen($json), 'size' => strlen($json)];
            },
            'backup.restore' => fn ($p) => ['restored' => $p['parts'] ?? [], 'skipped' => []],
            'backup.delete' => ['deleted' => true],
            'backup.run.read' => ['data' => "▸ connecting to server plesk.oldserver.com\n", 'offset' => 48, 'size' => 48],
            'site.apply' => fn ($p) => ['uid' => 1001, 'home' => '/home/cafeweb', 'document_root' => '/home/cafeweb/web/'.($p['domain'] ?? '').'/public_html'],
            'php.versions' => ['7.4', '8.2', '8.4'],
            'mail.domain.apply' => ['dkim' => ['name' => 'cpx._domainkey', 'record' => 'v=DKIM1; k=rsa; p=abc']],
            'dns.zone.apply' => [],
        ]);
        $this->app->instance(AgentClient::class, $this->agent);
        Setting::put('databases.products', ['mysql' => 'mysql']);
        app(MailSettings::class)->saveServer(['state' => 'ready', 'setup_at' => now()->toIso8601String()]);
        $this->actingAs(User::factory()->create());
    }

    /**
     * 用密码连接并开始复制 cafe.com。
     */
    private function pull(): SiteMigration
    {
        Livewire::test(SiteMigrate::class)
            ->set('from', 'plesk')
            ->set('pleskHost', 'Plesk.OldSunucu.com')
            ->set('pleskAuth', 'password')
            ->set('pleskPassword', 'Old-Root-Password')
            ->call('connectPlesk')->assertHasNoErrors()->assertSet('error', null)
            ->set('pleskSubscription', 1)
            ->call('pullPlesk')->assertSet('error', null)->assertSet('pleskPassword', '');

        return SiteMigration::sole();
    }

    public function test_the_plesk_tab_shows_cpx_s_key_and_lists_the_subscriptions(): void
    {
        Livewire::test(SiteMigrate::class)
            ->set('from', 'plesk')
            ->assertSee('Plesk server')
            ->assertSee("echo '".self::KEY."' >> ~/.ssh/authorized_keys")
            ->set('pleskHost', '192.0.2.10')
            ->call('connectPlesk')->assertHasNoErrors()
            ->assertSee('cafe.com')->assertSee('workshop.net')->assertSee('cafeweb')
            ->assertSee($this->fixture['connect']['fingerprint'])
            ->assertSee('Plesk 18.0.63 · Ubuntu 22.04');

        // Cpx 自己的密钥：不会向 Agent 发送密码。
        $this->assertSame([['host' => '192.0.2.10', 'port' => 22, 'user' => 'root']], $this->agent->called('migrate.plesk.connect'));
    }

    public function test_the_server_s_address_is_checked_before_connecting(): void
    {
        Livewire::test(SiteMigrate::class)
            ->set('from', 'plesk')
            ->set('pleskHost', 'old server')
            ->set('pleskAuth', 'password')
            ->call('connectPlesk')
            ->assertHasErrors(['pleskHost', 'pleskPassword']);
        $this->assertSame([], $this->agent->called('migrate.plesk.connect'));
    }

    public function test_sign_in_problems_are_told_in_words(): void
    {
        foreach ([
            'the server refused the user name or password' => 'The server did not accept the user name or password.',
            "the server refused Cpx's key: add it to the user's ~/.ssh/authorized_keys" => 'The server did not accept Cpx\'s key.',
            'could not reach 192.0.2.10:22 over SSH: i/o timeout' => 'The server could not be reached over SSH.',
            'the server is not a Plesk server: /usr/local/psa/version is missing' => 'Plesk was not found on this server',
        ] as $agent => $words) {
            $this->agent->answers['migrate.plesk.connect'] = AgentException::rpcError('migrate.plesk.connect', -32000, $agent);
            $page = Livewire::test(SiteMigrate::class)->set('from', 'plesk')->set('pleskHost', '192.0.2.10')->call('connectPlesk');
            $this->assertStringStartsWith($words, (string) $page->get('error'));
        }
    }

    public function test_the_subscription_is_copied_then_read_and_the_password_forgotten(): void
    {
        $m = $this->pull();
        Queue::assertPushed(PullSiteMigration::class);
        $this->assertSame('pulling', $m->status);
        $this->assertSame('plesk', $m->source);
        $this->assertSame('Old-Root-Password', $m->secrets['ssh_password']);
        $this->assertSame(['host' => 'plesk.oldserver.com', 'user' => 'root', 'password' => 'Old-Root-Password'], array_intersect_key($this->agent->called('migrate.plesk.connect')[0], ['host' => 1, 'user' => 1, 'password' => 1]));

        // 页面会跟随复制进度。
        Livewire::withQueryParams(['migration' => $m->id])->test(SiteMigrate::class)
            ->assertSee("Copying from Plesk")->assertSee('Copying the subscription from the Plesk server')
            ->assertDontSee('Converting the archive into Cpx backups');

        (new PullSiteMigration($m))->handle(app(SiteMigrations::class));
        $m->refresh();

        $pull = $this->agent->called('migrate.plesk.pull')[0];
        $this->assertSame(1, $pull['subscription']);
        $this->assertSame('Old-Root-Password', $pull['password']);
        $this->assertSame($this->fixture['connect']['host_key'], $pull['host_key']);
        $this->assertSame($m->upload, $pull['source']);
        $this->assertSame([['source' => $m->upload]], $this->agent->called('migrate.inspect'));
        $this->assertSame(SiteMigration::READY, $m->status);
        $this->assertNull($m->secrets, 'the password is gone once the copy is here');
        $this->assertSame('cafeweb', $m->plan['user']);

        Livewire::withQueryParams(['migration' => $m->id])->test(SiteMigrate::class)
            ->assertSet('account', 'cafe')
            ->assertSet('sites', ['cafe.com', 'cafemenu.net'])
            ->assertSet('customerEmail', 'mehmet@cafe.com')
            ->assertSee('What the subscription holds')
            ->assertSee('cafe.net')->assertSee('blog.cafe.com')
            ->assertSee('The domain oldcafe.com has no web hosting in Plesk')
            ->assertSee('The database cafe_rapor is on another database server')
            ->assertSee('httpdocs/wp-config.php names the old server\'s /var/www/vhosts/ path')
            ->assertSee('The mail of the alias cafe.net does not move');
    }

    public function test_a_failed_copy_is_reported_and_the_password_forgotten(): void
    {
        $m = $this->pull();
        $this->agent->answers['migrate.plesk.pull'] = AgentException::rpcError('migrate.plesk.pull', -32000, 'there is not enough free disk space to copy the subscription: 1.3 GB needed');

        app(SiteMigrations::class)->pull($m);
        $m->refresh();

        $this->assertSame('failed', $m->status);
        $this->assertNull($m->secrets);
        $this->assertSame('There is not enough free disk space to copy the subscription to this server.', $m->error);
        $this->assertSame([], $this->agent->called('migrate.inspect'));
        Livewire::withQueryParams(['migration' => $m->id])->test(SiteMigrate::class)
            ->assertSee('There is not enough free disk space to copy the subscription to this server.');
    }

    public function test_the_subscription_moves_with_its_sites_databases_mail_and_dns(): void
    {
        $m = $this->pull();
        app(SiteMigrations::class)->pull($m);
        $m->refresh();

        Livewire::withQueryParams(['migration' => $m->id])->test(SiteMigrate::class)
            ->set('customerName', 'Mehmet Demir')
            ->call('confirmStart')->assertHasNoErrors()
            ->call('start')->assertHasNoErrors()->assertSet('error', null);
        $m->refresh();
        $this->assertSame('queued', $m->status);
        $this->assertSame(1, $m->options['plesk']['subscription'], 'the copy is still known after the choices');

        app(SiteMigrations::class)->run($m);
        $m->refresh();

        $this->assertSame('succeeded', $m->status, json_encode($m->result));
        // 来自主域名的短名称，而不是 Plesk 的。
        $this->assertSame('cafe', $this->agent->called('migrate.convert')[0]['account']);
        $this->assertSame('cafe', $m->options['account']);
        $this->assertSame('cafe', Customer::where('email', 'mehmet@cafe.com')->value('username'));
        $this->assertStringStartsWith('pl-', $this->agent->called('migrate.convert')[0]['source']);

        $main = Site::where('domain', 'cafe.com')->sole();
        $this->assertSame('8.2', $main->php_version);
        $this->assertSame(['www.cafe.com', 'cafe.net', 'www.cafe.net'], $main->aliases);
        $menu = Site::where('domain', 'cafemenu.net')->sole();
        $this->assertSame(['www.cafemenu.net', 'cafemenu.com', 'www.cafemenu.com'], $menu->aliases);
        $this->assertSame(['cafe_wp'], Database::where('site_id', $main->id)->pluck('name')->all());
        $this->assertSame(['cafemenu_db'], Database::where('site_id', $menu->id)->pluck('name')->all());
        $this->assertSame(['info'], MailDomain::where('name', 'cafe.com')->sole()->mailboxes()->pluck('name')->all());

        $records = DnsZone::where('name', 'cafe.com')->sole()->records()->get()->map(fn ($r) => $r->name.' '.$r->type.' '.$r->content)->all();
        $this->assertContains('orders CNAME cafe.myshopify.com.', $records);
        $this->assertContains('@ CAA 0 issue "letsencrypt.org"', $records);
        $this->assertNotNull(DnsZone::where('name', 'cafe.net')->where('site_id', $main->id)->first(), 'the alias keeps its zone');
        $this->assertSame('cafe_wpu', $m->secrets['databases'][0]['name']);
        $this->assertSame([['source' => $this->agent->called('migrate.convert')[0]['source']]], $this->agent->called('migrate.discard'), 'the copy is removed once everything came');

        Livewire::withQueryParams(['migration' => $m->id])->test(SiteMigrate::class)
            ->assertSee('Move report')
            ->assertSee('The subscription on the old server was not touched')
            ->assertSee('cafe_tasarim');
    }

    public function test_databases_from_site_settings_and_failed_reads_are_told_in_words(): void
    {
        $this->assertSame(
            'The database cafe_orders is not this subscription\'s in Plesk, but the site\'s settings file (.env or wp-config.php) uses it, so it moves too.',
            SiteMigrations::noteText(['code' => 'plesk-unlisted-database', 'subject' => 'cafe_orders']),
        );
        $this->assertSame(
            'The site\'s settings file names the database cafe_old, but it is not on the old server; it does not move.',
            SiteMigrations::noteText(['code' => 'plesk-missing-database', 'subject' => 'cafe_old']),
        );
        $this->assertSame(
            'Could not be read from Plesk, so this part may be incomplete: The databases: ERROR 1146',
            SiteMigrations::noteText(['code' => 'plesk-read-failed', 'subject' => 'The databases: ERROR 1146']),
        );

        app()->setLocale('en');
        $this->assertSame(
            'Could not be read from Plesk, so this part may be incomplete: The databases: ERROR 1146',
            SiteMigrations::noteText(['code' => 'plesk-read-failed', 'subject' => 'The databases: ERROR 1146']),
        );
    }

    public function test_the_account_name_can_be_changed_before_the_move(): void
    {
        $m = $this->pull();
        app(SiteMigrations::class)->pull($m);
        $m->refresh();

        $page = Livewire::withQueryParams(['migration' => $m->id])->test(SiteMigrate::class)
            ->assertSet('account', 'cafe')
            ->assertSee("Name in Plesk:");
        foreach (['Cafe' => 'regex', '1cafe' => 'regex', 'root' => 'not_in', '' => 'required'] as $bad => $rule) {
            $page->set('account', $bad)->call('confirmStart')->assertHasErrors(['account' => $rule]);
        }
        $page->set('account', 'cafeweb2')->set('customerName', 'Mehmet Demir')
            ->call('confirmStart')->assertHasNoErrors()
            ->call('start')->assertHasNoErrors()->assertSet('error', null);
        $m->refresh();
        $this->assertSame('cafeweb2', $m->options['account']);
        $this->assertSame('cafeweb2', $m->account());

        app(SiteMigrations::class)->run($m);
        $this->assertSame('cafeweb2', $this->agent->called('migrate.convert')[0]['account']);
    }
}
