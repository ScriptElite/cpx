<?php

namespace Tests\Feature;

use App\Exceptions\ReadOnlyAccount;
use App\Livewire\Settings\AuditLogPage;
use App\Livewire\Sites\SiteCron;
use App\Livewire\Sites\SiteFtp;
use App\Models\AuditEntry;
use App\Models\CronJob;
use App\Models\Customer;
use App\Models\Setting;
use App\Models\Site;
use App\Models\User;
use App\Services\Agent\AgentClient;
use App\Services\Audit\AuditLog;
use App\Services\Customers\Customers;
use App\Support\Impersonation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\Support\FakeAgent;
use Tests\TestCase;

/**
 * 管理员角色（只读角色只能查看）与活动日志：页面显示的每一条提示都会记录，
 * 记录是谁、在哪里触发的，并且只要仍可撤销，
 * 就能从日志中撤销。
 */
class AccessAndAuditTest extends TestCase
{
    use RefreshDatabase;

    private FakeAgent $agent;

    private Site $site;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->agent = new FakeAgent([
            'cron.apply' => fn ($p) => ['tasks' => count($p['tasks']), 'enabled' => count(array_filter($p['tasks'], fn ($t) => $t['enabled']))],
            'cron.remove' => ['removed' => true],
            'cron.runs' => ['runs' => [], 'running' => false],
            'ftp.status' => ['installed' => true, 'ready' => true, 'port' => 22, 'accounts' => 0],
        ]);
        $this->app->instance(AgentClient::class, $this->agent);
        $this->site = Site::factory()->create(['domain' => 'coffee.example.com']);
    }

    private function readOnly(): User
    {
        return User::factory()->create(['name' => '李梅', 'role' => 'readonly']);
    }

    public function test_a_read_only_administrator_sees_the_pages_and_a_banner(): void
    {
        $this->actingAs($this->readOnly());
        foreach (['/', route('sites.index'), route('sites.show', $this->site), route('sites.cron', $this->site), route('sites.ftp', $this->site),
            route('dns.index'), route('customers.index'), route('ssl.index'), route('databases.index')] as $url) {
            $this->get($url)->assertOk()->assertSee('You are viewing with a read-only account');
        }
        $this->get('/')->assertDontSee(route('ai.index'))->assertSee('Read-only');
        $this->get(route('ai.index'))->assertForbidden();
        $this->get(route('settings.general'))->assertForbidden();
    }

    public function test_a_read_only_administrator_cannot_change_anything(): void
    {
        $customer = Customer::factory()->withLogin()->create();
        $this->actingAs($this->readOnly());

        Livewire::test(SiteCron::class, ['site' => $this->site->id])
            ->call('openCreate')
            ->assertSet('editing', true)
            ->set('command', 'php cron.php')
            ->call('save')
            ->assertDispatched('toast', message: ReadOnlyAccount::MESSAGE);
        $this->assertSame(0, CronJob::count());
        $this->assertSame([], $this->agent->called('cron.apply'));

        // 页面漏掉的任何情况：Agent 和数据库都会拒绝。
        $this->assertSame(['runs' => [], 'running' => false], app(AgentClient::class)->call('cron.runs', ['domain' => 'coffee.example.com', 'id' => 1]));
        $this->assertThrows(fn () => app(AgentClient::class)->call('cron.apply', []), ReadOnlyAccount::class);
        $this->assertThrows(fn () => Setting::put('ssl.auto', false), ReadOnlyAccount::class);

        // 普通表单提交也一样。
        $this->post(route('customers.impersonate', $customer))->assertForbidden();
        // 手工伪造的 X-Livewire 请求头不会让表单提交变成 Livewire 调用。
        $this->post(route('customers.impersonate', $customer), [], ['X-Livewire' => '1'])->assertForbidden();
        $this->assertNull(session(Impersonation::KEY));
        $this->post(route('logout'))->assertRedirect();
    }

    public function test_a_page_action_is_logged_with_section_and_undo_from_the_log(): void
    {
        $admin = User::factory()->create(['name' => '李明']);
        $this->actingAs($admin);
        $page = '/sites/'.$this->site->id.'/cron-jobs';

        Livewire::test(SiteCron::class, ['site' => $this->site->id])
            ->call('openCreate')
            ->set('command', 'php artisan rapor:gonder')
            ->call('save')
            ->call('confirmDelete', CronJob::sole()->id)
            ->call('delete');

        $entries = AuditEntry::orderBy('id')->get();
        $this->assertSame(['Scheduled task added: Her 5 dakikada.', 'Scheduled task deleted.'], $entries->pluck('message')->all());
        $deleted = $entries[1];
        $this->assertSame('李明', $deleted->actor);
        $this->assertSame('Siteler · coffee.example.com', $deleted->section);
        // 浏览器会随 Livewire 更新以 Referer 形式发送页面；测试
        // 客户端做不到，所以在这里手动填写页面。
        $deleted->update(['url' => $page]);
        $this->assertSame(['method' => 'restore', 'args' => [CronJob::withTrashed()->sole()->id]], $deleted->undo);
        $this->assertTrue($deleted->undoable());

        $this->get(route('settings.audit'))->assertOk()
            ->assertSee('Scheduled task deleted.')
            ->assertSee($page.'?'.AuditLog::UNDO_PARAM.'='.$deleted->id, false);

        // 日志的撤销会打开页面，页面执行撤销并去掉该链接。
        $this->get($page.'?'.AuditLog::UNDO_PARAM.'='.$deleted->id)->assertRedirect($page);
        $this->assertNotNull(CronJob::sole());
        $this->assertNotNull($deleted->fresh()->undone_at);
        $this->assertSame('Scheduled task brought back.', AuditEntry::latest('id')->first()->message);

        // 撤销之后，该链接不再起作用。
        $this->get($page.'?'.AuditLog::UNDO_PARAM.'='.$deleted->id)->assertRedirect($page);
        $this->assertSame(1, CronJob::count());
    }

    public function test_the_toasts_own_undo_marks_the_entry_undone(): void
    {
        $this->actingAs(User::factory()->create());
        CronJob::create(['site_id' => $this->site->id, 'schedule' => '0 3 * * *', 'command' => 'php backup.php']);
        $id = CronJob::sole()->id;

        Livewire::test(SiteCron::class, ['site' => $this->site->id])
            ->call('pause', $id)
            ->call('resume', $id);

        $pause = AuditEntry::where('message', 'Task paused; it will not run when its time comes.')->sole();
        $this->assertNotNull($pause->undone_at);
        $this->assertFalse($pause->undoable());
    }

    public function test_undo_from_the_log_is_for_its_author_or_a_full_administrator_within_the_window(): void
    {
        $support = User::factory()->create(['name' => '王强', 'role' => 'support']);
        $other = User::factory()->create(['name' => '李明', 'role' => 'support']);
        $task = CronJob::create(['site_id' => $this->site->id, 'schedule' => '0 3 * * *', 'command' => 'php backup.php']);
        $task->delete();
        $page = '/sites/'.$this->site->id.'/cron-jobs';
        $entry = AuditLog::record('Scheduled task deleted.', $support, extra: ['url' => $page, 'component' => SiteCron::class, 'undo' => ['method' => 'restore', 'args' => [$task->id]]]);

        $this->actingAs($other)->get($page.'?'.AuditLog::UNDO_PARAM.'='.$entry->id)->assertRedirect($page);
        $this->assertTrue($task->fresh()->trashed());

        $this->travel(AuditEntry::UNDO_MINUTES + 1)->minutes();
        $this->actingAs(User::factory()->create(['role' => 'full']))->get($page.'?'.AuditLog::UNDO_PARAM.'='.$entry->id)->assertRedirect($page);
        $this->assertTrue($task->fresh()->trashed());
        $this->travelBack();

        $this->actingAs(User::factory()->create(['role' => 'full']))->get($page.'?'.AuditLog::UNDO_PARAM.'='.$entry->id)->assertRedirect($page);
        $this->assertFalse($task->fresh()->trashed());
    }

    public function test_the_log_filters_by_person_and_text_and_records_sign_ins(): void
    {
        $admin = User::factory()->create(['name' => '李明', 'email' => 'jane@coffee.example.com']);
        $this->post('/login', ['email' => 'jane@coffee.example.com', 'password' => 'password'])->assertRedirect();
        $this->assertSame('Signed in to the panel.', AuditEntry::sole()->message);
        $this->assertNotNull($admin->fresh()->last_login_at);

        AuditLog::record('DNS record added: www.coffee.example.com', $admin, extra: ['section' => 'Domains & DNS']);
        AuditLog::record('Creating Site.', $admin, 'api', ['actor' => 'API: Faturalama (李明)']);

        Livewire::test(AuditLogPage::class)
            ->assertSee('Signed in to the panel.')
            ->set('search', 'dns')
            ->assertSee('www.coffee.example.com')
            ->assertDontSee('Signed in to the panel.')
            ->set('search', '')
            ->set('who', 'api')
            ->assertSee('API: Faturalama (李明)')
            ->assertDontSee('www.coffee.example.com');
    }

    public function test_customers_actions_are_logged_with_their_customer(): void
    {
        $customer = Customer::factory()->withLogin()->create(['username' => 'ada']);
        $site = Site::factory()->for(app(Customers::class)->account($customer))->create(['domain' => 'adapansiyon.com']);
        $this->actingAs($customer->user);

        Livewire::test(SiteCron::class, ['site' => $site->id])
            ->call('openCreate')
            ->set('command', 'php cron.php')
            ->call('save');

        $entry = AuditEntry::sole();
        $this->assertSame($customer->id, $entry->customer_id);
        Livewire::test(SiteFtp::class, ['site' => $site->id])->assertOk();
        $this->get(route('settings.audit'))->assertForbidden();
    }
}
