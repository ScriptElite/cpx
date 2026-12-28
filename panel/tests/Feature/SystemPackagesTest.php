<?php

namespace Tests\Feature;

use App\Jobs\RunComponentOperation;
use App\Livewire\Components\ComponentIndex;
use App\Models\ComponentOperation;
use App\Models\User;
use App\Services\Agent\AgentClient;
use App\Services\Components\Components;
use App\Services\Components\SystemPackages;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\Support\FakeAgent;
use Tests\TestCase;

/**
 * 软件 → Ubuntu 更新：带更新的 Ubuntu 软件包，
 * 在后台升级全部或部分软件包，新内核要求
 * 的重启，自动安全更新以及仪表盘。
 */
class SystemPackagesTest extends TestCase
{
    use RefreshDatabase;

    private FakeAgent $agent;

    /** @var array<string, mixed> packages.list */
    private array $packages;

    /** @var array<string, mixed> component.list */
    private array $components = ['components' => [
        ['id' => 'nginx', 'installed' => true, 'version' => '1.24.0-2ubuntu7.5', 'running' => true, 'units' => ['nginx']],
    ]];

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->packages = [
            'packages' => [
                ['name' => 'curl', 'installed' => '8.5.0-2ubuntu10.6', 'version' => '8.5.0-2ubuntu10.7', 'origin' => 'Ubuntu', 'security' => false],
                ['name' => 'libssl3t64', 'installed' => '3.0.13-0ubuntu3.5', 'version' => '3.0.13-0ubuntu3.6', 'origin' => 'Ubuntu', 'security' => true],
                ['name' => 'linux-image-6.8.0-90-generic', 'version' => '6.8.0-90.91', 'origin' => 'Ubuntu', 'security' => true, 'new' => true],
                ['name' => 'nginx', 'installed' => '1.24.0-2ubuntu7.5', 'version' => '1.24.0-2ubuntu7.6', 'origin' => 'Ubuntu', 'security' => false, 'component' => 'nginx'],
                ['name' => 'php8.4-fpm', 'installed' => '8.4.13-1+ubuntu24.04.1+deb.sury.org+1', 'version' => '8.4.14-1+ubuntu24.04.1+deb.sury.org+1', 'origin' => 'LP-PPA-ondrej-php', 'security' => false, 'component' => 'php8.4'],
                ['name' => 'cloud-init', 'installed' => '25.1.4', 'version' => '25.2', 'origin' => 'archive.ubuntu.com/ubuntu', 'security' => false, 'held' => true],
                ['name' => 'python3-distupgrade', 'installed' => '1:24.04.26', 'version' => '1:24.04.27', 'origin' => 'archive.ubuntu.com/ubuntu', 'security' => false, 'phased' => true],
                ['name' => 'ubuntu-drivers-common', 'installed' => '1:0.9.7.6ubuntu3.2', 'version' => '1:0.9.7.6ubuntu3.4', 'origin' => 'archive.ubuntu.com/ubuntu', 'security' => false, 'kept_back' => true],
            ],
            'checked_at' => now()->subHours(2)->toIso8601String(),
            'reboot' => ['required' => false],
            'auto' => ['installed' => true, 'enabled' => true, 'security_only' => true, 'reboot' => false, 'last_run' => now()->subHours(5)->toIso8601String()],
        ];
        $this->agent = new FakeAgent([
            'component.list' => fn () => $this->components,
            'component.check' => ['components' => []],
            'packages.list' => fn () => $this->packages,
            'packages.upgrade' => fn () => $this->packages,
            'packages.auto' => fn ($p) => ['enabled' => $p['enabled']],
            'system.reboot' => ['required' => true],
            'component.run.read' => ['data' => "▸ Updating packages: 3 packages\n✓ Updated\n", 'offset' => 50, 'size' => 50, 'done' => true],
        ]);
        $this->app->instance(AgentClient::class, $this->agent);
        $this->actingAs(User::factory()->create(['is_admin' => true]));
    }

    public function test_lists_ubuntu_updates_security_first(): void
    {
        $this->get('/software?tab=packages')->assertOk()
            ->assertSee('System updates')
            ->assertSeeInOrder(['libssl3t64', 'linux-image-6.8.0-90-generic', 'cloud-init', 'curl'])
            ->assertSee('3.0.13-0ubuntu3.5')
            ->assertSee('Security')
            ->assertSee('New package')
            ->assertSee('Held with apt-mark hold; Cpx does not update it.')
            ->assertSee('The distribution is rolling this update out to servers in phases; it can be chosen once this server\'s turn comes.')
            ->assertSee('packages.sury.org')
            ->assertSee('PHP 8.4')
            // curl、libssl、nginx、php8.4-fpm；ubuntu-drivers-common 被保留。
            ->assertSee('Update all (4)')
            ->assertSee('All (8)')
            ->assertSee('Security (2)')
            ->assertSee('Automatic security updates')
            ->assertSee('The system installs security updates by itself every day (unattended-upgrades).')
            ->assertDontSee('The server needs a restart');

        Livewire::test(ComponentIndex::class, ['tab' => 'packages'])
            ->set('packageFilter', 'security')
            ->assertSee('libssl3t64')
            ->assertDontSee('curl');
    }

    public function test_updates_everything_in_the_background(): void
    {
        Livewire::test(ComponentIndex::class, ['tab' => 'packages'])
            ->call('askPackages', 'all')
            ->assertSee('Update 4 system packages?')
            ->assertSee('No package is removed')
            ->assertSee('1 new package comes along')
            ->assertSee('Nginx, PHP 8.4')
            ->call('confirm')
            ->assertSet('refused', null)
            ->assertDispatched('toast', fn ($name, $p) => $p['message'] === 'Updating all system packages.')
            ->assertSee('Updating all system packages.');

        $op = ComponentOperation::sole();
        $this->assertSame([SystemPackages::COMPONENT, SystemPackages::ACTION, null], [$op->component, $op->action, $op->packages]);
        Queue::assertPushed(RunComponentOperation::class);

        (new RunComponentOperation($op))->handle($this->agent, app(Components::class));
        $this->assertSame([['run' => $op->run, 'packages' => []]], $this->agent->called('packages.upgrade'));
        $this->assertSame('succeeded', $op->fresh()->status);

        // 一次一个。
        Livewire::test(ComponentIndex::class, ['tab' => 'packages'])->call('askPackages', 'one', 'curl')->call('confirm')->assertSet('refused', null);
        Livewire::test(ComponentIndex::class, ['tab' => 'packages'])->call('askPackages', 'all')->call('confirm')
            ->assertSet('refused', 'Another installation is running. Try again when it finishes.');
    }

    public function test_updates_chosen_packages_and_refuses_the_others(): void
    {
        Livewire::test(ComponentIndex::class, ['tab' => 'packages'])
            ->set('selected', ['curl', 'ubuntu-drivers-common'])
            ->assertSee('Update selected (2)')
            ->call('askPackages', 'selected')
            ->assertSee('Update 2 system packages?')
            ->assertSee('curl, ubuntu-drivers-common')
            ->call('confirm')
            ->assertSet('refused', null)
            ->assertSet('selected', []);
        $op = ComponentOperation::sole();
        $this->assertSame(['curl', 'ubuntu-drivers-common'], $op->packages);
        (new RunComponentOperation($op))->handle($this->agent, app(Components::class));
        $this->assertSame(['curl', 'ubuntu-drivers-common'], $this->agent->called('packages.upgrade')[0]['packages']);
        $op->delete();

        $packages = app(SystemPackages::class);
        $admin = auth()->user();
        $this->assertSame('cloud-init cannot be updated on its own.', $packages->start(['cloud-init'], $admin));
        $this->assertSame('python3-distupgrade cannot be updated on its own.', $packages->start(['python3-distupgrade'], $admin));
        $this->assertSame('linux-image-6.8.0-90-generic cannot be updated on its own.', $packages->start(['linux-image-6.8.0-90-generic'], $admin));
        $this->assertSame('There is no update for bash.', $packages->start(['bash'], $admin));
        $this->assertSame(0, ComponentOperation::count());

        // 全选只会取可选择的项。
        Livewire::test(ComponentIndex::class, ['tab' => 'packages'])
            ->call('selectAllPackages', true)
            ->assertSet('selected', ['libssl3t64', 'curl', 'nginx', 'php8.4-fpm', 'ubuntu-drivers-common']);
    }

    public function test_only_full_administrators_update(): void
    {
        $this->actingAs(User::factory()->create(['is_admin' => true, 'role' => 'support']));
        Livewire::test(ComponentIndex::class, ['tab' => 'packages'])
            ->assertSee('Only full administrators can start updates.')
            ->call('askPackages', 'all')->call('confirm')
            ->assertSet('refused', 'Only full administrators can update system packages.')
            ->call('setAutoUpdates', false)
            ->assertSet('refused', 'Only full administrators can change automatic updates.')
            ->call('askReboot')->call('confirm')
            ->assertSet('refused', 'Only full administrators can restart the server.');
        $this->assertSame(0, ComponentOperation::count());
        $this->assertSame([], $this->agent->called('packages.auto'));
        $this->assertSame([], $this->agent->called('system.reboot'));
    }

    public function test_restart_when_an_upgrade_asks_for_it(): void
    {
        $this->packages['reboot'] = ['required' => true, 'since' => now()->subHours(3)->toIso8601String(), 'packages' => ['linux-image-6.8.0-90-generic', 'libssl3t64']];

        Livewire::test(ComponentIndex::class, ['tab' => 'packages'])
            ->assertSee('The server needs a restart')
            ->assertSee('linux-image-6.8.0-90-generic, libssl3t64')
            ->call('askReboot')
            ->assertSee('Restart the server?')
            ->call('confirm')
            ->assertDispatched('toast', fn ($name, $p) => $p['message'] === 'The server will restart in 1 minute.' && $p['undo']['method'] === 'abortReboot')
            ->call('abortReboot')
            ->assertDispatched('toast', fn ($name, $p) => $p['message'] === 'The server restart was cancelled.');
        $this->assertSame([[], ['cancel' => true]], $this->agent->called('system.reboot'));

        $this->packages['reboot']['scheduled'] = now()->addMinute()->toIso8601String();
        app(SystemPackages::class)->forget();
        Livewire::test(ComponentIndex::class, ['tab' => 'packages'])
            ->assertSee('will restart')
            ->assertSee('Cancel the restart');
    }

    public function test_turns_automatic_security_updates_off_with_undo(): void
    {
        Livewire::test(ComponentIndex::class, ['tab' => 'packages'])
            ->call('setAutoUpdates', false)
            ->assertDispatched('toast', fn ($name, $p) => $p['message'] === 'Security updates will no longer be installed automatically.' && $p['undo']['args'] === [true]);
        $this->assertSame([['enabled' => false]], $this->agent->called('packages.auto'));

        $this->packages['auto'] = ['installed' => true, 'enabled' => false];
        Livewire::test(ComponentIndex::class, ['tab' => 'packages'])
            ->assertSee('Security updates arrive only when you install them here.')
            ->assertSee('Off');
    }

    public function test_upgrade_is_closed_only_once_the_agent_is_done(): void
    {
        $op = ComponentOperation::create(['component' => SystemPackages::COMPONENT, 'action' => SystemPackages::ACTION, 'run' => 'pabc', 'status' => 'running']);
        $this->travel(20)->minutes();
        $this->components['packages_busy'] = 'upgrade';
        app(Components::class)->statuses();
        $this->assertSame('running', $op->fresh()->status);

        unset($this->components['packages_busy']);
        app(Components::class)->statuses();
        $this->assertSame('succeeded', $op->fresh()->status);
    }

    public function test_dashboard_shows_waiting_security_updates_and_restarts(): void
    {
        $this->get(route('dashboard'))->assertOk()
            ->assertSee('Updates')
            ->assertSee('1 security update')
            ->assertSee('1 system security update is waiting')
            ->assertSee('Go to system updates');

        $this->packages['reboot'] = ['required' => true, 'packages' => ['linux-image-6.8.0-90-generic']];
        app(SystemPackages::class)->forget();
        $this->get(route('dashboard'))->assertOk()
            ->assertSee('The server needs a restart and 1 security update is waiting')
            ->assertSee('linux-image-6.8.0-90-generic');

        $this->packages['reboot'] = ['required' => false];
        $this->packages['packages'] = [];
        app(SystemPackages::class)->forget();
        $this->get(route('dashboard'))->assertOk()->assertSee('System up to date');
    }
}
