<?php

namespace Tests\Feature;

use App\Enums\SiteStatus;
use App\Jobs\DeleteSite;
use App\Jobs\ProvisionSite;
use App\Jobs\SyncDnsZone;
use App\Livewire\Sites\SiteIndex;
use App\Models\DnsZone;
use App\Models\Site;
use App\Models\SystemUser;
use App\Models\User;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Mockery;
use Tests\TestCase;

class SiteIndexTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::factory()->create());
        Queue::fake();
    }

    private function agent(bool $online = true): void
    {
        $agent = Mockery::mock(AgentClient::class);
        $agent->shouldReceive('ping')->andReturn($online);
        if ($online) {
            $agent->shouldReceive('call')->with('php.versions')->andReturn(['8.3', '8.4', '8.5']);
            $agent->shouldReceive('call')->with('system.addresses')->andReturn(['ipv4' => ['203.0.113.10'], 'ipv6' => []]);
        } else {
            $agent->shouldReceive('call')->andThrow(AgentException::unavailable('/run/cpx-agent/agent.sock', 'No such file or directory'));
        }
        $this->app->instance(AgentClient::class, $agent);
    }

    public function test_lists_sites(): void
    {
        Site::factory()->create(['domain' => 'coffeeshop.com']);
        Site::factory()->provisioning()->create(['domain' => 'blueclinic.com']);

        $this->get('/sites')
            ->assertOk()
            ->assertSee('coffeeshop.com')
            ->assertSee('blueclinic.com')
            ->assertSee('Online')
            ->assertSee('Preparing');
    }

    public function test_search_filters_by_domain_and_user(): void
    {
        Site::factory()->create(['domain' => 'coffeeshop.com']);
        Site::factory()->for(SystemUser::factory()->state(['name' => 'clinic']))->create(['domain' => 'example.org']);

        Livewire::test(SiteIndex::class)
            ->set('search', 'coffee')
            ->assertSee('coffeeshop.com')
            ->assertDontSee('example.org')
            ->set('search', 'clinic')
            ->assertSee('example.org')
            ->assertDontSee('coffeeshop.com');
    }

    public function test_creates_a_site_and_queues_provisioning(): void
    {
        $this->agent();

        Livewire::test(SiteIndex::class)
            ->call('openCreate')
            ->assertSet('phpVersion', '8.5')
            ->set('domain', ' Coffeeatolyesi.com ')
            ->assertSet('systemUser', 'coffeeshop')
            ->call('create')
            ->assertHasNoErrors()
            ->assertSet('creating', false)
            ->assertDispatched('toast');

        $site = Site::sole();
        $this->assertSame('coffeeshop.com', $site->domain);
        $this->assertSame(['www.coffeeshop.com'], $site->aliases);
        // 除非另行指定，访客最终会落到裸域名上。
        $this->assertSame(Site::PREFER_BARE, $site->preferred_host);
        $this->assertSame('coffeeshop.com', $site->preferredName());
        $this->assertSame('coffeeshop', $site->systemUser->name);
        $this->assertSame(SiteStatus::Provisioning, $site->status);
        Queue::assertPushed(ProvisionSite::class, fn ($job) => $job->site->is($site));

        // 其 DNS 区域会立即从模板打开。
        $zone = DnsZone::sole();
        $this->assertSame('coffeeshop.com', $zone->name);
        $this->assertTrue($zone->site->is($site));
        $this->assertEqualsCanonicalizing([
            '@ NS ns1.coffeeshop.com.', '@ NS ns2.coffeeshop.com.',
            'ns1 A 203.0.113.10', 'ns2 A 203.0.113.10',
            '@ A 203.0.113.10', 'www CNAME coffeeshop.com.',
        ], $zone->records->map(fn ($r) => "{$r->name} {$r->type} {$r->content}")->all());
        Queue::assertPushed(SyncDnsZone::class, fn ($job) => $job->zone->is($zone));
    }

    public function test_a_subdomain_site_gets_records_in_the_parent_zone(): void
    {
        $this->agent();
        $parent = DnsZone::factory()->withRecords()->create(['name' => 'coffeeshop.com']);

        Livewire::test(SiteIndex::class)
            ->call('openCreate')
            ->set('domain', 'blog.coffeeshop.com')
            ->set('systemUser', 'coffee')
            ->call('create')
            ->assertHasNoErrors();

        $this->assertSame(1, DnsZone::count());
        $records = $parent->records()->get()->map(fn ($r) => "{$r->name} {$r->type} {$r->content}")->all();
        $this->assertContains('blog A 203.0.113.10', $records);
        $this->assertContains('www.blog CNAME blog.coffeeshop.com.', $records);
        Queue::assertPushed(SyncDnsZone::class);
    }

    public function test_undo_create_also_removes_the_zone(): void
    {
        $site = Site::factory()->provisioning()->create();

        Livewire::test(SiteIndex::class)->call('undoCreate', $site->id);

        Queue::assertPushed(DeleteSite::class, fn ($job) => $job->removeUser && $job->removeZone);
    }

    public function test_reuses_an_existing_system_user(): void
    {
        $this->agent();
        $user = SystemUser::factory()->create(['name' => 'coffee']);

        Livewire::test(SiteIndex::class)
            ->call('openCreate')
            ->set('domain', 'old.coffeeshop.com')
            ->set('systemUser', 'coffee')
            ->set('address', 'only')
            ->call('create')
            ->assertHasNoErrors();

        $this->assertTrue(Site::sole()->systemUser->is($user));
        $this->assertSame([], Site::sole()->aliases);
    }

    public function test_the_preferred_address_is_chosen_with_the_site(): void
    {
        $this->agent();

        Livewire::test(SiteIndex::class)
            ->call('openCreate')
            ->set('domain', 'roifex.com')
            ->assertSee('www.roifex.com')
            ->set('address', 'www')
            ->assertSee('redirects permanently (301) to')
            ->call('create')
            ->assertHasNoErrors();
        $site = Site::sole();
        $this->assertSame(['www.roifex.com'], $site->aliases);
        $this->assertSame('www.roifex.com', $site->preferredName());
        $this->assertSame('www.roifex.com', $site->primaryHost());

        Livewire::test(SiteIndex::class)
            ->call('openCreate')
            ->set('domain', 'ikisi.com')
            ->set('address', 'none')
            ->call('create')
            ->assertHasNoErrors();
        $this->assertNull(Site::where('domain', 'ikisi.com')->sole()->preferredName());

        Livewire::test(SiteIndex::class)
            ->call('openCreate')
            ->set('domain', 'other.com')
            ->set('address', 'sometimes')
            ->call('create')
            ->assertHasErrors('address');
    }

    public function test_converts_international_domains(): void
    {
        $this->agent();

        Livewire::test(SiteIndex::class)
            ->call('openCreate')
            ->set('domain', 'coffeeshop.com')
            ->set('systemUser', 'coffee')
            ->call('create')
            ->assertHasNoErrors();

        $this->assertSame('xn--coffeeatlyesi-bjb.com', Site::sole()->domain);
    }

    public function test_validates_input(): void
    {
        $this->agent();
        Site::factory()->create(['domain' => 'taken.com']);

        Livewire::test(SiteIndex::class)
            ->call('openCreate')
            ->set('domain', 'not a domain')
            ->set('systemUser', 'Root!')
            ->set('phpVersion', '7.4')
            ->call('create')
            ->assertHasErrors(['domain', 'systemUser', 'phpVersion']);

        Livewire::test(SiteIndex::class)
            ->call('openCreate')
            ->set('domain', 'taken.com')
            ->set('systemUser', 'www-data')
            ->call('create')
            ->assertHasErrors(['domain' => 'unique', 'systemUser' => 'not_in']);

        $this->assertSame(1, Site::count());
        Queue::assertNothingPushed();
    }

    public function test_explains_when_the_agent_is_down(): void
    {
        $this->agent(online: false);

        Livewire::test(SiteIndex::class)
            ->call('openCreate')
            ->assertSet('phpVersions', [])
            ->assertSee('The server agent cannot be reached');

        $this->assertSame(0, Site::count());
    }

    public function test_undo_removes_the_new_site(): void
    {
        $site = Site::factory()->provisioning()->create();

        Livewire::test(SiteIndex::class)->call('undoCreate', $site->id);

        $this->assertSame(SiteStatus::Deleting, $site->fresh()->status);
        Queue::assertPushed(DeleteSite::class, fn ($job) => $job->site->is($site) && $job->removeUser);
    }
}
