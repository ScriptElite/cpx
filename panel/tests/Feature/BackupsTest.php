<?php

namespace Tests\Feature;

use App\Enums\SiteStatus;
use App\Jobs\DeleteSite;
use App\Jobs\PurgeBackup;
use App\Jobs\PurgeCustomer;
use App\Jobs\RestoreBackup;
use App\Jobs\RunBackup;
use App\Jobs\SyncDnsZone;
use App\Livewire\Backups\BackupIndex;
use App\Livewire\Sites\SiteIndex;
use App\Livewire\Sites\SiteShow;
use App\Models\Backup;
use App\Models\BackupItem;
use App\Models\BackupRestore;
use App\Models\BackupTarget;
use App\Models\Customer;
use App\Models\Database;
use App\Models\DatabaseUser;
use App\Models\DnsZone;
use App\Models\Mailbox;
use App\Models\MailDomain;
use App\Models\Setting;
use App\Models\Site;
use App\Models\SystemUser;
use App\Models\User;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Services\Backups\Backups;
use App\Services\Backups\BackupSettings;
use App\Services\Backups\Restores;
use App\Services\Customers\Customers;
use App\Services\Customers\Quotas;
use App\Services\Dns\Zones;
use App\Services\Mail\MailSettings;
use App\Support\When;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\Support\FakeAgent;
use Tests\TestCase;

/**
 * 备份：整台服务器与站点备份（含面板自身数据库），
 * 目标在保存前会先测试，计划任务带增量
 * 链与保留策略，恢复（恢复到在用站点并先做安全备份，
 * 或重建已删除的站点），带撤销的删除、导入、下载，以及
 * 客户在其套餐范围内的自有备份。
 */
class BackupsTest extends TestCase
{
    use RefreshDatabase;

    private FakeAgent $agent;

    private Site $site;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Process::fake(['*pg_dump*' => Process::result('-- dump')]);
        $this->agent = new FakeAgent([
            'backup.create' => fn ($p) => [
                'key' => $p['key'],
                'items' => array_map(fn ($i) => ['name' => $i['name'], 'size' => 1000, 'parts' => $i['name'] === 'panel' ? ['database' => 10, 'settings' => 5] : ['files' => 600, 'databases' => 300, 'mail' => 100],
                    'skipped' => [], 'incremental' => ($p['incremental'] && $i['name'] !== 'panel') ? ['files', 'mail'] : [], 'warnings' => []], $p['items']),
                'size' => 1000 * count($p['items']),
                'local' => ! isset($p['target']) || $p['keep_local'],
                'remote' => isset($p['target']),
                'encrypted' => isset($p['passphrase']),
                'seconds' => 12,
            ],
            'backup.restore' => ['restored' => ['files', 'databases'], 'skipped' => []],
            'backup.delete' => ['deleted' => true],
            'backup.upload.write' => fn ($p) => ['size' => $p['offset'] + strlen(base64_decode($p['data']))],
            'backup.target.test' => ['ok' => true],
            'backup.status' => ['path' => '/var/lib/cpx/backups', 'used' => 4096, 'total' => 1 << 34, 'free' => 1 << 33, 'public_key' => 'ssh-ed25519 AAAAC3Nza cpx-backup', 'busy' => false],
            'backup.run.read' => ['data' => "▸ Backup started\n✓ Backup completed\n", 'offset' => 40, 'size' => 40],
            'site.apply' => ['uid' => 1001, 'home' => '/home/coffee', 'document_root' => '/home/coffee/web/coffeeshop.com/public_html'],
            'php.versions' => ['8.3', '8.4'],
            'mail.domain.apply' => ['dkim' => ['name' => 'cpx._domainkey', 'record' => 'v=DKIM1; k=rsa; p=abc']],
            'dns.zone.apply' => [],
        ]);
        $this->app->instance(AgentClient::class, $this->agent);
        $this->site = Site::factory()->create(['domain' => 'coffeeshop.com', 'provisioned_at' => now()]);
        $this->site->systemUser->update(['name' => 'coffee']);
        $this->actingAs(User::factory()->create());
    }

    /**
     * 带有数据库及其用户、一个邮箱和一个 DNS 区域的站点。
     */
    private function fullSite(): void
    {
        $db = Database::factory()->forSite($this->site, 'shop')->create();
        $user = DatabaseUser::create(['server' => 'mysql', 'name' => 'coffee_app', 'system_user_id' => $this->site->system_user_id, 'hosts' => ['10.0.0.5']]);
        $user->databases()->attach($db->id, ['access' => 'all']);
        $mail = MailDomain::factory()->create(['name' => $this->site->domain, 'site_id' => $this->site->id]);
        Mailbox::factory()->create(['mail_domain_id' => $mail->id, 'name' => 'info']);
        $zone = DnsZone::factory()->create(['name' => $this->site->domain, 'site_id' => $this->site->id, 'dnssec' => true, 'dnssec_key' => 'Private-key-format: v1.2']);
        $zone->records()->create(['name' => '@', 'type' => 'A', 'content' => '203.0.113.10', 'ttl' => 3600]);
        $zone->records()->create(['name' => 'www', 'type' => 'CNAME', 'content' => 'coffeeshop.com.', 'ttl' => 3600]);
    }

    private function serverBackup(string $trigger = 'manual', ?Carbon $at = null): Backup
    {
        if ($at !== null) {
            Carbon::setTestNow($at);
        }
        $backup = app(Backups::class)->startServer(null, $trigger);
        $this->assertInstanceOf(Backup::class, $backup);
        app(Backups::class)->take($backup->fresh());

        return $backup->fresh('items');
    }

    public function test_the_page_shows_backups_targets_and_the_schedule(): void
    {
        $this->serverBackup();

        $this->get('/backups')->assertOk()->assertSee('Whole server')->assertSee('Back up now')->assertSee('1 site + panel');
        $this->get('/backups?tab=destinations')->assertOk()->assertSee('Local disk')->assertSee('Add destination');
        $this->get('/backups?tab=schedule')->assertOk()->assertSee('Every day')->assertSee('Retention');
        $this->get('/')->assertOk()->assertSee('Last server backup');
    }

    public function test_a_server_backup_takes_every_site_and_the_panel(): void
    {
        $this->fullSite();
        $other = Site::factory()->create(['domain' => 'blog.example.com', 'provisioned_at' => now()]);
        Site::factory()->create(['domain' => 'new.example.com']);

        Livewire::test(BackupIndex::class)
            ->call('openBackup')
            ->assertSet('backupScope', 'server')
            ->call('startBackup')
            ->assertHasNoErrors()
            ->assertSee('Backing up the whole server');
        Queue::assertPushed(RunBackup::class, fn ($job) => $job->connection === 'backups' && $job->queue === 'backups');
        $backup = Backup::firstOrFail();
        app(Backups::class)->take($backup);

        $call = $this->agent->called('backup.create')[0];
        $this->assertSame('server', $call['scope']);
        $this->assertFalse($call['chain'], 'manual backups do not move the incremental chain');
        $this->assertSame(['blog.example.com', 'coffeeshop.com', 'panel'], array_column($call['items'], 'name'));
        $coffee = collect($call['items'])->firstWhere('name', 'coffeeshop.com');
        $this->assertSame(['domain' => 'coffeeshop.com', 'user' => 'coffee'], $coffee['site']);
        $this->assertSame([['server' => 'mysql', 'name' => 'coffee_shop']], $coffee['databases']);
        $this->assertSame([['server' => 'mysql', 'name' => 'coffee_app']], $coffee['database_users']);
        $this->assertTrue($coffee['mail']);
        $this->assertTrue($coffee['home']);
        $this->assertSame('info', $coffee['meta']['mail']['mailboxes'][0]['name']);
        $this->assertSame([['database' => 'coffee_shop', 'access' => 'all']], $coffee['meta']['database_users'][0]['grants']);
        $this->assertCount(2, $coffee['meta']['dns']['records']);
        // DNSSEC 密钥会一并带上，可在另一台服务器上读取。
        $this->assertSame([true, 'Private-key-format: v1.2'], [$coffee['meta']['dns']['zone']['dnssec'], $coffee['meta']['dns']['zone']['dnssec_key']]);
        // 面板数据库和 .env 已为其归档而上传。
        $panel = collect($call['items'])->firstWhere('name', 'panel');
        $this->assertArrayHasKey('panel.sql.gz', (array) $panel['uploads']);
        $this->assertNotEmpty($this->agent->called('backup.upload.write'));
        Process::assertRan(fn ($p) => str_contains(implode(' ', (array) $p->command), 'pg_dump'));

        $backup->refresh();
        $this->assertSame('succeeded', $backup->status);
        $this->assertSame(3000, $backup->size);
        $this->assertSame(3, $backup->items()->where('status', 'succeeded')->count());
        $this->assertSame($other->id, $backup->items()->where('name', 'blog.example.com')->value('site_id'));
    }

    public function test_a_failed_archive_makes_the_backup_partial_and_shows_on_the_dashboard(): void
    {
        $this->agent->answers['backup.create'] = fn ($p) => ['items' => [
            ['name' => 'coffeeshop.com', 'error' => 'database coffee_shop: mysqldump failed'],
            ['name' => 'panel', 'size' => 10, 'parts' => ['database' => 10]],
        ], 'size' => 10, 'local' => true];

        $backup = $this->serverBackup();

        $this->assertSame('partial', $backup->status);
        $problems = app(Backups::class)->problems();
        $this->assertStringContainsString('1 archive could not be taken in the last server backup: coffeeshop.com', $problems[0]['text']);
        $this->get('/')->assertSee('1 archive could not be taken');
        $this->get('/backups')->assertSee('Partly taken');
    }

    public function test_a_failed_agent_call_fails_the_backup(): void
    {
        $this->agent->answers['backup.create'] = AgentException::rpcError('backup.create', -32000, 'no space left on device');

        $backup = $this->serverBackup();

        $this->assertSame('failed', $backup->status);
        $this->assertSame('no space left on device', $backup->error);
        $this->assertSame('crit', app(Backups::class)->problems()[0]['level']);
    }

    public function test_one_backup_runs_at_a_time(): void
    {
        app(Backups::class)->startServer(null);

        $this->assertSame(Backups::BUSY, app(Backups::class)->startServer(null));
        Livewire::test(BackupIndex::class)->call('openBackup')->set('backupScope', 'site')->set('backupSite', $this->site->id)
            ->call('startBackup')->assertHasErrors('backupSite');
    }

    public function test_a_target_is_tested_before_it_is_saved(): void
    {
        $this->agent->answers['backup.target.test'] = AgentException::rpcError('backup.target.test', -32000, 'writing a test file failed: S3 PUT: 403 AccessDenied');

        Livewire::test(BackupIndex::class)
            ->call('openTarget')
            ->set('tName', 'Wasabi')
            ->set('tProvider', 'wasabi')
            ->assertSet('tEndpoint', 's3.eu-central-2.wasabisys.com')
            ->set('tBucket', 'cpx-backup')
            ->set('tAccessKey', 'AKIA1')
            ->set('tSecretKey', 'secret')
            ->call('saveTarget')
            ->assertHasErrors('tName')
            ->assertSee('403 AccessDenied');
        $this->assertSame(0, BackupTarget::withTrashed()->count());

        $this->agent->answers['backup.target.test'] = ['ok' => true];
        Livewire::test(BackupIndex::class)
            ->call('openTarget')->set('tName', 'Wasabi')->set('tProvider', 'wasabi')->set('tBucket', 'cpx-backup')
            ->set('tAccessKey', 'AKIA1')->set('tSecretKey', 'secret')
            ->call('saveTarget')->assertHasNoErrors();
        $target = BackupTarget::firstOrFail();
        $this->assertSame('ok', $target->status);
        $this->assertSame('secret', $target->config['secret_key']);
        $this->assertStringNotContainsString('secret', (string) $target->getRawOriginal('config'), 'keys are stored encrypted');
        $spec = $this->agent->called('backup.target.test')[1];
        $this->assertSame(['s3', 'cpx-backup', 'cpx/'.BackupTarget::serverName()], [$spec['type'], $spec['bucket'], $spec['prefix']]);
    }

    public function test_an_sftp_target_learns_the_servers_host_key_and_shows_the_agents_key(): void
    {
        $this->agent->answers['backup.target.test'] = ['ok' => true, 'host_key' => 'ssh-ed25519 AAAAhost', 'fingerprint' => 'SHA256:abc'];

        Livewire::test(BackupIndex::class)
            ->call('openTarget')->set('tType', 'sftp')
            ->assertSee('ssh-ed25519 AAAAC3Nza cpx-backup')
            ->set('tName', 'Backup server')->set('tHost', 'backup.example.com')->set('tUser', 'cpx')
            ->call('saveTarget')->assertHasNoErrors();

        $target = BackupTarget::firstOrFail();
        $this->assertSame('ssh-ed25519 AAAAhost', $target->config['host_key']);
        $this->assertSame('ssh-ed25519 AAAAhost', $target->agentSpec()['host_key']);
    }

    public function test_cloud_targets_use_their_presets_and_keep_their_explicit_type(): void
    {
        $presets = [
            'cos' => ['cos.ap-shanghai.myqcloud.com', 'ap-shanghai', false],
            'qiniu' => ['s3.cn-east-1.qiniucs.com', 'cn-east-1', true],
            'upyun' => ['s3.api.upyun.com', 'us-east-1', true],
            'r2' => ['', 'auto', true],
        ];
        foreach ($presets as $type => [$endpoint, $region, $pathStyle]) {
            $page = Livewire::test(BackupIndex::class)
                ->call('openTarget')->set('tType', $type)
                ->assertSet('tEndpoint', $endpoint)->assertSet('tRegion', $region)->assertSet('tPathStyle', $pathStyle)
                ->set('tName', $type)->set('tBucket', 'cpx-backup')
                ->set('tAccessKey', 'AKIA1')->set('tSecretKey', 'secret');
            if ($type === 'r2') {
                $page->call('saveTarget')->assertHasErrors('tEndpoint')
                    ->set('tEndpoint', 'account-id.r2.cloudflarestorage.com');
            }
            $page->call('saveTarget')->assertHasNoErrors();

            $target = BackupTarget::where('type', $type)->firstOrFail();
            $this->assertSame($type, $target->agentSpec()['type']);
            $spec = $this->agent->called('backup.target.test');
            $this->assertSame($type, $spec[array_key_last($spec)]['type']);
        }

        $legacy = BackupTarget::create(['name' => 'Old R2', 'type' => 's3', 'config' => ['provider' => 'r2', 'region' => 'auto', 'bucket' => 'cpx-backup', 'access_key' => 'a', 'secret_key' => 'b', 'path_style' => true]]);
        $this->assertSame(['s3', 'auto'], [$legacy->agentSpec()['type'], $legacy->agentSpec()['region']]);
    }

    public function test_an_ftp_target_keeps_its_password_encrypted_and_when_editing_leaves_it_blank(): void
    {
        Livewire::test(BackupIndex::class)
            ->call('openTarget')->set('tType', 'ftp')
            ->assertSet('tPort', 21)
            ->set('tName', 'FTP backup')->set('tHost', 'ftp.example.com')->set('tUser', 'backup@example.com')
            ->set('tPassword', 'very secret')->set('tPassive', false)->set('tTLS', true)
            ->call('saveTarget')->assertHasNoErrors();

        $target = BackupTarget::firstOrFail();
        $this->assertSame('very secret', $target->config['password']);
        $this->assertStringNotContainsString('very secret', (string) $target->getRawOriginal('config'));
        $this->assertStringNotContainsString('very secret', $target->address());
        $spec = $target->agentSpec();
        $this->assertSame(['ftp', 21, 'very secret', false, true], [$spec['type'], $spec['port'], $spec['password'], $spec['passive'], $spec['tls']]);

        Livewire::test(BackupIndex::class)
            ->call('openTarget', $target->id)->assertSet('tPassword', '')
            ->set('tName', 'FTP backup new')->call('saveTarget')->assertHasNoErrors();
        $this->assertSame('very secret', $target->fresh()->config['password']);
        $calls = $this->agent->called('backup.target.test');
        $this->assertSame('very secret', $calls[array_key_last($calls)]['password']);
    }

    public function test_remote_copies_are_encrypted_and_the_local_copy_goes(): void
    {
        $target = BackupTarget::create(['name' => 'MinIO', 'type' => 's3', 'config' => ['endpoint' => 'http://127.0.0.1:9000', 'bucket' => 'backups', 'access_key' => 'a', 'secret_key' => 'b', 'path_style' => true, 'folder' => 'cpx'], 'status' => 'ok']);
        app(BackupSettings::class)->save(['target_id' => $target->id]);

        $backup = $this->serverBackup();

        $call = $this->agent->called('backup.create')[0];
        $this->assertSame('backups', $call['target']['bucket']);
        $this->assertFalse($call['keep_local']);
        $this->assertSame(app(BackupSettings::class)->passphrase(), $call['passphrase']);
        $this->assertTrue($backup->remote && $backup->encrypted && ! $backup->local);
        $this->assertSame('MinIO', $backup->destinationLabel());
        $this->assertSame(app(BackupSettings::class)->passphrase(), $backup->passphrase);
    }

    public function test_the_schedule_takes_a_full_backup_then_incrementals_and_restores_the_chain(): void
    {
        // 周日 03:00 全量，之后几天做增量。
        $sunday = Carbon::parse('2026-10-18 03:05', config('app.timezone'));
        Carbon::setTestNow($sunday);
        $this->artisan('cpx:backups')->assertSuccessful();
        $full = Backup::firstOrFail();
        $this->assertSame(['full', 'scheduled'], [$full->type, $full->trigger]);
        app(Backups::class)->take($full);
        $this->assertTrue($this->agent->called('backup.create')[0]['chain']);
        $this->assertFalse(app(Backups::class)->due(now()), 'one backup per slot');

        $monday = $this->serverBackup('scheduled', $sunday->copy()->addDay());
        $tuesday = $this->serverBackup('scheduled', $sunday->copy()->addDays(2));
        $this->assertSame(['incremental', $monday->id], [$tuesday->type, $tuesday->base_id]);
        $this->assertTrue($this->agent->called('backup.create')[2]['incremental']);
        $this->assertSame($monday->key, $this->agent->called('backup.create')[2]['base']);

        $item = $tuesday->items->firstWhere('name', 'coffeeshop.com');
        $chain = app(Backups::class)->chain($item);
        $this->assertSame([$full->id, $monday->id, $tuesday->id], array_map(fn ($i) => $i->backup_id, $chain));

        // 删除全量备份会连同其后续备份一起删除，可撤销。
        $page = Livewire::test(BackupIndex::class)->call('askDelete', $full->id)->assertSee('2 incremental backups');
        $page->call('delete');
        $this->assertSame(3, Backup::where('status', 'deleted')->count());
        Queue::assertPushed(PurgeBackup::class, 3);
        $page->call('undoDelete', Backup::pluck('id')->all());
        $this->assertSame(0, Backup::where('status', 'deleted')->count());
        Carbon::setTestNow();
    }

    public function test_retention_keeps_the_newest_days_weeks_and_months_with_their_chains(): void
    {
        app(BackupSettings::class)->save(['keep_daily' => 2, 'keep_weekly' => 1, 'keep_monthly' => 0]);
        $start = Carbon::parse('2026-10-04 03:00', config('app.timezone'));
        $made = [];
        foreach (range(0, 9) as $day) {
            $made[] = $this->serverBackup('scheduled', $start->copy()->addDays($day));
        }
        Carbon::setTestNow();

        // 保留最近两天的备份，以及它们所基于的周日全量备份。
        $kept = Backup::orderBy('id')->pluck('created_at')->map(fn ($d) => $d->format('m-d'))->all();
        $this->assertSame(['10-11', '10-12', '10-13'], $kept);
        $this->assertContains(['key' => $made[0]->key, 'local' => true], array_map(fn ($c) => array_intersect_key($c, ['key' => 1, 'local' => 1]), $this->agent->called('backup.delete')));
    }

    public function test_restoring_a_live_site_backs_it_up_first_and_can_be_undone(): void
    {
        $this->fullSite();
        $backup = $this->serverBackup();
        $item = $backup->items->firstWhere('name', 'coffeeshop.com');
        DnsZone::where('name', 'coffeeshop.com')->first()->records()->where('type', 'A')->update(['content' => '198.51.100.1']);

        Livewire::test(BackupIndex::class)
            ->call('openRestore', $backup->id)
            ->assertSet('restoreItemId', $item->id)
            ->assertSee('Back up the current state first')
            ->set('restoreParts', ['files', 'databases', 'dns'])
            ->call('restore')
            ->assertHasNoErrors();
        Queue::assertPushed(RestoreBackup::class);
        $restore = BackupRestore::firstOrFail();
        app(Restores::class)->run($restore);
        $restore->refresh();

        $this->assertSame('succeeded', $restore->status, (string) $restore->error);
        $safety = $restore->safetyBackup;
        $this->assertSame(['site', 'safety', 'succeeded'], [$safety->scope, $safety->trigger, $safety->status]);
        $call = $this->agent->called('backup.restore')[0];
        $this->assertSame(['files', 'home', 'databases', 'laravel'], $call['parts']);
        $this->assertSame([['key' => $backup->key, 'name' => 'coffeeshop.com']], $call['chain']);
        $this->assertSame([['server' => 'mysql', 'name' => 'coffee_shop']], $call['databases']);
        $this->assertSame([['server' => 'mysql', 'name' => 'coffee_app', 'hosts' => ['10.0.0.5'], 'grants' => [['database' => 'coffee_shop', 'access' => 'all']]]], $call['database_users']);
        $this->assertSame('203.0.113.10', DnsZone::where('name', 'coffeeshop.com')->first()->records()->where('type', 'A')->value('content'));
        Queue::assertPushed(SyncDnsZone::class);

        // 撤销会把安全备份放回，不会再额外创建一份。
        Livewire::test(BackupIndex::class)->call('undoRestore', $restore->id);
        $undo = BackupRestore::latest('id')->first();
        $this->assertSame($safety->items()->value('id'), $undo->backup_item_id);
        $this->assertFalse($undo->result['safety']);
    }

    public function test_a_deleted_site_is_created_again_from_its_backup(): void
    {
        app(MailSettings::class)->saveServer(['state' => 'ready', 'setup_at' => now()->toIso8601String()]);
        $this->fullSite();
        $backup = $this->serverBackup();
        $item = $backup->items->firstWhere('name', 'coffeeshop.com');
        // 站点及其全部内容都已消失。
        MailDomain::query()->delete();
        DnsZone::query()->delete();
        DatabaseUser::query()->forceDelete();
        Database::query()->forceDelete();
        $this->site->delete();
        SystemUser::where('name', 'coffee')->delete();

        Livewire::test(BackupIndex::class)
            ->call('openRestore', $backup->id, $item->id)
            ->assertSee('This site no longer exists')
            ->set('restoreParts', ['files', 'databases', 'mail', 'dns'])
            ->call('restore')->assertHasNoErrors();
        $restore = BackupRestore::firstOrFail();
        app(Restores::class)->run($restore);
        $restore->refresh();

        $this->assertSame('succeeded', $restore->status, (string) $restore->error);
        $this->assertTrue($restore->recreated);
        $this->assertNull($restore->safety_backup_id);
        $site = Site::where('domain', 'coffeeshop.com')->firstOrFail();
        $this->assertSame('coffee', $site->systemUser->name);
        $this->assertSame('8.4', $site->php_version);
        $this->assertNotNull($site->provisioned_at);
        $this->assertSame('coffee_app', DatabaseUser::where('system_user_id', $site->system_user_id)->value('name'));
        $this->assertSame('coffee_shop', Database::where('site_id', $site->id)->value('name'));
        $this->assertSame(['info'], MailDomain::where('name', $site->domain)->first()->mailboxes()->pluck('name')->all());
        $zone = DnsZone::where('name', $site->domain)->first();
        $this->assertSame(2, $zone->records()->count());
        $this->assertTrue($zone->dnssec);
        $this->assertSame('Private-key-format: v1.2', $zone->dnssec_key, 'the same key keeps the DS record valid');
        $this->assertSame('site.apply', $this->agent->methods()[array_search('backup.restore', $this->agent->methods(), true) - 1] ?? 'site.apply');
    }

    public function test_an_incremental_with_a_missing_link_cannot_be_restored(): void
    {
        $sunday = Carbon::parse('2026-10-18 03:00', config('app.timezone'));
        $full = $this->serverBackup('scheduled', $sunday);
        $monday = $this->serverBackup('scheduled', $sunday->copy()->addDay());
        Carbon::setTestNow();
        $full->update(['status' => 'deleted']);

        $item = $monday->items->firstWhere('name', 'coffeeshop.com');
        $this->assertStringContainsString('previous backup this incremental backup depends on no longer exists', app(Restores::class)->start($item, ['files'], true, null));
    }

    public function test_customers_back_up_and_restore_only_their_own_sites_within_the_package(): void
    {
        $customer = Customer::factory()->withLogin()->create(['username' => 'clinic']);
        $customer->package->update(['max_backups' => 1]);
        $mine = Site::factory()->for(app(Customers::class)->account($customer))->create(['domain' => 'blueclinic.com', 'provisioned_at' => now()]);
        $server = $this->serverBackup();
        $this->actingAs($customer->user);

        $this->get('/backups')->assertOk()->assertSee('blueclinic.com')->assertDontSee('coffeeshop.com')->assertDontSee('Destinations');
        $this->get('/backups?tab=destinations')->assertOk()->assertDontSee('Add destination');
        Livewire::test(BackupIndex::class)->call('openTarget')->assertForbidden();
        Livewire::test(BackupIndex::class)->call('openImport')->assertForbidden();

        // 不是别人的站点，也不是服务器备份。
        Livewire::test(BackupIndex::class)->call('openBackup')->set('backupScope', 'server')->set('backupSite', $this->site->id)
            ->call('startBackup')->assertHasErrors('backupSite');
        $this->assertSame(1, Backup::count());
        Livewire::test(BackupIndex::class)->call('openBackup')->assertSet('backupSite', $mine->id)->call('startBackup')->assertHasNoErrors();
        $own = Backup::latest('id')->first();
        $this->assertSame(['site', $customer->id], [$own->scope, $own->customer_id]);
        app(Backups::class)->take($own);
        $this->assertSame('1 / 1', app(Quotas::class)->report($customer->fresh())['backups']['text']);
        $this->assertStringContainsString('backup limit', (string) app(Backups::class)->startSite($mine, $customer->user));

        // 他们的服务器备份归档可以，另一个站点的则不行。
        $theirs = $server->items->firstWhere('name', 'coffeeshop.com');
        $this->assertSame([], BackupItem::visibleTo($customer->user)->whereKey($theirs->id)->pluck('id')->all());
        $this->get(route('backups.download', $theirs))->assertNotFound();
        $this->get(route('backups.download', $server->items->firstWhere('name', 'panel')))->assertNotFound();
        $this->assertSame('This backup does not belong to one of your sites.', app(Restores::class)->refusal($customer->user, $theirs, $this->site));
        Livewire::test(BackupIndex::class)->call('openRestore', $own->id)->assertSee('blueclinic.com')
            ->set('restoreParts', ['files'])->call('restore')->assertHasNoErrors();

        // 他们删除自己的备份，而不是服务器的备份。
        Livewire::test(BackupIndex::class)->call('askDelete', $server->id)->assertSet('deleteId', null);
        Livewire::test(BackupIndex::class)->call('askDelete', $own->id)->assertSet('deleteId', $own->id)->call('delete');
        $this->assertSame('deleted', $own->fresh()->status);
    }

    public function test_a_package_without_backups_has_no_page_and_its_sites_are_left_out(): void
    {
        $customer = Customer::factory()->withLogin()->create(['username' => 'clinic']);
        $customer->package->update(['allow_backups' => false]);
        Site::factory()->for(app(Customers::class)->account($customer))->create(['domain' => 'blueclinic.com', 'provisioned_at' => now()]);

        $this->serverBackup();
        $this->assertSame(['coffeeshop.com', 'panel'], array_column($this->agent->called('backup.create')[0]['items'], 'name'));

        $this->actingAs($customer->user);
        $this->get('/backups')->assertForbidden();
        $this->get('/')->assertDontSee('Backups');
    }

    public function test_downloads_stream_the_archive_and_remote_only_ones_are_fetched_first(): void
    {
        $backup = $this->serverBackup();
        $item = $backup->items->firstWhere('name', 'coffeeshop.com');
        $this->agent->answers['backup.read'] = ['data' => base64_encode('TAR'), 'offset' => 3, 'size' => 3];

        $response = $this->get(route('backups.download', $item));
        $response->assertOk();
        $this->assertSame('TAR', $response->streamedContent());
        $this->assertStringContainsString('coffeeshop.com-', $response->headers->get('content-disposition'));

        $target = BackupTarget::create(['name' => 'B2', 'type' => 's3', 'config' => ['bucket' => 'backups', 'access_key' => 'a', 'secret_key' => 'b'], 'status' => 'ok']);
        $backup->update(['local' => false, 'remote' => true, 'target_id' => $target->id]);
        $this->get(route('backups.download', $item))->assertNotFound();
        Livewire::test(BackupIndex::class)->call('fetch', $backup->id);
        $this->assertSame(['coffeeshop.com', 'panel'], $this->agent->called('backup.fetch')[0]['names']);
        $this->assertNotNull($backup->fresh()->cached_at);
        $this->get(route('backups.download', $item))->assertOk();

        // 取回的副本会在一天后被清理。
        $this->travel(25)->hours();
        app(Backups::class)->dropCaches();
        $this->assertNull($backup->fresh()->cached_at);
    }

    public function test_an_archive_from_another_server_is_imported_and_an_incremental_alone_is_refused(): void
    {
        $this->agent->answers['backup.import'] = fn ($p) => ['manifest' => ['version' => 1, 'kind' => 'site', 'name' => 'old.example.com', 'server' => 'srv-old', 'created' => '2026-10-10T03:00:00Z', 'parts' => ['files' => 10]], 'meta' => ['version' => 1, 'site' => ['domain' => 'old.example.com']], 'size' => 2048];

        Livewire::test(BackupIndex::class)->call('openImport')->set('importFrom', 'folder')->call('importFile', 'old.example.com.tar')->assertHasNoErrors();

        $backup = Backup::firstOrFail();
        $this->assertSame(['import', 'srv-old', 'site'], [$backup->trigger, $backup->source_host, $backup->scope]);
        $this->assertSame('old.example.com', $backup->items()->value('name'));
        $this->assertSame(['files'], $backup->items()->first()->restorable());

        $this->agent->answers['backup.import'] = ['manifest' => ['version' => 1, 'kind' => 'site', 'name' => 'old.example.com', 'incremental' => ['files']], 'size' => 10];
        Livewire::test(BackupIndex::class)->call('openImport')->call('importFile', 'artimli.tar')->assertHasErrors('importPassphrase');
        $this->assertSame(1, Backup::count());
    }

    public function test_backups_found_on_a_target_are_listed_with_their_chain(): void
    {
        $target = BackupTarget::create(['name' => 'B2', 'type' => 's3', 'config' => ['bucket' => 'backups', 'access_key' => 'a', 'secret_key' => 'b', 'folder' => 'cpx'], 'status' => 'ok']);
        $d = fn ($key, $created, $incr) => ['path' => 'srv-old', 'encrypted' => true, 'descriptor' => ['version' => 1, 'key' => $key, 'server' => 'srv-old', 'scope' => 'server', 'created' => $created, 'incremental' => $incr, 'encrypted' => true,
            'items' => [['name' => 'old.example.com', 'size' => 100, 'parts' => ['files' => 100], 'incremental' => $incr ? ['files'] : []]]]];
        $this->agent->answers['backup.scan'] = [$d('k3', '2026-10-13T03:00:00Z', true), $d('k2', '2026-10-12T03:00:00Z', true), $d('k1', '2026-10-11T03:00:00Z', false), $d('k0', '2026-10-04T03:00:00Z', false)];

        $page = Livewire::test(BackupIndex::class)->call('openImport')->set('importFrom', 'target')->set('scanTargetId', $target->id)->call('scanTarget')->assertSee('srv-old');
        $this->assertSame('cpx', $this->agent->called('backup.scan')[0]['target']['prefix']);
        $page->call('adopt', 'k3')->assertHasErrors('importPassphrase');
        $page->set('importPassphrase', 'old-server-password')->call('adopt', 'k3')->assertHasNoErrors();

        $this->assertSame(['k1', 'k2', 'k3'], Backup::orderBy('id')->pluck('key')->all());
        $item = Backup::where('key', 'k3')->first()->items()->first();
        $this->assertSame(['k1', 'k2', 'k3'], array_map(fn ($i) => $i->backup->key, app(Backups::class)->chain($item)));
        $ref = app(Backups::class)->chainRef($item);
        $this->assertSame('cpx/srv-old', $ref['target']['prefix']);
        $this->assertSame('old-server-password', Backup::where('key', 'k3')->first()->passphrase);
    }

    public function test_the_schedule_is_saved_with_undo(): void
    {
        Livewire::test(BackupIndex::class)
            ->set('sFrequency', 'weekly')->set('sWeekday', 6)->set('sTime', '02:30')->set('sKeepDaily', 3)
            ->set('sExclude', "*/cache/*\n*.log")
            ->call('saveSchedule')->assertHasNoErrors();

        $s = app(BackupSettings::class)->schedule();
        $this->assertSame(['weekly', 6, '02:30', 3, ['*/cache/*', '*.log']], [$s['frequency'], $s['weekday'], $s['time'], $s['keep_daily'], $s['exclude']]);
        $this->assertSame('Every cumartesi at 02:30 (full on the first of the month, incremental otherwise)', app(BackupSettings::class)->summary());

        Livewire::test(BackupIndex::class)->set('sTime', '25:00')->call('saveSchedule')->assertHasErrors('sTime');
        Livewire::test(BackupIndex::class)->call('restoreSchedule', BackupSettings::DEFAULTS);
        $this->assertSame('daily', app(BackupSettings::class)->schedule()['frequency']);
        $this->assertNotNull(Setting::get('backups.schedule'));
    }

    public function test_the_site_page_links_its_backups(): void
    {
        $this->serverBackup();

        $this->get('/sites/'.$this->site->id)->assertOk()->assertSee('Last backup')->assertSee(route('sites.backups', $this->site), false);
        $this->get(route('sites.backups', $this->site))->assertOk()->assertSee('Backups')->assertSee('Download');
    }

    public function test_a_site_is_backed_up_before_it_is_deleted_and_undo_brings_it_back(): void
    {
        app(MailSettings::class)->saveServer(['state' => 'ready', 'setup_at' => now()->toIso8601String()]);
        $this->fullSite();
        $page = Livewire::test(SiteShow::class, ['site' => $this->site->id])
            ->call('openDelete')->set('confirmDomain', 'coffeeshop.com')->call('delete');
        $job = Queue::pushed(DeleteSite::class)->first();
        $this->assertSame([true, 'backups', auth()->id()], [$job->backup, $job->connection, $job->userId]);
        $job->handle($this->agent, app(Zones::class));

        $this->assertNull($this->site->fresh());
        $page->call('refreshStatus')->assertRedirect(route('sites.index'));
        $toast = session('toast');
        $this->assertSame("Site deleted. Its backup is kept in Backups for 30 days.", $toast['message']);
        $this->assertSame(['sites.site-index', 'restoreDeleted'], [$toast['undo']['name'], $toast['undo']['method']]);
        $this->assertSame('sites.site-index', Livewire::test(SiteIndex::class)->instance()->getName());
        $methods = $this->agent->methods();
        $this->assertLessThan(array_search('site.delete', $methods, true), array_search('backup.create', $methods, true));
        $create = $this->agent->called('backup.create')[0];
        $this->assertSame(['coffee_shop'], array_column($create['items'][0]['databases'], 'name'));
        $this->assertTrue($create['items'][0]['mail']);
        $this->assertArrayNotHasKey('target', $create);
        $backup = Backup::firstOrFail();
        $this->assertSame(['site', 'delete', 'succeeded', null], [$backup->scope, $backup->trigger, $backup->status, $backup->target_id]);
        $this->assertSame('Before deletion', $backup->triggerLabel());
        $item = $backup->items()->firstOrFail();
        $this->assertNull($item->site_id);
        $this->assertSame(['files', 'databases', 'mail', 'dns'], $item->restorable());
        $this->get('/backups')->assertOk()->assertSee('Before deletion')->assertSee('coffeeshop.com');
        // 区域和邮件排队的移除操作都已执行。
        DnsZone::query()->delete();
        MailDomain::query()->delete();

        Livewire::test(BackupIndex::class)->call('openRestore', $backup->id)->assertSet('restoreParts', ['files', 'databases', 'mail', 'dns']);
        Livewire::test(SiteIndex::class)->call('restoreDeleted', ...$toast['undo']['args'])->assertDispatched('toast');
        $restore = BackupRestore::firstOrFail();
        $this->assertSame(['files', 'databases', 'mail', 'dns'], $restore->parts);
        Queue::assertPushed(RestoreBackup::class);
        app(Restores::class)->run($restore);

        $this->assertSame('succeeded', $restore->fresh()->status, (string) $restore->fresh()->error);
        $site = Site::where('domain', 'coffeeshop.com')->firstOrFail();
        $this->assertSame('coffee_shop', Database::where('site_id', $site->id)->value('name'));
        $this->assertSame(['info'], MailDomain::where('name', $site->domain)->first()->mailboxes()->pluck('name')->all());
        $this->assertSame(2, DnsZone::where('name', $site->domain)->first()->records()->count());
    }

    public function test_nothing_is_deleted_when_the_backup_before_it_fails(): void
    {
        $this->agent->answers['backup.create'] = AgentException::rpcError('backup.create', -32000, 'no space left on device');
        $this->site->update(['status' => SiteStatus::Deleting]);

        (new DeleteSite($this->site, backup: true))->handle($this->agent, app(Zones::class));

        $site = $this->site->fresh();
        $this->assertSame(SiteStatus::Failed, $site->status);
        $this->assertSame('The backup before deleting could not be taken, so the site was not deleted: no space left on device', $site->last_error);
        $this->assertNotContains('site.delete', $this->agent->methods());
        // 失败的备份无法回退；它会被清理。
        $this->assertSame(0, Backup::count());
        $this->assertCount(1, $this->agent->called('backup.delete'));
    }

    public function test_a_site_whose_account_is_gone_is_deleted_with_a_backup_of_the_rest(): void
    {
        $this->fullSite();
        $this->agent->answers['site.account.status'] = ['exists' => false];
        $this->agent->answers['backup.create'] = fn ($p) => [
            'key' => $p['key'],
            'items' => [['name' => $p['items'][0]['name'], 'size' => 400, 'parts' => ['databases' => 300, 'mail' => 100],
                'skipped' => ['files' => 'The system account (coffee) is not on the server'], 'incremental' => [], 'warnings' => []]],
            'size' => 400, 'local' => true, 'remote' => false, 'encrypted' => false, 'seconds' => 3,
        ];
        $this->agent->answers['site.delete'] = ['user_removed' => true];

        $page = Livewire::test(SiteShow::class, ['site' => $this->site->id])
            ->call('openDelete')
            ->assertSet('accountGone', true)
            ->assertSet('backup', true)
            ->assertSee('is not on the server. The backup will have no files')
            ->assertSee('Databases, email and DNS are kept in Backups for 30 days')
            ->set('confirmDomain', 'coffeeshop.com')
            ->call('delete');
        $this->assertSame(['user' => 'coffee'], $this->agent->called('site.account.status')[0]);
        Queue::pushed(DeleteSite::class)->first()->handle($this->agent, app(Zones::class));

        $this->assertNull($this->site->fresh());
        $this->assertNull(SystemUser::where('name', 'coffee')->first());
        $this->assertSame('succeeded', Backup::firstOrFail()->status);
        $page->call('refreshStatus');
        $this->assertSame("Site deleted. Its system account was not on the server, so no files were backed up; the backup of the rest is kept in Backups for 30 days.", session('toast')['message']);
    }

    public function test_the_delete_dialog_says_nothing_of_the_account_when_it_is_there_or_unknown(): void
    {
        $this->agent->answers['site.account.status'] = ['exists' => true];
        Livewire::test(SiteShow::class, ['site' => $this->site->id])->call('openDelete')->assertSet('accountGone', false)->assertDontSee('The backup will have no files');
        $this->agent->answers['site.account.status'] = AgentException::rpcError('site.account.status', -32601, 'method not found');
        Livewire::test(SiteShow::class, ['site' => $this->site->id])->call('openDelete')->assertSet('accountGone', false);
    }

    public function test_without_room_for_the_backup_the_dialog_says_so_and_the_job_refuses(): void
    {
        $this->agent->answers['backup.status'] = ['free' => 2 << 30, 'used' => 0, 'total' => 10 << 30, 'public_key' => '', 'busy' => false];
        $this->site->update(['disk_bytes' => 3 << 30]);

        $this->assertStringContainsString('not enough free space', (string) app(Backups::class)->noRoomBeforeDelete($this->site));
        Livewire::test(SiteShow::class, ['site' => $this->site->id])
            ->call('openDelete')
            ->assertSet('backup', false)
            ->assertSee('not enough free space')
            ->assertSee('deleted without a backup')
            ->set('confirmDomain', 'coffeeshop.com')
            ->call('delete');
        Queue::assertPushed(DeleteSite::class, fn ($job) => ! $job->backup);

        $this->site->update(['status' => SiteStatus::Deleting]);
        (new DeleteSite($this->site, backup: true))->handle($this->agent, app(Zones::class));
        $this->assertSame(SiteStatus::Failed, $this->site->fresh()->status);
        $this->assertStringContainsString('not enough free space', $this->site->fresh()->last_error);
        $this->assertNotContains('site.delete', $this->agent->methods());

        $this->agent->answers['backup.status'] = ['free' => 5 << 30];
        $this->assertNull(app(Backups::class)->noRoomBeforeDelete($this->site));
    }

    public function test_administrators_may_skip_the_backup_and_customers_may_not(): void
    {
        Livewire::test(SiteShow::class, ['site' => $this->site->id])
            ->call('openDelete')
            ->assertSet('backup', true)
            ->assertSee('Take a backup before deleting')
            ->assertSee('30 days')
            ->set('backup', false)
            ->set('confirmDomain', 'coffeeshop.com')
            ->call('delete');
        Queue::assertPushed(DeleteSite::class, fn ($job) => ! $job->backup && $job->connection === null);

        $customer = Customer::factory()->withLogin()->create(['username' => 'clinic']);
        $mine = Site::factory()->for(app(Customers::class)->account($customer))->create(['domain' => 'blueclinic.com', 'provisioned_at' => now()]);
        $this->actingAs($customer->user);
        Livewire::test(SiteShow::class, ['site' => $mine->id])
            ->call('openDelete')
            ->assertDontSee('Take a backup before deleting<')
            ->assertSee('The site is backed up before it is deleted')
            ->set('backup', false)
            ->set('confirmDomain', 'blueclinic.com')
            ->call('delete');
        Queue::assertPushed(DeleteSite::class, fn ($job) => $job->site->is($mine) && $job->backup && $job->connection === 'backups' && $job->userId === $customer->user->id);
    }

    public function test_deleting_a_customer_with_their_sites_backs_each_up(): void
    {
        $customer = Customer::factory()->withLogin()->create(['username' => 'clinic']);
        Site::factory()->for(app(Customers::class)->account($customer))->create(['domain' => 'blueclinic.com', 'provisioned_at' => now()]);
        app(Customers::class)->delete($customer, true);
        $this->travel(Customers::UNDO_SECONDS + 10)->seconds();

        (new PurgeCustomer($customer->id))->handle(app(Customers::class));

        Queue::assertPushed(DeleteSite::class, fn ($job) => $job->site->domain === 'blueclinic.com' && $job->backup && $job->removeDatabases);
    }

    public function test_backups_taken_before_deletion_are_kept_for_the_days_set(): void
    {
        $this->site->update(['status' => SiteStatus::Deleting]);
        $this->travelTo(now()->subDays(31));
        $old = app(Backups::class)->takeBeforeDelete($this->site, null);
        $this->travelBack();
        $this->travelTo(now()->subDays(29));
        $recent = app(Backups::class)->takeBeforeDelete($this->site, null);
        $this->travelBack();
        $manual = $this->serverBackup('manual', now()->subDays(60));
        Carbon::setTestNow();

        app(Backups::class)->prune();

        $this->assertNull($old->fresh());
        $this->assertNotNull($recent->fresh());
        $this->assertNotNull($manual->fresh());
        $this->assertTrue(app(Backups::class)->expiresAt($recent)->isSameDay(now()->addDay()));
        $this->get('/backups')->assertSee('until '.When::dayMonth(app(Backups::class)->expiresAt($recent)));

        Livewire::test(BackupIndex::class)->set('sDeleteDays', 7)->call('saveSchedule')->assertHasNoErrors();
        $this->assertSame(7, app(BackupSettings::class)->schedule()['delete_days']);
        Livewire::test(BackupIndex::class)->set('sDeleteDays', 0)->call('saveSchedule')->assertHasErrors('sDeleteDays');
        app(Backups::class)->prune();
        $this->assertNull($recent->fresh());
    }
}
