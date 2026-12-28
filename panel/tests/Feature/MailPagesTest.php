<?php

namespace Tests\Feature;

use App\Enums\MailDomainStatus;
use App\Jobs\DeleteMailDomain;
use App\Jobs\PurgeMailbox;
use App\Jobs\SetupMailServer;
use App\Jobs\SyncMailDomain;
use App\Livewire\Mail\MailDomainShow;
use App\Livewire\Mail\MailIndex;
use App\Livewire\Mail\MailSettingsPage;
use App\Livewire\Sites\SiteMail;
use App\Models\Customer;
use App\Models\DnsZone;
use App\Models\Mailbox;
use App\Models\MailDomain;
use App\Models\Setting;
use App\Models\Site;
use App\Models\User;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Services\Customers\Customers;
use App\Services\Mail\MailDns;
use App\Services\Mail\MailDomains;
use App\Services\Mail\MailPassword;
use App\Services\Mail\MailSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Mockery;
use Mockery\MockInterface;
use Tests\TestCase;

class MailPagesTest extends TestCase
{
    use RefreshDatabase;

    private MockInterface $agent;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::factory()->create());
        Queue::fake();
        Setting::put('dns.ipv4', '203.0.113.10');
        Setting::put('mail.hostname', 'mail.example.net');
        app(MailSettings::class)->saveServer(['state' => 'ready', 'setup_at' => now()->toIso8601String(), 'webmail_url' => 'https://mail.example.net/', 'certificate' => '']);
        $this->agent = Mockery::mock(AgentClient::class);
        $this->agent->shouldReceive('call')->with('mail.status')->andReturn(['installed' => true, 'configured' => true, 'running' => true, 'services' => ['postfix' => true]])->byDefault();
        $this->agent->shouldReceive('call')->with('mail.usage', Mockery::any())->andReturn(['mailboxes' => []])->byDefault();
        $this->app->instance(AgentClient::class, $this->agent);
    }

    private function domain(string $name = 'coffee.example.com'): MailDomain
    {
        return MailDomain::factory()->create(['name' => $name]);
    }

    private function show(MailDomain $domain)
    {
        return Livewire::test(MailDomainShow::class, ['domain' => $domain->id]);
    }

    public function test_list_shows_domains_with_their_mailboxes(): void
    {
        $domain = $this->domain();
        Mailbox::factory()->for($domain, 'domain')->count(2)->create(['quota_mb' => 1024, 'usage_bytes' => 3 * 1048576]);

        $this->get('/mail')
            ->assertOk()
            ->assertSee('coffee.example.com')
            ->assertSee('6 MB / 2 GB')
            ->assertSee('DNS is elsewhere')
            ->assertSee('Mail on')
            ->assertDontSee('The mail server is not installed');
    }

    public function test_list_offers_setup_when_the_server_is_missing(): void
    {
        Setting::put('mail.server', []);
        $this->agent->shouldReceive('call')->with('mail.status')->andReturn(['installed' => false, 'configured' => false, 'running' => false]);

        Livewire::test(MailIndex::class)
            ->assertSet('server.state', 'missing')
            ->assertSee('Install the mail server')
            ->call('setupServer')
            ->assertSet('server.state', 'installing');

        Queue::assertPushed(SetupMailServer::class);
    }

    public function test_setup_needs_a_server_name_first(): void
    {
        Setting::put('mail.hostname', null);

        Livewire::test(MailIndex::class)
            ->assertSet('server.state', 'nohostname')
            ->call('setupServer')
            ->assertRedirect(route('mail.settings'));

        Queue::assertNotPushed(SetupMailServer::class);
    }

    public function test_turns_mail_on_for_a_domain(): void
    {
        $site = Site::factory()->create(['domain' => 'coffee.example.com']);

        Livewire::test(MailIndex::class)
            ->call('openEnable')
            ->set('domain', 'Coffee.com')
            ->call('enable')
            ->assertHasNoErrors()
            ->assertDispatched('toast');

        $domain = MailDomain::where('name', 'coffee.example.com')->first();
        $this->assertSame($site->id, $domain->site_id);
        $this->assertSame(MailDomainStatus::Syncing, $domain->status);
        Queue::assertPushed(SyncMailDomain::class);

        Livewire::test(MailIndex::class)->set('domain', 'coffee.example.com')->call('enable')->assertHasErrors('domain');
        Livewire::test(MailIndex::class)->set('domain', 'mail.example.net')->call('enable')->assertHasErrors('domain');
        Livewire::test(MailIndex::class)->set('domain', 'invalid')->call('enable')->assertHasErrors('domain');
    }

    public function test_site_page_link_opens_the_form_prefilled(): void
    {
        $this->get('/mail?ac=coffee.example.com')->assertOk();
        Livewire::withQueryParams(['enable' => 'coffee.example.com'])->test(MailIndex::class)
            ->assertSet('enabling', true)
            ->assertSet('domain', 'coffee.example.com');
    }

    public function test_detail_page_lists_mailboxes(): void
    {
        $domain = $this->domain();
        Mailbox::factory()->for($domain, 'domain')->create(['name' => 'orders', 'forward_to' => ['boss@gmail.com'],
            'autoreply' => ['enabled' => true, 'subject' => 'x', 'body' => 'y', 'until' => '']]);

        $this->get('/mail/'.$domain->id)
            ->assertOk()
            ->assertSee('orders')
            ->assertSee('boss@gmail.com')
            ->assertSee('On')
            ->assertSee(route('mail.webmail', Mailbox::first()));
    }

    public function test_creates_a_mailbox(): void
    {
        $domain = $this->domain();

        $component = $this->show($domain)->call('openCreate');
        $this->assertNull(MailPassword::weakness($component->get('mbPassword')));
        $component->assertSet('mbQuota', 1024)
            ->set('mbName', 'Orders')
            ->set('mbPassword', 'Coffee-cup-7')
            ->set('mbQuota', 5120)
            ->call('saveMailbox')
            ->assertHasNoErrors()
            ->assertSet('editingMailbox', false)
            ->assertDispatched('toast');

        $mailbox = $domain->mailboxes()->first();
        $this->assertSame('orders', $mailbox->name);
        $this->assertSame(5120, $mailbox->quota_mb);
        $this->assertTrue(MailPassword::verify('Coffee-cup-7', $mailbox->password_hash));
        $this->assertStringNotContainsString('Coffee-cup-7', json_encode(Mailbox::first()->getAttributes()));
        Queue::assertPushed(SyncMailDomain::class);
    }

    public function test_rejects_bad_mailboxes(): void
    {
        $domain = $this->domain();
        Mailbox::factory()->for($domain, 'domain')->create(['name' => 'ali']);
        Mailbox::factory()->for($domain, 'domain')->create(['name' => 'old'])->delete();
        $domain->forwarders()->create(['name' => 'sales', 'destinations' => ['ali@coffee.example.com']]);

        foreach ([
            ['ali', 'Coffee-cup-7', 'already has a mailbox'],
            ['old', 'Coffee-cup-7', 'was just deleted'],
            ['sales', 'Coffee-cup-7', 'forwarder'],
            ['-ali', 'Coffee-cup-7', 'lowercase letters'],
            ['jane', 'short1', 'at least 8'],
            ['jane', 'Jane-2026', 'must not contain the email address'],
        ] as [$name, $password, $message]) {
            $c = $this->show($domain)->call('openCreate')->set('mbName', $name)->set('mbPassword', $password)->call('saveMailbox');
            $errors = $c->errors()->all();
            $this->assertNotEmpty($errors, "{$name} / {$password}");
            $this->assertStringContainsString($message, implode(' ', $errors));
        }
        $this->assertSame(1, $domain->mailboxes()->count());
    }

    public function test_edits_a_mailbox_and_undoes_it(): void
    {
        $domain = $this->domain();
        $mailbox = Mailbox::factory()->for($domain, 'domain')->create(['name' => 'ali']);
        $hash = $mailbox->password_hash;

        $component = $this->show($domain)
            ->call('openEdit', $mailbox->id)
            ->assertSet('mbName', 'ali')
            ->set('mbPassword', '')
            ->set('mbQuota', 0)
            ->set('mbForward', "ali@gmail.com, ALI@hotmail.com\n")
            ->set('mbKeepCopy', false)
            ->set('mbAutoreply', true)
            ->set('mbSubject', 'I am on leave')
            ->set('mbBody', 'I am back on Monday.')
            ->set('mbUntil', now()->addDays(3)->toDateString())
            ->call('saveMailbox')
            ->assertHasNoErrors();

        $mailbox->refresh();
        $this->assertSame($hash, $mailbox->password_hash, 'an empty password keeps the old one');
        $this->assertSame(0, $mailbox->quota_mb);
        $this->assertSame(['ali@gmail.com', 'ali@hotmail.com'], $mailbox->forward_to);
        $this->assertFalse($mailbox->keep_copy);
        $this->assertTrue($mailbox->autoreplyActive());

        $token = collect($component->effects['dispatches'])->firstWhere('name', 'toast')['params']['undo']['args'][0];
        $component->call('undoEdit', $token);
        $mailbox->refresh();
        $this->assertSame(1024, $mailbox->quota_mb);
        $this->assertSame([], $mailbox->forward_to);
        $this->assertFalse($mailbox->autoreplyActive());

        $this->show($domain)->call('openEdit', $mailbox->id)->set('mbForward', 'ali@coffee.example.com')->call('saveMailbox')->assertHasErrors('mbForward');
        $this->show($domain)->call('openEdit', $mailbox->id)->set('mbAutoreply', true)->set('mbBody', '')->call('saveMailbox')->assertHasErrors('mbBody');
        $this->show($domain)->call('openEdit', $mailbox->id)->set('mbPassword', 'New-password-9')->call('saveMailbox')->assertHasNoErrors();
        $this->assertTrue(MailPassword::verify('New-password-9', $mailbox->fresh()->password_hash));
    }

    public function test_deletes_mailboxes_with_undo(): void
    {
        $domain = $this->domain();
        $ali = Mailbox::factory()->for($domain, 'domain')->create(['name' => 'ali']);
        $veli = Mailbox::factory()->for($domain, 'domain')->create(['name' => 'veli']);

        $component = $this->show($domain)
            ->set('selected', [$ali->id, $veli->id])
            ->call('deleteSelected')
            ->assertSet('selected', []);

        $this->assertSame(0, $domain->mailboxes()->count());
        Queue::assertPushed(PurgeMailbox::class, 2);
        $ids = collect($component->effects['dispatches'])->firstWhere('name', 'toast')['params']['undo']['args'][0];

        $component->call('undoDelete', $ids);
        $this->assertSame(2, $domain->mailboxes()->count());
    }

    public function test_forwarders_and_catch_all(): void
    {
        $domain = $this->domain();
        Mailbox::factory()->for($domain, 'domain')->create(['name' => 'ali']);

        $this->show($domain)->call('openForwarder')->set('fwName', 'sales')->set('fwTo', "ali@coffee.example.com\naccounting@gmail.com")->call('saveForwarder')->assertHasNoErrors();
        $this->show($domain)->call('openForwarder')->set('fwCatchAll', true)->set('fwTo', 'ali@coffee.example.com')->call('saveForwarder')->assertHasNoErrors();
        $this->show($domain)->call('openForwarder')->set('fwName', 'ali')->set('fwTo', 'x@y.com')->call('saveForwarder')->assertHasErrors('fwName');
        $this->show($domain)->call('openForwarder')->set('fwName', 'bos')->set('fwTo', '')->call('saveForwarder')->assertHasErrors('fwTo');
        $this->show($domain)->call('openForwarder')->set('fwName', 'bad')->set('fwTo', 'not-an-address')->call('saveForwarder')->assertHasErrors('fwTo');

        $spec = $domain->fresh()->agentSpec();
        $this->assertSame([['name' => 'sales', 'to' => ['ali@coffee.example.com', 'accounting@gmail.com']]], $spec['aliases']);
        $this->assertSame(['ali@coffee.example.com'], $spec['catch_all']);

        $satis = $domain->forwarders()->where('name', 'sales')->first();
        $component = $this->show($domain)->call('deleteForwarder', $satis->id);
        $this->assertFalse($domain->forwarders()->where('name', 'sales')->exists());
        $args = collect($component->effects['dispatches'])->firstWhere('name', 'toast')['params']['undo']['args'];
        $component->call('undoForwarder', ...$args);
        $this->assertSame(['ali@coffee.example.com', 'accounting@gmail.com'], $domain->forwarders()->where('name', 'sales')->first()->destinations);

        $this->get('/mail/'.$domain->id.'?tab=forwarders')->assertOk()->assertSee('all unknown addresses')->assertSee('accounting@gmail.com');
    }

    public function test_settings_tab_shows_dns_records_and_writes_them(): void
    {
        $zone = DnsZone::factory()->withRecords()->create(['name' => 'coffee.example.com']);
        $domain = $this->domain();

        $this->get('/mail/'.$domain->id.'?tab=settings')
            ->assertOk()
            ->assertSee('v=spf1 a mx ip4:203.0.113.10 ~all')
            ->assertSee('Missing')
            ->assertSee('Write the recommended records')
            ->assertSee('mail.example.net · 993 · SSL/TLS');

        $this->show($domain)->set('tab', 'settings')->call('fixDns')->assertDispatched('toast');
        $this->assertTrue($zone->records()->where('type', 'MX')->exists());
        $this->get('/mail/'.$domain->id.'?tab=settings')->assertSee('Written')->assertDontSee('Write the recommended records');

        $this->show($domain)->set('tab', 'settings')->set('spamFilter', false)->call('saveSettings');
        $this->assertFalse($domain->fresh()->spam_filter);
    }

    public function test_turns_mail_off_with_undo(): void
    {
        $zone = DnsZone::factory()->withRecords()->create(['name' => 'coffee.example.com']);
        $domain = $this->domain();
        app(MailDns::class)->apply($domain);

        $component = $this->show($domain)->set('tab', 'settings')->call('disable');

        $this->assertSame(MailDomainStatus::Deleting, $domain->fresh()->status);
        $this->assertFalse($zone->records()->where('type', 'MX')->exists());
        Queue::assertPushed(DeleteMailDomain::class, fn ($job) => ! $job->purge);
        $this->get('/mail/'.$domain->id)->assertSee('Email turned off');

        $component->call('undoDisable');
        $this->assertSame(MailDomainStatus::Syncing, $domain->fresh()->status);
        Queue::assertPushed(SyncMailDomain::class);
    }

    public function test_webmail_opens_with_a_one_time_link(): void
    {
        $mailbox = Mailbox::factory()->for($this->domain(), 'domain')->create(['name' => 'ali']);
        $this->agent->shouldReceive('call')->once()->with('mail.webmail.login', ['address' => 'ali@coffee.example.com'], 120.0)
            ->andReturn(['url' => 'https://mail.example.net/?_task=login&_action=cpx-sso&_token=abc', 'expires' => now()->addMinute()->toIso8601String()]);

        $this->get(route('mail.webmail', $mailbox))->assertRedirect('https://mail.example.net/?_task=login&_action=cpx-sso&_token=abc');
    }

    public function test_webmail_failure_returns_to_the_domain(): void
    {
        $mailbox = Mailbox::factory()->for($this->domain(), 'domain')->create(['name' => 'ali']);
        $this->agent->shouldReceive('call')->with('mail.webmail.login', Mockery::any(), Mockery::any())
            ->andThrow(AgentException::rpcError('mail.webmail.login', -32002, 'the mail server is not set up yet'));

        $this->get(route('mail.webmail', $mailbox))
            ->assertRedirect(route('mail.show', $mailbox->mail_domain_id))
            ->assertSessionHas('toast');

        Setting::put('mail.webmail', false);
        $this->get(route('mail.webmail', $mailbox))->assertSessionHas('toast', 'Webmail is off. You can turn it on in Email settings.');
    }

    public function test_settings_page_saves_and_reconfigures_the_server(): void
    {
        $this->get('/mail/settings')->assertOk()->assertSee('mail.example.net')->assertSee('self-signed');

        Livewire::test(MailSettingsPage::class)
            ->set('hostname', 'posta.example.net')
            ->set('hourlyLimit', 100)
            ->set('defaultQuota', 5120)
            ->set('auto', false)
            ->call('save')
            ->assertHasNoErrors()
            ->assertDispatched('toast');

        $settings = app(MailSettings::class);
        $this->assertSame('posta.example.net', $settings->hostname());
        $this->assertSame(100, $settings->hourlyLimit());
        $this->assertSame(5120, $settings->defaultQuotaMb());
        $this->assertFalse($settings->autoEnable());
        Queue::assertPushed(SetupMailServer::class);
    }

    public function test_settings_page_chooses_the_webmail(): void
    {
        $this->get('/mail/settings')->assertOk()->assertSee('Roundcube')->assertSee('SnappyMail');
        Livewire::test(MailSettingsPage::class)->assertSet('webmail', 'roundcube')
            ->set('webmail', 'snappymail')
            ->call('save')
            ->assertHasNoErrors();
        $settings = app(MailSettings::class);
        $this->assertTrue($settings->webmail());
        $this->assertSame('snappymail', $settings->webmailApp());
        Queue::assertPushed(SetupMailServer::class, 1);

        // 关闭后，该选择会被保留以便再次开启。（该任务
        // 是唯一的：新的 fake 可以再次将它排队。）
        Queue::fake();
        $settings->saveServer(['state' => 'ready', 'webmail_app' => 'snappymail']);
        Livewire::test(MailSettingsPage::class)->assertSet('webmail', 'snappymail')
            ->set('webmail', 'off')
            ->call('save');
        $this->assertFalse($settings->webmail());
        $this->assertSame('snappymail', $settings->webmailApp());
        Queue::assertPushed(SetupMailServer::class, 1);
        Livewire::test(MailSettingsPage::class)->assertSet('webmail', 'off');

        // 再次保存相同的选择不会重新配置服务器。
        Queue::fake();
        $settings->saveServer(['state' => 'ready']);
        Livewire::test(MailSettingsPage::class)->call('save');
        Queue::assertNotPushed(SetupMailServer::class);

        Livewire::test(MailSettingsPage::class)->set('webmail', 'horde')->call('save')->assertHasErrors('webmail');
    }

    public function test_settings_page_rejects_names_in_use(): void
    {
        Setting::put('panel.hostname', 'panel.example.net');
        Site::factory()->create(['domain' => 'coffee.example.com']);

        Livewire::test(MailSettingsPage::class)->set('hostname', 'panel.example.net')->call('save')->assertHasErrors('hostname');
        Livewire::test(MailSettingsPage::class)->set('hostname', 'coffee.example.com')->call('save')->assertHasErrors('hostname');
        Livewire::test(MailSettingsPage::class)->set('hostname', 'cpx')->call('save')->assertHasErrors('hostname');
        Livewire::test(MailSettingsPage::class)->set('hourlyLimit', -1)->call('save')->assertHasErrors('hourlyLimit');
        Queue::assertNotPushed(SetupMailServer::class);
    }

    public function test_site_page_links_to_its_mail(): void
    {
        $site = Site::factory()->create(['domain' => 'coffee.example.com']);
        $this->get('/sites/'.$site->id)->assertOk()->assertSee('Email off')->assertSee('Turn on email')->assertSee(route('sites.mail', $site), false);

        $domain = $this->domain();
        Mailbox::factory()->for($domain, 'domain')->create();
        $this->get('/sites/'.$site->id)->assertOk()->assertSee('1 mailbox')->assertSee(route('sites.mail', $site))
            ->assertSee(route('sites.mail', ['site' => $site, 'tab' => 'forwarders']), false)->assertSee('https://mail.example.net/');
    }

    public function test_mail_is_turned_on_inside_the_site(): void
    {
        $site = Site::factory()->create(['domain' => 'coffee.example.com']);
        $this->get(route('sites.mail', $site))->assertOk()->assertSee('Email is off for')->assertSee('Turn on email');

        $page = Livewire::test(SiteMail::class, ['site' => $site->id])->call('enable')->assertDispatched('toast');
        $domain = MailDomain::where('name', 'coffee.example.com')->sole();
        $this->assertSame($site->id, $domain->site_id);
        Queue::assertPushed(SyncMailDomain::class);

        // 从通知中撤销会再次将它关闭。
        $page->call('undoEnable', $domain->id);
        $this->assertSame(MailDomainStatus::Deleting, $domain->fresh()->status);
    }

    public function test_site_mail_page_manages_the_mailboxes_in_place(): void
    {
        $site = Site::factory()->create(['domain' => 'coffee.example.com', 'aliases' => ['coffee.com']]);
        $domain = MailDomain::factory()->create(['name' => 'coffee.example.com', 'site_id' => $site->id]);
        Mailbox::factory()->for($domain, 'domain')->create(['name' => 'orders']);

        $this->get(route('sites.mail', $site))->assertOk()
            ->assertSee('orders')->assertSee('Create mailbox')->assertSee('Site sections')
            // 邮件列表自身的标题在站点内会被省略。
            ->assertDontSee('Manage this domain\'s mailboxes, forwarders and mail settings.')
            ->assertSee(route('mail.index', ['enable' => 'coffee.com']), false);

        // 在站点内关闭邮件会返回站点的邮件页面。
        Livewire::test(MailDomainShow::class, ['domain' => $domain->id, 'siteId' => $site->id])
            ->tap(fn () => $domain->delete())
            ->call('refreshStatus')
            ->assertRedirect(route('sites.mail', $site));
    }

    public function test_site_mail_follows_the_package_and_the_owner(): void
    {
        $customer = Customer::factory()->withLogin()->create();
        $customer->package->update(['allow_mail' => false]);
        $site = Site::factory()->for(app(Customers::class)->account($customer))->create(['domain' => 'coffee.example.com']);
        $other = Site::factory()->create(['domain' => 'other.com']);

        $this->actingAs($customer->user);
        $this->get(route('sites.mail', $site))->assertForbidden();
        $this->get(route('sites.show', $site))->assertOk()->assertDontSee(route('sites.mail', $site));

        $customer->package->update(['allow_mail' => true]);
        $this->actingAs($customer->user->fresh());
        $this->get(route('sites.mail', $site))->assertOk();
        $this->get(route('sites.mail', $other))->assertNotFound();
    }

    public function test_new_sites_get_mail_once_the_server_is_set_up(): void
    {
        $site = Site::factory()->create(['domain' => 'coffee.example.com']);
        app(MailDomains::class)->forSite($site);
        $this->assertTrue(MailDomain::where('name', 'coffee.example.com')->where('site_id', $site->id)->exists());

        Setting::put('mail.auto', false);
        $other = Site::factory()->create(['domain' => 'tea.com']);
        app(MailDomains::class)->forSite($other);
        $this->assertFalse(MailDomain::where('name', 'tea.com')->exists());
    }
}
