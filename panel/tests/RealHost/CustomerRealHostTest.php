<?php

namespace Tests\RealHost;

use App\Enums\SiteStatus;
use App\Jobs\DeleteSite;
use App\Jobs\ProvisionSite;
use App\Livewire\Sites\SiteIndex;
use App\Models\Package;
use App\Models\Setting;
use App\Models\Site;
use App\Models\SystemUser;
use App\Models\User;
use App\Services\Customers\Customers;
use App\Services\Customers\Quotas;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * 面板与真实 Agent（以 root 运行）位于装有 Nginx
 * 和 PHP-FPM 的机器上：客户获得一个现有站点、填满磁盘配额，
 * 然后被暂停并恢复。仅在 CPX_REALHOST=1 且
 * CPX_AGENT_SOCKET 中存在 Agent socket 时运行（参见 CI 作业）。
 */
class CustomerRealHostTest extends TestCase
{
    use RefreshDatabase;

    private const DOMAIN = 'm9-real.test';

    private ?Site $site = null;

    protected function setUp(): void
    {
        parent::setUp();
        if (getenv('CPX_REALHOST') !== '1') {
            $this->markTestSkipped('CPX_REALHOST is not set.');
        }
        $this->withoutVite();
        Setting::put('ssl.auto', false);
    }

    protected function tearDown(): void
    {
        if ($this->site !== null) {
            DeleteSite::dispatchSync($this->site->fresh(), removeUser: true, removeZone: false, removeMail: false);
        }
        parent::tearDown();
    }

    /**
     * 站点在以 $status 响应后的首页：Nginx 会在重载后
     * 片刻更换其 worker。
     */
    private function fetch(int $status = 200): Response
    {
        for ($i = 0; $i < 50; $i++) {
            $response = Http::withHeaders(['Host' => self::DOMAIN])->timeout(10)->get('http://127.0.0.1/');
            if ($response->status() === $status) {
                break;
            }
            usleep(100_000);
        }

        return $response;
    }

    public function test_customer_site_quota_and_suspension_on_a_real_server(): void
    {
        $this->actingAs(User::factory()->create());

        // 尚不属于任何人的站点。
        $account = SystemUser::create(['name' => 'sfxm9']);
        $this->site = $account->sites()->create(['domain' => self::DOMAIN, 'aliases' => [], 'php_version' => '8.3', 'status' => SiteStatus::Provisioning]);
        ProvisionSite::dispatchSync($this->site);
        $this->assertSame(SiteStatus::Active, $this->site->fresh()->status, (string) $this->site->fresh()->last_error);
        $this->assertSame(200, $this->fetch()->status());

        // 拥有 2 MB 磁盘的客户会获得它。
        $customers = app(Customers::class);
        $package = Package::factory()->create(['max_disk_mb' => 2, 'max_sites' => 5]);
        [$customer] = $customers->create(['name' => 'Real Customer', 'email' => 'm9@example.org', 'username' => 'sfxm9c', 'package_id' => $package->id]);
        $customers->attach($customer, $account->fresh());
        $this->assertTrue($customer->owns($this->site->fresh()));

        // Agent 测量主目录；再多 3 MB 就会填满配额。
        $this->artisan('cpx:disk-usage')->assertSuccessful();
        $this->assertLessThan(2 * 1024 ** 2, $account->fresh()->disk_bytes);
        $this->assertNull(app(Quotas::class)->refusal($customer, 'sites'));
        $docroot = $this->site->fresh()->document_root ?: '/home/sfxm9/web/'.self::DOMAIN.'/public_html';
        exec('dd if=/dev/urandom of='.escapeshellarg($docroot.'/blob.bin').' bs=1M count=3 status=none', $out, $code);
        $this->assertSame(0, $code);
        $this->artisan('cpx:disk-usage')->assertSuccessful();
        $this->assertGreaterThanOrEqual(3 * 1024 ** 2, $account->fresh()->disk_bytes);
        $this->assertStringContainsString('Disk quota full', app(Quotas::class)->refusal($customer->fresh(), 'sites'));

        $this->actingAs($customer->user);
        Livewire::test(SiteIndex::class)->call('openCreate')->assertSee('Disk quota full');
        $this->assertSame(200, $this->fetch()->status(), 'a full disk does not stop the site');

        // 暂停：显示暂停页面；恢复：站点恢复。
        $customers->suspend($customer->fresh());
        $this->assertSame(SiteStatus::Active, $this->site->fresh()->status, (string) $this->site->fresh()->last_error);
        $response = $this->fetch(503);
        $this->assertSame(503, $response->status());
        $this->assertStringContainsString('out of service', $response->body());

        $customers->unsuspend($customer->fresh());
        $this->assertSame(200, $this->fetch()->status());
    }
}
