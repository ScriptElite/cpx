<?php

namespace Tests\Feature;

use App\Models\AuditEntry;
use App\Models\BackupTarget;
use App\Models\Site;
use App\Models\SystemUser;
use App\Models\User;
use App\Services\Agent\AgentClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\FakeAgent;
use Tests\TestCase;

class DashboardTest extends TestCase
{
    use RefreshDatabase;

    public function test_dashboard_renders_when_agent_is_down(): void
    {
        config(['cpx.agent.socket' => sys_get_temp_dir().'/cpx-missing.sock']);

        $this->actingAs(User::factory()->create())
            ->get('/')
            ->assertOk()
            ->assertSee('Overview')
            ->assertSee('The server agent cannot be reached')
            ->assertSee('Try again')
            ->assertDontSee('Server resources');
    }

    public function test_a_quiet_server_shows_its_checks_resources_and_busiest_sites(): void
    {
        $this->fakeAgent();
        Site::factory()->for(SystemUser::factory()->create(['name' => 'blog']), 'systemUser')->create(['domain' => 'daily.net']);
        $admin = User::factory()->create(['two_factor_secret' => 'JBSWY3DPEHPK3PXP', 'two_factor_confirmed_at' => now()]);
        AuditEntry::create(['user_id' => $admin->id, 'actor' => $admin->name, 'via' => 'panel', 'message' => 'Signed in to the panel.', 'created_at' => now()]);
        AuditEntry::create(['user_id' => $admin->id, 'actor' => $admin->name, 'via' => 'panel', 'message' => 'daily.net site created.', 'created_at' => now()]);

        $this->actingAs($admin)
            ->get('/')
            ->assertOk()
            ->assertSee('All good')
            ->assertSeeInOrder(['Live monitor', 'Services', 'SSL certificates', 'Backups', 'Security scan', 'Disk space', 'Customer packages', 'Your account', 'Updates'])
            ->assertSee('Server resources')
            ->assertSee('30%')
            ->assertSee('Hosting')
            ->assertSee('daily.net')
            ->assertSee('Nginx')
            ->assertSee('daily.net site created.')
            ->assertDontSee('Signed in to the panel.');
    }

    public function test_problems_are_listed_under_the_checks(): void
    {
        $this->fakeAgent();
        BackupTarget::create(['name' => '存储箱', 'type' => 'sftp', 'config' => [], 'status' => 'failed', 'last_error' => 'Connection timed out']);

        $this->actingAs(User::factory()->create())
            ->get('/')
            ->assertOk()
            ->assertSee('1 site or attack needs your attention')
            ->assertSee('Backups have a problem')
            ->assertSee('The 存储箱 destination cannot be reached: Connection timed out')
            ->assertSee('Go to Backups')
            ->assertSee('Two-step verification is off');
    }

    public function test_activity_is_only_for_full_administrators(): void
    {
        $this->fakeAgent();
        AuditEntry::create(['actor' => 'System', 'via' => 'system', 'message' => 'Nightly backup completed.', 'created_at' => now()]);

        $this->actingAs(User::factory()->create(['role' => 'readonly']))
            ->get('/')
            ->assertOk()
            ->assertDontSee('Recent activity')
            ->assertDontSee('Nightly backup completed.')
            ->assertDontSee('Add site');
    }

    private function fakeAgent(): void
    {
        // 测试机自身的磁盘会额外产生一条检查结果。
        config(['cpx.disk_paths' => []]);
        $this->app->instance(AgentClient::class, new FakeAgent([
            'monitor.live' => [
                'at' => now()->toIso8601String(), 'window' => 60, 'interval' => 2,
                'server' => ['cpus' => 4, 'memory_total' => 8 << 30, 'load' => [0.5, 0.4, 0.3], 'uptime' => 90000, 'cpu' => 30, 'memory' => 3 << 30, 'net_rx' => 1000, 'net_tx' => 5000],
                'sites' => [[
                    'domain' => 'daily.net', 'user' => 'blog', 'cpu' => 12.0, 'memory' => 100 << 20, 'io' => 0, 'processes' => 2,
                    'php' => ['known' => true, 'busy' => 1, 'workers' => 2, 'max' => 10, 'queue' => 0, 'max_reached' => false],
                    'requests' => 2.5, 'client_errors' => 0, 'server_errors' => 0,
                    'db' => ['connections' => 0, 'active' => 0, 'longest' => 0], 'mail_per_hour' => 0, 'top_ips' => [], 'limit' => null,
                ]],
                'accounts' => [],
                'services' => [['unit' => 'nginx.service', 'name' => 'Nginx', 'group' => 'shared', 'cpu' => 5, 'memory' => 64 << 20, 'io' => 0, 'processes' => 5]],
                'suspects' => [],
                'databases' => [],
            ],
        ]));
    }
}
