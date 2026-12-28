<?php

namespace Tests\Feature;

use App\Enums\CertificateStatus;
use App\Jobs\DeleteSite;
use App\Jobs\IssueCertificate;
use App\Livewire\Sites\SiteDirectives;
use App\Livewire\Sites\SiteDomainList;
use App\Livewire\Sites\SiteErrorPages;
use App\Models\Certificate;
use App\Models\Customer;
use App\Models\DnsZone;
use App\Models\Package;
use App\Models\Setting;
use App\Models\Site;
use App\Models\SiteRedirect;
use App\Models\Subdomain;
use App\Models\User;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Services\Customers\Customers;
use App\Services\Customers\Quotas;
use App\Services\Dns\DnsSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\Support\FakeAgent;
use Tests\TestCase;

/**
 * 域名：子域名、附加域名和重定向会立即写入
 * 服务器，其区域在本机时会获得 DNS 记录，并加入
 * 站点的证书；错误页面和指令会先由
 * Web 服务器测试。每项更改都可撤销；客户受其
 * 套餐限制。
 */
class SiteDomainsTest extends TestCase
{
    use RefreshDatabase;

    private FakeAgent $agent;

    private Site $site;

    private DnsZone $zone;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        config(['cpx.ssl.check_dns' => false]);
        app(DnsSettings::class)->save(['ipv4' => '203.0.113.10']);
        $this->agent = new FakeAgent([
            'site.apply' => fn ($p) => ['document_root' => '/home/coffee/web/'.$p['domain'].'/public_html', 'changed' => true],
        ]);
        $this->app->instance(AgentClient::class, $this->agent);
        $this->site = Site::factory()->create(['domain' => 'coffee.example.com', 'aliases' => ['www.coffee.example.com'], 'php_version' => '8.4', 'document_root' => '/home/coffee/web/coffee.example.com/public_html']);
        $this->site->systemUser->update(['name' => 'coffee']);
        $this->zone = DnsZone::factory()->withRecords()->create(['name' => 'coffee.example.com', 'site_id' => $this->site->id]);
        Certificate::factory()->inUseBy($this->site)->create();
        $this->actingAs(User::factory()->create());
    }

    private function lastSpec(): array
    {
        return collect($this->agent->called('site.apply'))->last();
    }

    public function test_the_site_page_opens_the_domain_tools(): void
    {
        Subdomain::create(['site_id' => $this->site->id, 'name' => 'blog.coffee.example.com', 'web_root' => 'subdomains/blog']);
        $this->get(route('sites.show', $this->site))->assertOk()
            ->assertSee(route('sites.domains', $this->site))
            ->assertSee('1 subdomain')
            ->assertSee(route('sites.logs', $this->site))
            ->assertSee(route('sites.errors', $this->site))
            ->assertSee(route('sites.directives', $this->site));
        $this->get(route('sites.domains', $this->site))->assertOk()
            ->assertSee('Subdomains')->assertSee('blog.coffee.example.com')->assertSee('subdomains/blog');
        $this->get(route('sites.domains', ['site' => $this->site, 'tab' => 'aliases']))->assertOk()->assertSee('www.coffee.example.com')->assertSee('HTTPS');
    }

    public function test_a_subdomain_goes_live_with_dns_and_joins_the_certificate(): void
    {
        $page = Livewire::test(SiteDomainList::class, ['site' => $this->site->id])
            ->call('openSubdomain')
            ->set('label', 'blog/../x')
            ->call('saveSubdomain')
            ->assertHasErrors('label')
            ->set('label', 'www')
            ->call('saveSubdomain')
            ->assertHasErrors('label')
            ->assertSee('domain alias')
            ->set('label', 'Blog')
            ->call('saveSubdomain')
            ->assertHasNoErrors()
            ->assertDispatched('toast', message: 'blog.coffee.example.com added.');

        $sub = Subdomain::where('name', 'blog.coffee.example.com')->sole();
        $this->assertSame('subdomains/blog', $sub->web_root);
        $this->assertSame([['name' => 'blog.coffee.example.com', 'web_root' => 'subdomains/blog']], $this->lastSpec()['subdomains']);
        // 它在站点区域中的地址记录，以及一个覆盖它的
        // 证书请求。
        $this->assertTrue($this->zone->records()->where('name', 'blog')->where('type', 'A')->where('content', '203.0.113.10')->exists());
        Queue::assertPushed(IssueCertificate::class, fn ($job) => $job->auto && $job->certificate->is($this->site->certificate));
        $this->assertContains('blog.coffee.example.com', $this->site->fresh()->hostnames());

        // 位于主站点内，或使用其自行选择的文件夹。
        $page->call('openSubdomain')->set('label', 'shop')->set('rootMode', 'inside')->call('saveSubdomain')->assertHasNoErrors();
        $this->assertSame('public_html/shop', Subdomain::where('name', 'shop.coffee.example.com')->value('web_root'));
        $page->call('openSubdomain')->set('label', 'api')->set('rootMode', 'custom')->set('customRoot', '../etc')->call('saveSubdomain')->assertHasErrors('customRoot')
            ->set('customRoot', 'logs')->call('saveSubdomain')->assertHasErrors('customRoot')
            ->set('customRoot', 'laravel/current/public')->call('saveSubdomain')->assertHasNoErrors();

        // 撤销会连同其 DNS 记录一起移除。
        $page->call('undoAdd', 'subdomain', $sub->id)->assertDispatched('toast', message: 'The added name was taken back.');
        $this->assertNull(Subdomain::find($sub->id));
        $this->assertFalse($this->zone->records()->where('name', 'blog')->exists());
        $this->assertNotContains('blog.coffee.example.com', array_column($this->lastSpec()['subdomains'], 'name'));
    }

    public function test_a_refused_change_is_rolled_back_with_the_servers_words(): void
    {
        $this->agent->answers['site.apply'] = AgentException::rpcError('site.apply', AgentException::CONFIG_REJECTED, 'nginx rejected the configuration: nginx: [emerg] conflicting parameter');
        Livewire::test(SiteDomainList::class, ['site' => $this->site->id])
            ->call('openSubdomain')->set('label', 'blog')->call('saveSubdomain')
            ->assertHasErrors('label')
            ->assertSee('Nginx did not accept the configuration; nothing changed: nginx: [emerg] conflicting parameter');
        $this->assertSame(0, Subdomain::count());
        $this->assertFalse($this->zone->records()->where('name', 'blog')->exists());
    }

    public function test_an_additional_domain_gets_a_zone_of_its_own_and_comes_back_after_undo(): void
    {
        $page = Livewire::test(SiteDomainList::class, ['site' => $this->site->id])
            ->call('switchTab', 'aliases')
            ->call('openAlias')
            ->set('aliasName', 'Coffee.NET')
            ->assertSee('Create a DNS zone for this domain')
            ->call('saveAlias')
            ->assertHasNoErrors()
            ->assertDispatched('toast', message: 'coffee.net now opens the coffee.example.com site.');

        $this->assertSame(['www.coffee.example.com', 'coffee.net'], $this->site->fresh()->aliases);
        $this->assertSame(['www.coffee.example.com', 'coffee.net'], $this->lastSpec()['aliases']);
        $zone = DnsZone::where('name', 'coffee.net')->sole();
        $this->assertSame($this->site->id, $zone->site_id);

        // 本机区域内的别名会在那里获得记录。
        $page->call('openAlias')->set('aliasName', 'shop.coffee.example.com')->call('saveAlias')->assertHasNoErrors();
        $this->assertTrue($this->zone->records()->where('name', 'shop')->where('type', 'A')->exists());
        $this->assertSame(0, DnsZone::where('name', 'shop.coffee.example.com')->count());

        // 已被占用的名称会被拒绝，无论归谁所有。
        $other = Site::factory()->create(['domain' => 'tea.com']);
        $page->call('openAlias')->set('aliasName', 'tea.com')->call('saveAlias')->assertHasErrors('aliasName')->assertSee('is already a site');

        // 移除会保留区域（它可能承载邮件）且可撤销。
        $page->call('confirmRemove', 'alias', 'coffee.net')->call('remove');
        $this->assertSame(['www.coffee.example.com', 'shop.coffee.example.com'], $this->site->fresh()->aliases);
        $this->assertTrue(DnsZone::where('name', 'coffee.net')->exists());
        $token = $this->undoToken($page);
        $page->call('undoRemove', $token)->assertDispatched('toast', message: 'Undone.');
        $this->assertContains('coffee.net', $this->site->fresh()->aliases);

        // 移除站点区域中的名称也会移除其记录。
        $page->call('confirmRemove', 'alias', 'shop.coffee.example.com')->call('remove');
        $this->assertFalse($this->zone->records()->where('name', 'shop')->exists());
        $this->assertNotNull($other);
    }

    public function test_redirects_send_a_domain_or_a_path_elsewhere(): void
    {
        $page = Livewire::test(SiteDomainList::class, ['site' => $this->site->id, 'tab' => 'redirects'])
            ->call('openRedirect', 'domain')
            ->assertSet('target', 'https://coffee.example.com')
            ->set('source', 'www.oldcoffee.com')
            ->call('saveRedirect')
            ->assertHasNoErrors();
        $redirect = SiteRedirect::sole();
        $this->assertSame(['oldcoffee.com', true, 301, true], [$redirect->source, $redirect->with_www, $redirect->code, $redirect->keep_path]);
        $this->assertSame([['hosts' => ['oldcoffee.com', 'www.oldcoffee.com'], 'target' => 'https://coffee.example.com', 'code' => 301, 'keep_path' => true]], $this->lastSpec()['redirects']);
        $this->assertTrue(DnsZone::where('name', 'oldcoffee.com')->exists());

        // 路径：不是整个站点，不是 Let's Encrypt 的，目标必须安全。
        $page->call('openRedirect', 'path')
            ->set('source', '/')->set('target', '/new')->call('saveRedirect')->assertHasErrors('source')
            ->set('source', '/.well-known/acme-challenge')->call('saveRedirect')->assertHasErrors('source')
            ->set('source', '/old-menu')->set('target', 'https://coffee.example.com/$host')->call('saveRedirect')->assertHasErrors('target')
            ->set('target', 'javascript:alert(1)')->call('saveRedirect')->assertHasErrors('target')
            ->set('target', '/menu?x=1')->call('saveRedirect')->assertHasErrors('target')
            ->set('keepPath', false)->set('code', 302)->call('saveRedirect')->assertHasNoErrors();
        $path = SiteRedirect::where('kind', SiteRedirect::PATH)->sole();
        $this->assertSame(['path' => '/old-menu', 'target' => '/menu?x=1', 'code' => 302, 'keep_path' => false], $this->lastSpec()['redirects'][1]);

        // 域名重定向需要完整地址，且不能指向自身。
        $page->call('openRedirect', 'domain')->set('source', 'campaign.com')->set('target', '/discount')->call('saveRedirect')->assertHasErrors('target')
            ->set('target', 'https://campaign.com/x')->call('saveRedirect')->assertHasErrors('target');

        // 编辑，支持撤销。
        $page->call('openEditRedirect', $path->id)->set('target', '/new-menu')->call('saveRedirect')->assertHasNoErrors();
        $this->assertSame('/new-menu', $path->fresh()->target);
        $page->call('undoEditRedirect', $path->id, ['target' => '/menu?x=1', 'code' => 302, 'keep_path' => false]);
        $this->assertSame('/menu?x=1', $path->fresh()->target);
        // 携带不安全目标的撤销会被忽略。
        $page->call('undoEditRedirect', $path->id, ['target' => 'https://a.com/;evil', 'code' => 302, 'keep_path' => false]);
        $this->assertSame('/menu?x=1', $path->fresh()->target);
    }

    public function test_customers_stay_within_their_package_and_their_own_zones(): void
    {
        $customer = Customer::factory()->withLogin()->create(['username' => 'ada']);
        $customer->package->update(['max_subdomains' => 1, 'max_aliases' => 1]);
        $site = Site::factory()->for(app(Customers::class)->account($customer))->create(['domain' => 'adapansiyon.com', 'aliases' => ['www.adapansiyon.com']]);
        $this->actingAs($customer->user);

        $page = Livewire::test(SiteDomainList::class, ['site' => $site->id])
            ->call('openSubdomain')->set('label', 'reservation')->call('saveSubdomain')->assertHasNoErrors();
        $page->call('openSubdomain')->assertDispatched('toast', message: 'The plan\'s subdomain limit was reached (1 / 1). Upgrade the plan or delete what is not used.')
            ->assertSet('adding', null);

        // www 不计入；被重定向的域名则计入。
        $page->call('openRedirect', 'domain')->set('source', 'adapansiyon.net')->set('withWww', false)->set('target', 'https://adapansiyon.com')->call('saveRedirect')->assertHasNoErrors();
        $this->assertSame(1, app(Quotas::class)->usage($customer->fresh())['aliases']);
        $page->call('openAlias')->assertDispatched('toast', message: 'The plan\'s domain alias limit was reached (1 / 1). Upgrade the plan or delete what is not used.');

        // 不在另一个账户的区域中，也不在另一个客户的站点中。
        $customer->package->update(['max_aliases' => 5]);
        $page->call('openAlias')->set('aliasName', 'menu.coffee.example.com')->call('saveAlias')->assertHasErrors('aliasName')->assertSee('belongs to another account');
        Livewire::test(SiteDomainList::class, ['site' => $this->site->id])->assertStatus(404);

        // 指令仅限管理员。
        $this->get(route('sites.directives', $site))->assertForbidden();
        // ……完全管理员：支持管理员会借此获得 root 权限。
        $this->actingAs(User::factory()->create(['role' => 'support']));
        $this->get(route('sites.directives', $site))->assertForbidden();
        $this->get(route('sites.show', $site))->assertOk()->assertDontSee('Web server directives');
        $this->actingAs($customer->user);
        $this->get(route('sites.show', $site))->assertOk()->assertDontSee('Web server directives');
        $this->get(route('sites.domains', $site))->assertOk()->assertSee('1 / 1 subdomains (plan)');
    }

    public function test_error_pages_are_written_and_can_go_back(): void
    {
        $page = Livewire::test(SiteErrorPages::class, ['site' => $this->site->id])
            ->call('openEdit', '404')
            ->assertSet('editing', '404')
            ->assertSee('Page not found')
            ->set('html', '')
            ->call('save')
            ->assertHasErrors('html')
            ->set('html', '<h1>页面未找到</h1>')
            ->call('save')
            ->assertHasNoErrors();
        $this->assertSame(['404' => '<h1>页面未找到</h1>'], $this->site->fresh()->error_pages);
        $this->assertSame(['404' => '<h1>页面未找到</h1>'], $this->lastSpec()['error_pages']);
        // 起始页面是 Cpx 自己的，以站点名称呈现。
        $this->assertStringContainsString('Return to the coffee.example.com home page', SiteErrorPages::template('50x', 'coffee.example.com'));

        $page->call('confirmReset', '404')->call('restoreDefault');
        $this->assertNull($this->site->fresh()->error_pages);
        $this->assertArrayNotHasKey('error_pages', $this->lastSpec());
        $token = $this->undoToken($page);
        $page->call('undo', $token);
        $this->assertSame(['404' => '<h1>页面未找到</h1>'], $this->site->fresh()->error_pages);
    }

    public function test_directives_are_tested_by_the_web_server_before_they_stay(): void
    {
        $page = Livewire::test(SiteDirectives::class, ['site' => $this->site->id])
            ->assertSee('The site runs with Nginx only')
            ->set('nginx', "add_header X-Coffee yes always;\r\n")
            ->call('save')
            ->assertHasNoErrors()
            ->assertDispatched('toast', message: 'The directives were tested and applied.');
        $this->assertSame('add_header X-Coffee yes always;', $this->site->fresh()->nginx_directives);
        $this->assertSame('add_header X-Coffee yes always;', $this->lastSpec()['nginx_directives']);

        $this->agent->answers['site.apply'] = AgentException::rpcError('site.apply', AgentException::CONFIG_REJECTED, 'nginx rejected the configuration: nginx: [emerg] unknown directive "coffee" in /etc/nginx/sites-enabled/coffee.example.com.conf:40');
        $page->set('nginx', 'coffee on;')->call('save')->assertHasErrors('nginx')->assertSee('unknown directive');
        $this->assertSame('add_header X-Coffee yes always;', $this->site->fresh()->nginx_directives);

        // Apache 指令只会发送给位于 Apache 后面的站点。
        $this->agent->answers['site.apply'] = ['document_root' => '/x'];
        $this->site->update(['web_server' => Site::APACHE, 'apache_directives' => 'Header set X-A b']);
        $this->assertSame('Header set X-A b', $this->site->fresh()->load('systemUser')->agentSpec()['apache_directives']);
        $this->site->update(['web_server' => Site::NGINX]);
        $this->assertArrayNotHasKey('apache_directives', $this->site->fresh()->load('systemUser')->agentSpec());
    }

    public function test_the_default_page_links_to_the_panel_only_when_it_has_a_name(): void
    {
        $this->assertArrayNotHasKey('panel_url', $this->site->fresh()->agentSpec());

        Setting::put('panel.hostname', 'server.coffee.example.com');
        $this->assertMatchesRegularExpression('#^https://server\.coffee\.com:\d+/$#', $this->site->fresh()->agentSpec()['panel_url']);
    }

    public function test_a_suspended_site_drops_redirects_and_directives(): void
    {
        $customer = Customer::factory()->withLogin()->create(['username' => 'ada']);
        $site = Site::factory()->for(app(Customers::class)->account($customer))->create(['domain' => 'adapansiyon.com', 'nginx_directives' => 'add_header X-A b;']);
        Subdomain::create(['site_id' => $site->id, 'name' => 'blog.adapansiyon.com', 'web_root' => 'subdomains/blog']);
        SiteRedirect::create(['site_id' => $site->id, 'kind' => SiteRedirect::PATH, 'source' => '/a', 'target' => '/b']);
        $customer->update(['suspended_at' => now()]);
        $spec = $site->fresh()->agentSpec();
        $this->assertTrue($spec['suspended']);
        $this->assertCount(1, $spec['subdomains']);
        $this->assertArrayNotHasKey('redirects', $spec);
        $this->assertArrayNotHasKey('nginx_directives', $spec);
        $site->update(['aliases' => ['www.adapansiyon.com'], 'preferred_host' => Site::PREFER_BARE]);
        $this->assertArrayNotHasKey('preferred_host', $site->fresh()->agentSpec());
    }

    public function test_the_preferred_address_sends_the_other_name_there(): void
    {
        // 先前存在的站点会继续在两个名称上打开。
        $this->assertSame(Site::PREFER_NONE, $this->site->fresh()->preferred_host);
        $this->assertArrayNotHasKey('preferred_host', $this->site->fresh()->agentSpec());

        $page = Livewire::test(SiteDomainList::class, ['site' => $this->site->id])
            ->call('switchTab', 'aliases')
            ->assertSee('Preferred address')
            ->assertSee('Both names open the site.')
            ->call('setPreferred', 'www')
            ->assertDispatched('toast', message: 'Preferred address: www.coffee.example.com.')
            ->assertSee('redirects permanently (301) to');
        $this->assertSame('www.coffee.example.com', $this->lastSpec()['preferred_host']);
        $this->assertSame('www.coffee.example.com', $this->site->fresh()->primaryHost());

        $page->call('setPreferred', 'bare');
        $this->assertSame('coffee.example.com', $this->lastSpec()['preferred_host']);
        $page->call('undoPreferred', 'www')->assertDispatched('toast', message: 'The preferred address was changed back.');
        $this->assertSame('www.coffee.example.com', $this->lastSpec()['preferred_host']);
        $page->call('setPreferred', 'nonsense');
        $this->assertSame(Site::PREFER_WWW, $this->site->fresh()->preferred_host);

        // 证书不含首选名称：在获得之前不会重定向。
        $this->site->certificate->update(['domains' => ['coffee.example.com']]);
        $this->assertArrayNotHasKey('preferred_host', $this->site->fresh()->agentSpec());
        $page->call('$refresh')->assertSee('The redirect starts once');
        $this->site->certificate->update(['domains' => ['coffee.example.com', 'www.coffee.example.com']]);

        // 服务器拒绝：不会发生任何变化。
        $this->agent->answers['site.apply'] = AgentException::rpcError('site.apply', AgentException::CONFIG_REJECTED, 'nginx rejected the configuration');
        $page->call('setPreferred', 'none');
        $this->assertSame(Site::PREFER_WWW, $this->site->fresh()->preferred_host);

        // 没有其 www. 名称就无从选择。
        $this->site->update(['aliases' => []]);
        $this->assertNull($this->site->fresh()->preferredName());
        $this->assertArrayNotHasKey('preferred_host', $this->site->fresh()->agentSpec());
        $page->call('$refresh')->assertSee('bu sitede yok');
    }

    public function test_without_a_certificate_only_the_domain_itself_is_preferred(): void
    {
        $this->site->update(['certificate_id' => null, 'preferred_host' => Site::PREFER_BARE]);
        $this->assertSame('coffee.example.com', $this->site->fresh()->agentSpec()['preferred_host']);
        // www.<domain> 可能尚未指向此处。
        $this->site->update(['preferred_host' => Site::PREFER_WWW]);
        $this->assertArrayNotHasKey('preferred_host', $this->site->fresh()->agentSpec());
    }

    public function test_hourly_renewal_adds_names_whose_dns_points_here(): void
    {
        Subdomain::create(['site_id' => $this->site->id, 'name' => 'blog.coffee.example.com', 'web_root' => 'subdomains/blog']);
        $this->artisan('cpx:ssl-renew')->assertSuccessful();
        Queue::assertPushed(IssueCertificate::class, 1);
        $this->assertSame(CertificateStatus::Issuing, $this->site->certificate->fresh()->status);

        // 没有可添加的内容：不请求任何内容。
        Queue::fake();
        $this->site->certificate->update(['status' => CertificateStatus::Active, 'domains' => ['coffee.example.com', 'www.coffee.example.com', 'blog.coffee.example.com']]);
        $this->artisan('cpx:ssl-renew')->assertSuccessful();
        Queue::assertNotPushed(IssueCertificate::class);
    }

    public function test_deleting_the_site_can_take_the_zones_of_its_additional_domains(): void
    {
        DnsZone::factory()->create(['name' => 'coffee.net', 'site_id' => $this->site->id]);
        $this->agent->answers['site.delete'] = ['user_removed' => false];
        // 这里队列是模拟的，所以任务由手工运行。
        app()->call([new DeleteSite($this->site, removeZone: true), 'handle']);
        $this->assertSame(2, DnsZone::where('status', 'deleting')->count());
    }

    public function test_packages_have_subdomain_and_alias_limits(): void
    {
        $limits = Package::pluck('max_subdomains', 'name');
        $this->assertSame(Package::LIMITS['subdomains'][0], 'max_subdomains');
        $this->assertArrayHasKey('aliases', Package::LIMITS);
        $this->assertNotNull($limits);
    }

    private function undoToken($page): string
    {
        $toast = collect($page->effects['dispatches'] ?? [])->last(fn ($d) => $d['name'] === 'toast' && isset($d['params']['undo']));

        return $toast['params']['undo']['args'][0];
    }
}
