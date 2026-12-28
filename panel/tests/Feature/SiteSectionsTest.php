<?php

namespace Tests\Feature;

use App\Enums\ZoneStatus;
use App\Jobs\SyncDnsZone;
use App\Livewire\Backups\BackupIndex;
use App\Livewire\Dns\ZoneShow;
use App\Livewire\Sites\SiteDns;
use App\Models\Customer;
use App\Models\Database;
use App\Models\DnsZone;
use App\Models\Setting;
use App\Models\Site;
use App\Models\User;
use App\Services\Agent\AgentClient;
use App\Services\Customers\Customers;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Mockery;
use Tests\TestCase;

/**
 * 过去会打开服务器级页面的站点区块：DNS
 * 记录、数据库和备份，现在显示在站点页头下。
 */
class SiteSectionsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::factory()->create());
        Queue::fake();
        Setting::put('dns.ipv4', '203.0.113.10');
        $agent = Mockery::mock(AgentClient::class);
        $agent->shouldReceive('call')->andReturn([])->byDefault();
        $this->app->instance(AgentClient::class, $agent);
    }

    public function test_dns_records_are_managed_inside_the_site(): void
    {
        $site = Site::factory()->create(['domain' => 'coffee.example.com']);
        $zone = DnsZone::factory()->withRecords()->create(['name' => 'coffee.example.com', 'site_id' => $site->id]);

        $this->get(route('sites.dns', $site))->assertOk()
            ->assertSee('Site sections')->assertSee('ns1.example.net')->assertSee('Add record')
            // 区域页面自身的标题在站点内会被省略。
            ->assertDontSee('Manage this domain\'s DNS records and zone settings.');
        $this->get(route('sites.show', $site))->assertOk()->assertSee(route('sites.dns', $site))->assertSee('4 records');

        // 在站点内删除区域会返回站点的 DNS 页面。
        Livewire::test(ZoneShow::class, ['zone' => $zone->id, 'siteId' => $site->id])
            ->tap(fn () => $zone->delete())
            ->call('refreshStatus')
            ->assertRedirect(route('sites.dns', $site));
    }

    public function test_a_subdomain_site_shows_its_parent_zone(): void
    {
        $site = Site::factory()->create(['domain' => 'panel.coffee.example.com']);
        DnsZone::factory()->withRecords()->create(['name' => 'coffee.example.com']);

        $this->get(route('sites.dns', $site))->assertOk()->assertSee("parent domain's zone")->assertSee('ns1.example.net');
    }

    public function test_a_site_whose_dns_is_elsewhere_lists_the_records_and_can_start_a_zone(): void
    {
        $site = Site::factory()->create(['domain' => 'coffee.example.com', 'aliases' => ['www.coffee.example.com']]);

        $this->get(route('sites.dns', $site))->assertOk()
            ->assertSee('Zone not on this server')->assertSee('Create DNS zone')
            ->assertSee('www.coffee.example.com')->assertSee('203.0.113.10');
        $this->get(route('sites.show', $site))->assertOk()->assertSee('Zone not on this server');

        $page = Livewire::test(SiteDns::class, ['site' => $site->id])->call('createZone')->assertDispatched('toast');
        $zone = DnsZone::where('name', 'coffee.example.com')->sole();
        $this->assertSame($site->id, $zone->site_id);
        Queue::assertPushed(SyncDnsZone::class);

        $page->call('undoCreate', $zone->id);
        $this->assertSame(ZoneStatus::Deleting, $zone->fresh()->status);
    }

    public function test_databases_and_backups_open_inside_the_site(): void
    {
        $site = Site::factory()->create(['domain' => 'coffee.example.com']);
        $other = Site::factory()->create(['domain' => 'other.com']);
        Database::factory()->forSite($site, 'shop')->create();
        Database::factory()->forSite($other, 'blog')->create();

        $this->get(route('sites.databases', $site))->assertOk()
            ->assertSee('Site sections')->assertSee('_shop')->assertDontSee('_blog')->assertDontSee('Show all');

        $this->get(route('sites.backups', $site))->assertOk()->assertSee('Site sections')->assertDontSee('Show all');
        // 目标与计划任务属于整个服务器。
        Livewire::withQueryParams(['tab' => 'schedule'])->test(BackupIndex::class, ['site' => $site->id])->assertSet('tab', 'backups');
    }

    public function test_site_sections_follow_the_package_and_the_owner(): void
    {
        $customer = Customer::factory()->withLogin()->create();
        $customer->package->update(['allow_dns' => false]);
        $site = Site::factory()->for(app(Customers::class)->account($customer))->create(['domain' => 'coffee.example.com']);
        $other = Site::factory()->create(['domain' => 'other.com']);

        $this->actingAs($customer->user->fresh());
        $this->get(route('sites.dns', $site))->assertForbidden();
        // 没有 DNS 时，该区块会打开站点的名称别名页面。
        $this->get(route('sites.show', $site))->assertOk()->assertSee(route('sites.domains', $site))->assertDontSee(route('sites.dns', $site));
        $this->get(route('sites.databases', $site))->assertOk();
        $this->get(route('sites.databases', $other))->assertNotFound();
        $this->get(route('sites.backups', $other))->assertNotFound();
    }
}
