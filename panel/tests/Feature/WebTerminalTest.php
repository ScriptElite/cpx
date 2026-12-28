<?php

namespace Tests\Feature;

use App\Livewire\Sites\SiteShow;
use App\Livewire\Sites\SiteTerminal;
use App\Models\AuditEntry;
use App\Models\Customer;
use App\Models\Site;
use App\Models\User;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Services\Files\SshAccess;
use App\Services\Files\WebTerminal;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\Support\FakeAgent;
use Tests\TestCase;

/**
 * SSH 终端：完全管理员在浏览器中打开站点用户的 shell，
 * 仅当账户拥有 shell 时；Agent 会发放一个
 * 一次性票据，打开与结束都会写入审计日志。
 */
class WebTerminalTest extends TestCase
{
    use RefreshDatabase;

    private FakeAgent $agent;

    private Site $site;

    /** @var array<string, array<string, mixed>> Agent 的会话 */
    private array $sessions = [];

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->agent = new FakeAgent([
            'terminal.open' => function ($p) {
                $id = 'sess'.(count($this->sessions) + 1);
                $this->sessions[$id] = ['id' => $id, 'user' => $p['user'], 'site' => $p['site'], 'actor' => $p['actor'], 'ip' => $p['ip'], 'state' => 'waiting', 'created' => now()->toIso8601String()];

                return ['id' => $id, 'token' => str_repeat('a', 64), 'path' => '/terminal/socket', 'expires' => now()->addMinute()->toIso8601String(), 'idle_seconds' => 900, 'max_seconds' => 7200];
            },
            'terminal.list' => fn () => array_values($this->sessions),
            'terminal.get' => fn ($p) => $this->sessions[$p['id']],
            'terminal.close' => function ($p) {
                $this->end($p['id'], 'closed');

                return $this->sessions[$p['id']];
            },
        ]);
        $this->app->instance(AgentClient::class, $this->agent);
        $this->site = Site::factory()->create(['domain' => 'coffeeshop.com', 'document_root' => '/home/coffee/web/coffeeshop.com/public_html']);
        $this->site->systemUser->update(['name' => 'coffee', 'home' => '/home/coffee', 'ssh_access' => SshAccess::SHELL]);
        $this->actingAs(User::factory()->create(['name' => '王建国']));
    }

    private function end(string $id, string $reason): void
    {
        $this->sessions[$id] = ['state' => 'ended', 'reason' => $reason, 'started' => now()->subMinutes(12)->toIso8601String(), 'ended' => now()->toIso8601String()] + $this->sessions[$id];
    }

    public function test_opens_a_ticket_for_the_site_user_and_logs_it(): void
    {
        $this->get(route('sites.terminal', $this->site))->assertOk()->assertSee('Open terminal')->assertSee('coffee');

        Livewire::test(SiteTerminal::class, ['site' => $this->site->id])->call('start');
        $calls = $this->agent->called('terminal.open');
        $this->assertCount(1, $calls);
        $this->assertSame('coffee', $calls[0]['user']);
        $this->assertSame('/home/coffee/web/coffeeshop.com/public_html', $calls[0]['dir']);
        $this->assertSame('coffeeshop.com', $calls[0]['site']);
        $this->assertSame('王建国', $calls[0]['actor']);
        $this->assertSame(WebTerminal::IDLE_MINUTES, $calls[0]['idle_minutes']);
        $this->assertSame(WebTerminal::MAX_MINUTES, $calls[0]['max_minutes']);
        $this->assertDatabaseHas('audit_entries', ['message' => 'SSH terminal opened: user coffee (coffeeshop.com).', 'section' => 'Sites']);

        // 页面会报告关闭：只记录一次，并带原因。
        $this->end('sess1', 'idle');
        Livewire::test(SiteTerminal::class, ['site' => $this->site->id])->call('ended', 'sess1')->assertReturned('No activity for 15 minutes');
        Livewire::test(SiteTerminal::class, ['site' => $this->site->id])->call('ended', 'sess1');
        $this->assertSame(1, AuditEntry::where('message', 'like', 'SSH terminal closed:%')->count());
        $this->assertDatabaseHas('audit_entries', ['message' => 'SSH terminal closed: user coffee (coffeeshop.com), 12 min. No activity for 15 minutes']);
    }

    public function test_start_returns_the_ticket(): void
    {
        $component = Livewire::test(SiteTerminal::class, ['site' => $this->site->id]);
        $ticket = $component->instance()->start(app(WebTerminal::class));
        $this->assertSame('/terminal/socket', $ticket['path']);
        $this->assertSame(64, strlen($ticket['token']));
    }

    public function test_refuses_without_a_shell_or_while_suspended(): void
    {
        $this->site->systemUser->update(['ssh_access' => SshAccess::SFTP]);
        $this->get(route('sites.terminal', $this->site))->assertOk()->assertSee('has no shell access')->assertSee('Turn on SSH access')->assertDontSee('Open terminal');
        $ticket = Livewire::test(SiteTerminal::class, ['site' => $this->site->id])->instance()->start(app(WebTerminal::class));
        $this->assertArrayHasKey('error', $ticket);
        $this->assertSame([], $this->agent->called('terminal.open'));

        $customer = Customer::factory()->create(['suspended_at' => now()]);
        $this->site->systemUser->update(['ssh_access' => SshAccess::SHELL, 'customer_id' => $customer->id]);
        $ticket = Livewire::test(SiteTerminal::class, ['site' => $this->site->id])->instance()->start(app(WebTerminal::class));
        $this->assertStringContainsString('suspended', $ticket['error']);
        $this->assertSame([], $this->agent->called('terminal.open'));
    }

    public function test_only_full_administrators(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'support']));
        $this->get(route('sites.terminal', $this->site))->assertForbidden();

        $customer = Customer::factory()->create();
        $this->site->systemUser->update(['customer_id' => $customer->id]);
        $this->actingAs(User::factory()->member()->create(['customer_id' => $customer->id]));
        $this->get(route('sites.terminal', $this->site))->assertForbidden();
    }

    public function test_the_agents_limit_is_explained(): void
    {
        $this->agent->answers['terminal.open'] = AgentException::rpcError('terminal.open', WebTerminal::LIMIT_CODE, 'too many terminal sessions are open');
        $ticket = Livewire::test(SiteTerminal::class, ['site' => $this->site->id])->instance()->start(app(WebTerminal::class));
        $this->assertSame('At most 5 terminals can be open on the server at once. Close one of the open ones.', $ticket['error']);
    }

    public function test_open_sessions_are_listed_and_can_be_closed(): void
    {
        app(WebTerminal::class)->open(auth()->user(), $this->site, '203.0.113.5');
        $this->sessions['sess1']['state'] = 'open';
        $this->sessions['sess1']['started'] = now()->toIso8601String();
        $this->sessions['other'] = ['id' => 'other', 'user' => 'someone', 'state' => 'open', 'actor' => 'X', 'ip' => '', 'created' => now()->toIso8601String()];

        Livewire::test(SiteTerminal::class, ['site' => $this->site->id])
            ->assertSee('Open sessions')->assertSee('203.0.113.5')
            ->call('endSession', 'sess1')
            ->assertDispatched('toast');
        $this->assertSame([['id' => 'sess1']], $this->agent->called('terminal.close'));

        // 另一个账户的会话不归本页面关闭。
        Livewire::test(SiteTerminal::class, ['site' => $this->site->id])->call('endSession', 'other');
        $this->assertCount(1, $this->agent->called('terminal.close'));

        // 调度器会记录页面从未报告过的结束。
        $this->artisan('cpx:terminal-sessions')->assertSuccessful();
        $this->assertDatabaseHas('audit_entries', ['message' => 'SSH terminal closed: user coffee (coffeeshop.com), 12 min. Session closed.']);
    }

    public function test_site_page_links_the_terminal(): void
    {
        Livewire::test(SiteShow::class, ['site' => $this->site->id])
            ->assertSee(route('sites.terminal', $this->site))->assertSee('Shell in the browser')->assertDontSee('Coming soon');
        $this->site->systemUser->update(['ssh_access' => SshAccess::OFF]);
        Livewire::test(SiteShow::class, ['site' => $this->site->id])->assertSee('Shell access is off');
    }
}
