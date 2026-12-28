<?php

namespace Tests\Feature;

use App\Enums\MailDomainStatus;
use App\Jobs\EnableDiskQuotas;
use App\Jobs\SyncMailDomain;
use App\Livewire\Customers\CustomerShow;
use App\Livewire\Settings\ServerSettings;
use App\Models\Customer;
use App\Models\Mailbox;
use App\Models\MailDomain;
use App\Models\Package;
use App\Models\Setting;
use App\Models\Site;
use App\Models\SystemUser;
use App\Models\User;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Services\Customers\Customers;
use App\Services\Customers\DiskQuotas;
use App\Services\Customers\Quotas;
use App\Services\Files\FileManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\Support\FakeAgent;
use Tests\TestCase;

/**
 * 通过文件系统配额执行的客户磁盘限制：限制跟随
 * 用量，配额已满的客户无法写入且其邮件会等待，管理员
 * 可以开启配额、将其保留为警告，或为某个客户
 * 单独设定限制。
 */
class DiskQuotaTest extends TestCase
{
    use RefreshDatabase;

    private const MB = 1024 * 1024;

    private FakeAgent $agent;

    /** @var array<string, array{bytes: int, limit: int}> repquota 报告的内容 */
    private array $fs = [];

    private array $status = ['state' => 'on', 'mount' => '/', 'device' => '/dev/vda1', 'fstype' => 'ext4', 'enabled_at' => '2026-10-28T09:00:00Z'];

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        config(['cpx.disk_paths' => []]);
        $this->agent = new FakeAgent([
            'quota.status' => fn () => $this->status,
            'quota.report' => fn ($p) => array_intersect_key($this->fs, array_flip($p['users'])),
            'quota.set' => function ($p) {
                foreach ($p['limits'] as $user => $bytes) {
                    $this->fs[$user]['limit'] = $bytes;
                }

                return ['set' => count($p['limits']), 'missing' => []];
            },
        ]);
        $this->app->instance(AgentClient::class, $this->agent);
    }

    /**
     * 拥有一 GB 套餐、一个账户（coffee）的客户，该账户有一个
     * 带邮件的站点。
     *
     * @return array{Customer, SystemUser, MailDomain}
     */
    private function customer(int $diskMb = 1024): array
    {
        $package = Package::factory()->create(['max_disk_mb' => $diskMb]);
        $customer = Customer::factory()->create(['package_id' => $package->id, 'username' => 'coffee']);
        $account = app(Customers::class)->account($customer);
        $account->update(['uid' => 1001]);
        $site = Site::factory()->for($account)->create(['domain' => 'coffee.example.com']);
        $mail = MailDomain::factory()->create(['name' => 'coffee.example.com', 'site_id' => $site->id, 'status' => MailDomainStatus::Active]);

        return [$customer, $account, $mail];
    }

    public function test_an_account_may_fill_what_mail_and_databases_leave_of_the_limit(): void
    {
        [$customer, $account, $mail] = $this->customer();
        Mailbox::factory()->create(['mail_domain_id' => $mail->id, 'usage_bytes' => 300 * self::MB]);
        $this->fs['coffee'] = ['bytes' => 500 * self::MB, 'limit' => 0];

        app(DiskQuotas::class)->sync();

        // 1024 MB 套餐 - 300 MB 邮件 = 文件可用 724 MB。
        $this->assertSame([['limits' => ['coffee' => 724 * self::MB]]], $this->agent->called('quota.set'));
        $this->assertSame(500 * self::MB, $account->fresh()->disk_bytes, 'usage comes from the file system');
        $this->assertSame(724 * self::MB, $account->fresh()->quota_limit_bytes);
        $this->assertNull($customer->fresh()->disk_full_at);
        Queue::assertNotPushed(SyncMailDomain::class);
        $this->assertFalse($mail->fresh()->agentSpec()['disk_full']);

        // 没有变化：不会再次发送。
        app(DiskQuotas::class)->sync();
        $this->assertCount(1, $this->agent->called('quota.set'));
    }

    public function test_a_full_customer_is_held_where_they_are_and_their_mail_waits(): void
    {
        [$customer, $account, $mail] = $this->customer();
        Mailbox::factory()->create(['mail_domain_id' => $mail->id, 'usage_bytes' => 300 * self::MB]);
        $this->fs['coffee'] = ['bytes' => 724 * self::MB, 'limit' => 724 * self::MB];

        app(DiskQuotas::class)->sync();

        $this->assertNotNull($customer->fresh()->disk_full_at);
        // 该限制已等于账户当前占用量。
        $this->assertSame([], $this->agent->called('quota.set'));
        Queue::assertPushed(SyncMailDomain::class, fn ($job) => $job->domain->is($mail));
        $this->assertSame(MailDomainStatus::Syncing, $mail->fresh()->status);
        $this->assertTrue($mail->fresh()->agentSpec()['disk_full']);
        $this->assertSame('crit', app(Quotas::class)->report($customer->fresh())['disk']['level']);

        // 邮件超出限制：文件保持原地受限。
        Mailbox::factory()->create(['mail_domain_id' => $mail->id, 'usage_bytes' => 100 * self::MB]);
        app(DiskQuotas::class)->sync();
        $this->assertSame([], $this->agent->called('quota.set'));

        // 空账户也会被限制：1 字节，绝不会是“无限制”。
        $this->fs['coffee'] = ['bytes' => 0, 'limit' => 724 * self::MB];
        Mailbox::query()->update(['usage_bytes' => 1100 * self::MB]);
        app(DiskQuotas::class)->sync();
        $this->assertSame(['coffee' => 1], $this->agent->called('quota.set')[0]['limits']);

        // 腾出空间后：邮件会重新被接收。
        Queue::fake();
        Mailbox::query()->update(['usage_bytes' => 0]);
        app(DiskQuotas::class)->sync();
        $this->assertNull($customer->fresh()->disk_full_at);
        Queue::assertPushed(SyncMailDomain::class);
        $this->assertSame(['coffee' => 1024 * self::MB], $this->agent->called('quota.set')[1]['limits']);
    }

    public function test_accounts_without_a_customer_or_with_an_unlimited_disk_have_no_limit(): void
    {
        SystemUser::factory()->create(['name' => 'yonetici', 'uid' => 1005]);
        [$customer] = $this->customer();
        $customer->update(['disk_override' => true, 'disk_override_mb' => null]);
        $this->fs = ['yonetici' => ['bytes' => 5 * self::MB, 'limit' => 10 * self::MB], 'coffee' => ['bytes' => 9000 * self::MB, 'limit' => 1024 * self::MB]];

        app(DiskQuotas::class)->sync();

        $this->assertSame([['limits' => ['yonetici' => 0, 'coffee' => 0]]], $this->agent->called('quota.set'));
        $this->assertNull($customer->fresh()->disk_full_at);
        $this->assertNull($customer->fresh()->diskLimit());
    }

    public function test_warnings_only_lifts_the_limits_and_takes_mail_again(): void
    {
        [$customer, $account] = $this->customer();
        $this->fs['coffee'] = ['bytes' => 2000 * self::MB, 'limit' => 0];
        $quotas = app(DiskQuotas::class);
        $quotas->sync();
        $this->assertNotNull($customer->fresh()->disk_full_at);
        $this->assertTrue($quotas->enforcing());

        Queue::fake();
        $quotas->setWanted(false);

        $this->assertFalse($quotas->enforcing());
        $this->assertSame(['coffee' => 0], last($this->agent->called('quota.set'))['limits']);
        $this->assertNull($account->fresh()->quota_limit_bytes);
        $this->assertNull($customer->fresh()->disk_full_at);
        Queue::assertPushed(SyncMailDomain::class);
        $this->assertSame([], $quotas->fullCustomers()->all());
    }

    public function test_a_server_without_quotas_keeps_the_limit_a_warning(): void
    {
        [$customer] = $this->customer();
        $this->status = ['state' => 'unsupported', 'reason' => 'fstype', 'fstype' => 'btrfs', 'mount' => '/', 'device' => '/dev/vda1'];
        $this->fs['coffee'] = ['bytes' => 2000 * self::MB, 'limit' => 0];

        $this->artisan('cpx:disk-quota')->assertSuccessful();

        $this->assertSame(['quota.status'], $this->agent->methods());
        $this->assertNull($customer->fresh()->disk_full_at);
        $this->assertFalse(app(DiskQuotas::class)->enforcing());
    }

    public function test_quotas_that_went_off_are_turned_on_again(): void
    {
        $this->customer();
        $this->status = ['state' => 'off', 'reason' => 'not_enabled', 'mount' => '/', 'fstype' => 'ext4', 'enabled_at' => '2026-10-28T09:00:00Z'];
        $this->agent->answers['quota.enable'] = function () {
            $this->status = ['state' => 'on', 'mount' => '/', 'fstype' => 'ext4', 'enabled_at' => '2026-10-28T09:00:00Z'];

            return $this->status;
        };
        $this->fs['coffee'] = ['bytes' => 10 * self::MB, 'limit' => 0];
        Setting::put(DiskQuotas::STATUS, $this->status);
        $this->assertTrue(app(DiskQuotas::class)->broken());

        $this->artisan('cpx:disk-quota')->assertSuccessful();

        $this->assertCount(1, $this->agent->called('quota.enable'));
        $this->assertSame(['coffee' => 1024 * self::MB], $this->agent->called('quota.set')[0]['limits']);
        $this->assertFalse(app(DiskQuotas::class)->broken());
    }

    public function test_an_administrator_gives_one_customer_their_own_limit(): void
    {
        [$customer] = $this->customer();
        $this->fs['coffee'] = ['bytes' => 100 * self::MB, 'limit' => 0];
        Setting::put(DiskQuotas::STATUS, $this->status);
        $this->actingAs(User::factory()->create(['role' => 'full']));

        Livewire::test(CustomerShow::class, ['customer' => $customer->id])
            ->set('tab', 'details')
            ->assertSee('From the plan (1 GB)')
            ->set('diskMode', 'custom')
            ->set('diskGb', '')
            ->call('saveInfo')
            ->assertHasErrors('diskGb')
            ->set('diskGb', '2,5')
            ->call('saveInfo')
            ->assertHasNoErrors();

        $customer->refresh();
        $this->assertTrue($customer->disk_override);
        $this->assertSame(2560, $customer->disk_override_mb);
        $this->assertSame(2560 * self::MB, $customer->diskLimit());
        $this->assertSame(['coffee' => 2560 * self::MB], $this->agent->called('quota.set')[0]['limits']);

        Livewire::test(CustomerShow::class, ['customer' => $customer->id])
            ->assertSet('diskMode', 'custom')->assertSet('diskGb', '2.5')
            ->set('diskMode', 'package')->call('saveInfo')->assertHasNoErrors();
        $this->assertFalse($customer->fresh()->disk_override);
        $this->assertSame(1024 * self::MB, $customer->fresh()->diskLimit());
    }

    public function test_the_customer_page_and_usage_show_a_full_disk(): void
    {
        [$customer] = $this->customer();
        $this->fs['coffee'] = ['bytes' => 2000 * self::MB, 'limit' => 0];
        app(DiskQuotas::class)->sync();
        $this->actingAs(User::factory()->create(['role' => 'full']));

        Livewire::test(CustomerShow::class, ['customer' => $customer->id])
            ->assertSee("This customer's disk quota")
            ->assertSee('Gelen e-postalar bekletiliyor')
            ->assertSee('Disk full')
            ->assertSee('The disk limit is enforced by the file system');
        $this->get(route('customers.usage', $customer))->assertOk()->assertSee('files cannot be written');

        // 客户可在自己的用量页面上看到。
        $user = User::factory()->create(['customer_id' => $customer->id, 'is_admin' => false]);
        $this->actingAs($user)->get(route('usage'))->assertOk()->assertSee('Your disk space')->assertSee('your hosting provider');

        // 仪表盘也会将其列在问题之中。
        $this->actingAs(User::factory()->create(['role' => 'full']))->get('/')->assertOk()
            ->assertSee(e($customer->displayName()).' has used up their disk quota', false)
            ->assertSee('Go to the customer');
    }

    public function test_where_quotas_are_off_the_customer_page_says_warning_only(): void
    {
        [$customer] = $this->customer();
        Setting::put(DiskQuotas::STATUS, ['state' => 'off', 'reason' => 'not_enabled']);
        $this->actingAs(User::factory()->create(['role' => 'full']));

        Livewire::test(CustomerShow::class, ['customer' => $customer->id])
            ->assertSee('On this server the disk limit is only a warning')
            ->assertDontSee("This customer's disk quota");
    }

    public function test_server_settings_turn_quotas_on_in_the_background(): void
    {
        $this->status = ['state' => 'off', 'reason' => 'not_enabled', 'mount' => '/', 'device' => '/dev/vda1', 'fstype' => 'ext4'];
        $this->agent->answers += [
            'system.info' => ['hostname' => 'srv', 'addresses' => ['ipv4' => [], 'ipv6' => []]],
            'logs.rotation.get' => ['keep_days' => 14],
        ];
        $this->actingAs(User::factory()->create(['role' => 'full']));

        Livewire::test(ServerSettings::class)
            ->assertSee('Disk quota')->assertSee('Off')->assertSee('Turn on disk quotas')
            ->call('openQuota')->assertSet('confirmingQuota', true)
            ->assertSee('/etc/fstab.before-cpx-quota')
            ->call('enableQuota')
            ->assertSet('confirmingQuota', false)
            ->assertSee('Turning on');
        Queue::assertPushed(EnableDiskQuotas::class);
        $this->assertTrue(app(DiskQuotas::class)->enabling());

        // 任务：由 Agent 开启它们。
        $this->agent->answers['quota.enable'] = function () {
            $this->status = ['state' => 'on', 'mount' => '/', 'device' => '/dev/vda1', 'fstype' => 'ext4', 'enabled_at' => '2026-10-28T12:00:00Z'];

            return $this->status;
        };
        (new EnableDiskQuotas)->handle(app(DiskQuotas::class));
        $this->assertFalse(app(DiskQuotas::class)->enabling());
        $this->assertTrue(app(DiskQuotas::class)->enforcing());

        Livewire::test(ServerSettings::class)
            ->assertSee('Applying')->assertSee('/ · ext4 · /dev/vda1')
            ->call('enforceQuota', false)
            ->assertSee('Warning only');
        $this->assertFalse(app(DiskQuotas::class)->enforcing());
    }

    public function test_a_failed_attempt_is_shown_and_an_unsupported_server_explains_why(): void
    {
        $this->status = ['state' => 'off', 'reason' => 'not_enabled', 'mount' => '/', 'fstype' => 'ext4'];
        $this->agent->answers += [
            'system.info' => ['hostname' => 'srv', 'addresses' => ['ipv4' => [], 'ipv6' => []]],
            'logs.rotation.get' => ['keep_days' => 14],
            'quota.enable' => $this->agentError('remounting / with quotas failed', AgentException::OPERATION_FAILED),
        ];
        $this->actingAs(User::factory()->create(['role' => 'full']));

        (new EnableDiskQuotas)->handle(app(DiskQuotas::class));
        $this->assertFalse(app(DiskQuotas::class)->enabling());
        Livewire::test(ServerSettings::class)->assertSee('The last attempt failed: remounting / with quotas failed');

        $this->status = ['state' => 'unsupported', 'reason' => 'kernel', 'mount' => '/', 'fstype' => 'ext4'];
        Livewire::test(ServerSettings::class)
            ->assertSee('Not available on this server')
            ->assertSee('quota_v2')
            ->assertSee('Try again');
    }

    public function test_the_file_manager_names_a_full_quota(): void
    {
        $message = FileManager::message($this->agentError('quota: /home/coffee/web/x: disk quota exceeded', FileManager::ERROR));

        $this->assertStringContainsString('The disk quota is full', $message);
    }

    private function agentError(string $reason, int $code): AgentException
    {
        $e = new AgentException($reason, $code);
        $e->reason = $reason;

        return $e;
    }
}
