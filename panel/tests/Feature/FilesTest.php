<?php

namespace Tests\Feature;

use App\Jobs\DeleteSite;
use App\Jobs\PurgeFtpAccount;
use App\Jobs\SyncFtpAccounts;
use App\Livewire\Sites\SiteFiles;
use App\Livewire\Sites\SiteFtp;
use App\Models\Customer;
use App\Models\FtpAccount;
use App\Models\LaravelApp;
use App\Models\Site;
use App\Models\User;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Services\Customers\Customers;
use App\Services\Dns\Zones;
use App\Services\Files\FileManager;
use App\Services\Files\FtpAccounts;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\Support\FakeAgent;
use Tests\TestCase;

/**
 * 文件管理器与 FTP 账户：文件操作由 Agent 以
 * 站点用户身份完成；面板负责命名站点、保持撤销可用，并将
 * SFTP 账户限制在套餐内，客户被暂停时会锁定，
 * 站点删除时一并删除。
 */
class FilesTest extends TestCase
{
    use RefreshDatabase;

    private FakeAgent $agent;

    private Site $site;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->agent = new FakeAgent([
            'files.list' => fn ($p) => ['path' => $p['path'], 'entries' => $p['path'] === '' ? [
                ['name' => 'public_html', 'path' => 'public_html', 'type' => 'dir', 'size' => 4096, 'mtime' => 1760860800, 'mode' => '755', 'owned' => true],
                ['name' => 'notes.txt', 'path' => 'notes.txt', 'type' => 'file', 'size' => 120, 'mtime' => 1760860800, 'mode' => '644', 'owned' => true],
            ] : [
                ['name' => 'index.php', 'path' => 'public_html/index.php', 'type' => 'file', 'size' => 512, 'mtime' => 1760860800, 'mode' => '644', 'owned' => true],
                ['name' => 'site.zip', 'path' => 'public_html/site.zip', 'type' => 'file', 'size' => 2048, 'mtime' => 1760860800, 'mode' => '644', 'owned' => true],
            ], 'truncated' => false],
            'files.mkdir' => fn ($p) => ['path' => ltrim($p['path'].'/'.$p['name'], '/')],
            'files.delete' => fn ($p) => ['ids' => array_map(fn ($i) => 't'.$i, array_keys($p['paths']))],
            'files.trash.restore' => fn ($p) => ['restored' => array_map(fn ($id) => ['id' => $id, 'path' => 'public_html/index.php'], $p['ids'])],
            'files.trash.list' => ['items' => [['id' => 'abc', 'path' => 'public_html/old.php', 'kind' => 'deleted', 'type' => 'file', 'size' => 10, 'deleted_at' => 1760860800]]],
            'files.rename' => fn ($p) => ['path' => trim(dirname($p['path']), '.').'/'.$p['name']],
            'files.chmod' => fn ($p) => ['changed' => 1, 'before' => [$p['paths'][0] => '644']],
            'files.search' => ['entries' => [['name' => 'config.php', 'path' => 'public_html/app/config.php', 'type' => 'file', 'size' => 10, 'mtime' => 1760860800, 'mode' => '644', 'owned' => true]], 'truncated' => false],
            'files.text' => ['content' => "<?php echo 'hello';\n", 'mtime' => 1760860800123456, 'size' => 22],
            'files.save' => ['mtime' => 1760860900000000, 'trash' => 'v1'],
            'files.upload' => fn ($p) => ['size' => strlen(base64_decode($p['data'])), 'path' => $p['final'] ? ltrim($p['path'].'/'.$p['name'], '/') : '', 'trash' => ''],
            'files.read' => fn ($p) => ['data' => base64_encode('hello'), 'offset' => 7, 'size' => 7],
            'ftp.status' => ['installed' => true, 'ready' => true, 'port' => 22, 'accounts' => 0],
            'ftp.account.apply' => fn ($p) => ['name' => $p['name'], 'folder' => '/'.$p['dir'], 'created' => true, 'port' => 22],
            'ftp.account.delete' => ['deleted' => true],
            'site.delete' => ['removed_user' => true],
        ]);
        $this->app->instance(AgentClient::class, $this->agent);
        $this->site = Site::factory()->create(['domain' => 'coffeeshop.com']);
        $this->site->systemUser->update(['name' => 'coffee']);
        $this->actingAs(User::factory()->create());
    }

    private function account(string $name = 'coffee_deploy', string $dir = 'public_html'): FtpAccount
    {
        return FtpAccount::create(['site_id' => $this->site->id, 'system_user_id' => $this->site->system_user_id, 'name' => $name, 'directory' => $dir, 'password_changed_at' => now()]);
    }

    // --- 文件管理器 ---

    public function test_the_site_page_links_the_file_manager_and_ftp_accounts(): void
    {
        $this->account();
        $this->get('/sites/'.$this->site->id)->assertOk()
            ->assertSee(route('sites.files', $this->site))
            ->assertSee(route('sites.ftp', $this->site))
            ->assertSee('1 account');
    }

    public function test_lists_the_site_folder_as_the_sites_user_and_opens_folders(): void
    {
        $this->get('/sites/'.$this->site->id.'/files')->assertOk()
            ->assertSee('File Manager')
            ->assertSee('/home/coffee/web/')
            ->assertSee('public_html')
            ->assertSee('notes.txt');
        $this->assertSame(['user' => 'coffee', 'domain' => 'coffeeshop.com', 'path' => ''], $this->agent->called('files.list')[0]);

        Livewire::test(SiteFiles::class, ['site' => $this->site->id])
            ->call('open', 'public_html')
            ->assertSet('path', 'public_html')
            ->assertSee('index.php')
            ->assertSee('Extract')
            // 点号永远无法越界；其他越界内容由 Agent 拒绝。
            ->call('open', '../../etc')
            ->assertSet('path', 'etc');
    }

    public function test_a_refusal_shows_in_words(): void
    {
        $this->agent->answers['files.list'] = AgentException::rpcError('files.list', FileManager::ERROR, 'not_found: missing: no such file or directory');

        Livewire::test(SiteFiles::class, ['site' => $this->site->id])
            ->assertSee('The folder could not be opened')
            ->assertSee('"missing" was not found');
    }

    public function test_new_folder_rename_delete_and_permissions_each_have_undo(): void
    {
        $page = Livewire::test(SiteFiles::class, ['site' => $this->site->id])
            ->call('open', 'public_html')
            ->call('openNew', 'folder')
            ->set('newName', 'images')
            ->call('create')
            ->assertSet('newKind', '')
            ->assertDispatched('toast', fn ($name, $p) => $p['message'] === 'Folder created: resimler' && $p['undo'] === ['method' => 'remove', 'args' => [['public_html/resimler']]]);
        $this->assertSame('images', $this->agent->called('files.mkdir')[0]['name']);

        $page->call('openRename', 'public_html/index.php')
            ->set('renameName', 'ana.php')
            ->call('rename')
            ->assertDispatched('toast', fn ($name, $p) => ($p['undo'] ?? null) === ['method' => 'undoRename', 'args' => ['public_html/ana.php', 'index.php']]);

        $page->set('selected', ['public_html/index.php', 'public_html/site.zip'])
            ->call('confirmDelete')
            ->assertSet('deleteOpen', true)
            ->call('delete')
            ->assertDispatched('toast', fn ($name, $p) => $p['message'] === '2 items moved to the trash.' && $p['undo'] === ['method' => 'restoreTrash', 'args' => [['t0', 't1']]]);
        $page->call('restoreTrash', ['t0', 't1']);
        $this->assertSame([['user' => 'coffee', 'domain' => 'coffeeshop.com', 'ids' => ['t0', 't1']]], $this->agent->called('files.trash.restore'));

        // 某一行自身的操作不会影响当前选择。
        $page->set('selected', ['public_html/site.zip'])
            ->call('openPermissions', 'public_html/index.php', '644')
            ->set('permMode', '600')
            ->call('chmod')
            ->assertSet('selected', ['public_html/site.zip'])
            ->assertDispatched('toast', fn ($name, $p) => ($p['undo'] ?? null) === ['method' => 'undoChmod', 'args' => [['public_html/index.php' => '644']]]);
        $page->call('openPermissions', 'public_html/index.php')->set('permMode', '9x')->call('chmod')->assertHasErrors('permMode');
        $this->assertCount(1, $this->agent->called('files.chmod'));
        $this->assertSame(['public_html/index.php'], $this->agent->called('files.chmod')[0]['paths']);
    }

    public function test_searches_below_the_folder_and_shows_the_trash(): void
    {
        Livewire::test(SiteFiles::class, ['site' => $this->site->id])
            ->set('search', 'not')
            ->assertSee('notes.txt')
            ->assertDontSee('>public_html</button>', false)
            ->call('searchAll')
            ->assertSee('config.php')
            ->assertSee('/public_html/app')
            ->set('trashOpen', true)
            ->assertSee('public_html/old.php');
        $this->assertSame('not', $this->agent->called('files.search')[0]['query']);
    }

    public function test_extracts_and_compresses_through_the_agent(): void
    {
        $this->agent->answers['files.extract'] = ['entries' => 12];
        $this->agent->answers['files.compress'] = ['path' => 'public_html/backup.zip'];

        Livewire::test(SiteFiles::class, ['site' => $this->site->id])
            ->call('open', 'public_html')
            ->call('openExtract', 'public_html/site.zip')
            ->assertSet('extractTo', 'public_html')
            ->call('extract')
            ->assertDispatched('toast', message: '12 items extracted.')
            ->set('selected', ['public_html/index.php'])
            ->call('openCompress')
            ->set('archiveName', 'backups')
            ->call('compress')
            ->assertDispatched('toast', fn ($name, $p) => ($p['undo'] ?? null) === ['method' => 'remove', 'args' => [['public_html/backup.zip']]]);
        $this->assertSame(['public_html/site.zip', 'public_html', false], array_values(array_intersect_key($this->agent->called('files.extract')[0], array_flip(['path', 'to', 'overwrite']))));
    }

    public function test_the_editor_reads_and_saves_text_with_its_version_in_the_trash(): void
    {
        $base = '/sites/'.$this->site->id.'/files';
        $this->getJson($base.'/text?path=public_html/index.php')->assertOk()
            ->assertJson(['content' => "<?php echo 'hello';\n", 'mtime' => 1760860800123456]);

        $this->postJson($base.'/save', ['path' => 'public_html/index.php', 'content' => "<?php echo 'selam';\n", 'mtime' => 1760860800123456])
            ->assertOk()->assertJson(['trash' => 'v1']);
        $save = $this->agent->called('files.save')[0];
        $this->assertSame("<?php echo 'selam';\n", base64_decode($save['data']));
        $this->assertSame(1760860800123456, $save['mtime']);

        // 期间有人修改了该文件。
        $this->agent->answers['files.save'] = AgentException::rpcError('files.save', FileManager::ERROR, 'conflict: public_html/index.php: changed since it was opened');
        $this->postJson($base.'/save', ['path' => 'public_html/index.php', 'content' => 'x', 'mtime' => 1])
            ->assertStatus(422)->assertJson(['code' => 'conflict', 'error' => 'The file changed while you were editing it. Open it again before saving.']);

        $this->postJson($base.'/save', ['path' => 'a.txt', 'content' => str_repeat('a', FileManager::MAX_EDIT + 1), 'mtime' => 0])->assertStatus(422);

        Livewire::test(SiteFiles::class, ['site' => $this->site->id])
            ->call('saved', 'public_html/index.php', 'v1')
            ->assertDispatched('toast', fn ($name, $p) => ($p['undo'] ?? null) === ['method' => 'restoreTrash', 'args' => [['v1']]]);
    }

    public function test_uploads_in_chunks_and_downloads(): void
    {
        $base = '/sites/'.$this->site->id.'/files';
        $this->call('POST', $base.'/upload?path=public_html&name=logo.png&upload=up-1&offset=0', [], [], [], ['CONTENT_TYPE' => 'application/octet-stream', 'HTTP_ACCEPT' => 'application/json'], 'abc')
            ->assertOk()->assertJson(['size' => 3, 'path' => '']);
        $this->call('POST', $base.'/upload?path=public_html&name=logo.png&upload=up-1&offset=3&final=1', [], [], [], ['CONTENT_TYPE' => 'application/octet-stream', 'HTTP_ACCEPT' => 'application/json'], 'def')
            ->assertOk()->assertJson(['path' => 'public_html/logo.png']);
        $calls = $this->agent->called('files.upload');
        $this->assertSame([0, 3], array_column($calls, 'offset'));
        $this->assertSame([false, true], array_column($calls, 'final'));
        $this->assertSame('def', base64_decode($calls[1]['data']));

        $this->call('POST', $base.'/upload?path=&name=big.iso&upload=up-2&offset='.(FileManager::MAX_UPLOAD - 1), [], [], [], ['CONTENT_TYPE' => 'application/octet-stream', 'HTTP_ACCEPT' => 'application/json'], 'ab')
            ->assertStatus(422)->assertJson(['error' => 'Files can be 2 GB at most. Upload larger ones over SFTP.']);

        $response = $this->get($base.'/download?path=public_html/index.php')->assertOk();
        $this->assertSame('hello', $response->streamedContent());
        $this->assertStringContainsString('index.php', $response->headers->get('Content-Disposition'));

        $this->agent->answers['files.read'] = AgentException::rpcError('files.read', FileManager::ERROR, 'outside: ../../etc/passwd: leaves the site');
        $this->get($base.'/download?path=../../etc/passwd')->assertNotFound();
    }

    public function test_a_full_disk_refuses_uploads_but_not_ftp_accounts(): void
    {
        $customer = Customer::factory()->create(['username' => 'coffee2']);
        $this->site->systemUser->update(['customer_id' => $customer->id, 'disk_bytes' => 30 * 1024 ** 3]);

        $this->call('POST', '/sites/'.$this->site->id.'/files/upload?path=&name=a.txt&upload=up-3&offset=0', [], [], [], ['CONTENT_TYPE' => 'application/octet-stream', 'HTTP_ACCEPT' => 'application/json'], 'a')
            ->assertStatus(422)->assertJsonFragment(['error' => 'The disk quota is full (30 GB / 20 GB). Free up space or upgrade the plan.']);
        $this->assertSame([], $this->agent->called('files.upload'));
        $this->assertNull(app(FtpAccounts::class)->refusal($this->site->systemUser->fresh()));
    }

    public function test_old_trash_is_emptied_daily_on_every_site(): void
    {
        $this->agent->answers['files.trash.purge'] = ['deleted' => 3];
        Site::factory()->create(['domain' => 'second.com']);

        $this->artisan('cpx:files-trash')->expectsOutput('6 items deleted from the trash.')->assertSuccessful();
        $this->assertSame([7, 7], array_column($this->agent->called('files.trash.purge'), 'days'));
    }

    // --- FTP 账户 ---

    public function test_adds_an_account_and_shows_its_password_once(): void
    {
        Livewire::test(SiteFtp::class, ['site' => $this->site->id])
            ->assertSee('No FTP accounts yet')
            ->call('openCreate')
            ->assertSet('directory', 'public_html')
            ->set('suffix', 'deploy')
            ->set('password', 'Long-Password-2026')
            ->call('save')
            ->assertHasNoErrors()
            ->assertSet('credentials.User', 'coffee_deploy')
            ->assertSet('credentials.Password', 'Long-Password-2026')
            ->assertSet('credentials.Folder', '/public_html')
            ->assertSee('Connection details');

        $this->assertSame([[
            'name' => 'coffee_deploy', 'user' => 'coffee', 'domain' => 'coffeeshop.com', 'dir' => 'public_html', 'locked' => false, 'password' => 'Long-Password-2026',
        ]], $this->agent->called('ftp.account.apply'));
        $account = FtpAccount::sole();
        $this->assertSame('public_html', $account->directory);
        // 会先以站点用户身份创建缺失的文件夹。
        $this->assertSame([['user' => 'coffee', 'domain' => 'coffeeshop.com', 'path' => '', 'name' => 'public_html']], $this->agent->called('files.mkdir'));
        // 密码永不存储。
        $this->assertStringNotContainsString('Long-Password-2026', json_encode($account->getAttributes()));

        // 列表显示它时不带密码。
        Livewire::test(SiteFtp::class, ['site' => $this->site->id])
            ->assertSee('coffee_deploy')
            ->assertDontSee('Long-Password-2026');
    }

    public function test_a_laravel_site_defaults_to_the_whole_site_folder(): void
    {
        LaravelApp::factory()->create(['site_id' => $this->site->id]);
        Livewire::test(SiteFtp::class, ['site' => $this->site->id])
            ->call('openCreate')
            ->assertSet('directory', '');
    }

    public function test_refuses_bad_names_folders_passwords_and_taken_names(): void
    {
        $this->account();
        $page = Livewire::test(SiteFtp::class, ['site' => $this->site->id])->call('openCreate');
        $page->set('suffix', 'Deploy!')->call('save')->assertHasErrors('suffix');
        $page->set('suffix', 'deploy')->call('save')->assertHasErrors(['suffix' => 'This name is taken.']);
        $page->set('suffix', 'coffee')->set('directory', '../..')->call('save')->assertHasErrors('directory');
        $page->set('directory', 'public_html')->set('password', 'short')->call('save')->assertHasErrors('password');
        // 站点账户的 Linux 名称也会被占用。
        $page->set('suffix', str_repeat('a', 40))->set('password', 'Long-Password-2026')->call('save')->assertHasErrors('suffix');
        $this->assertSame([], $this->agent->called('ftp.account.apply'));
    }

    public function test_a_server_refusal_keeps_nothing(): void
    {
        $this->agent->answers['ftp.account.apply'] = AgentException::rpcError('ftp.account.apply', -32602, 'folder public_html/yok does not exist in the site');

        Livewire::test(SiteFtp::class, ['site' => $this->site->id])
            ->call('openCreate')
            ->set('suffix', 'deploy')
            ->set('directory', 'public_html/yok')
            ->call('save')
            ->assertHasErrors('suffix')
            ->assertSee('public_html/yok does not exist');
        $this->assertSame(0, FtpAccount::withTrashed()->count());
    }

    public function test_edits_the_folder_without_touching_the_password_or_sets_a_new_one(): void
    {
        $account = $this->account();
        $page = Livewire::test(SiteFtp::class, ['site' => $this->site->id])
            ->call('openEdit', $account->id)
            ->assertSet('suffix', 'deploy')
            ->set('directory', '/public_html/uploads/')
            ->call('save')
            ->assertSet('credentials', null)
            ->assertDispatched('toast', message: 'coffee_deploy saved.');
        $this->assertSame('public_html/uploads', $account->fresh()->directory);
        $this->assertSame(['public_html', 'uploads'], array_column($this->agent->called('files.mkdir'), 'name'));
        $this->assertArrayNotHasKey('password', $this->agent->called('ftp.account.apply')[0]);

        $page->call('openEdit', $account->id)
            ->set('changePassword', true)
            ->set('password', 'New-Password-2026!')
            ->call('save')
            ->assertSet('credentials.Password', 'New-Password-2026!');
        $this->assertSame('New-Password-2026!', $this->agent->called('ftp.account.apply')[1]['password']);
    }

    public function test_delete_locks_at_once_undo_brings_it_back_and_the_purge_removes_it(): void
    {
        $account = $this->account();
        Livewire::test(SiteFtp::class, ['site' => $this->site->id])
            ->call('confirmDelete', $account->id)
            ->assertSee('silinsin mi?')
            ->call('delete')
            ->assertDispatched('toast', fn ($name, $p) => $p['undo'] === ['method' => 'restore', 'args' => [$account->id]])
            ->assertDontSee('coffee_deploy');
        $this->assertTrue($account->fresh()->trashed());
        $this->assertTrue($this->agent->called('ftp.account.apply')[0]['locked']);
        Queue::assertPushed(PurgeFtpAccount::class, fn ($job) => $job->accountId === $account->id && $job->delay !== null);

        Livewire::test(SiteFtp::class, ['site' => $this->site->id])
            ->call('restore', $account->id)
            ->assertSee('coffee_deploy');
        $this->assertFalse($account->fresh()->trashed());
        $this->assertFalse($this->agent->called('ftp.account.apply')[1]['locked']);
        // 撤销后的清理不会产生任何效果。
        (new PurgeFtpAccount($account->id))->handle(app(FtpAccounts::class));
        $this->assertSame([], $this->agent->called('ftp.account.delete'));

        app(FtpAccounts::class)->delete($account->fresh());
        (new PurgeFtpAccount($account->id))->handle(app(FtpAccounts::class));
        $this->assertSame([['name' => 'coffee_deploy']], $this->agent->called('ftp.account.delete'));
        $this->assertSame(0, FtpAccount::withTrashed()->count());
    }

    public function test_deleting_the_site_removes_its_accounts_first(): void
    {
        $this->account();
        $this->account('coffee_old')->delete();

        (new DeleteSite($this->site))->handle($this->agent, app(Zones::class));

        $methods = $this->agent->methods();
        $this->assertSame(['ftp.account.delete', 'ftp.account.delete', 'site.delete'], array_values(array_filter($methods, fn ($m) => in_array($m, ['ftp.account.delete', 'site.delete'], true))));
        $this->assertSame(0, FtpAccount::withTrashed()->count());
    }

    // --- 客户 ---

    public function test_customers_get_both_tools_for_their_own_sites_only_within_the_package(): void
    {
        $customer = Customer::factory()->withLogin()->create(['username' => 'ada']);
        $customer->package->update(['max_ftp_accounts' => 1]);
        $mine = Site::factory()->for(app(Customers::class)->account($customer))->create(['domain' => 'adapansiyon.com']);
        $this->actingAs($customer->user);

        $this->get('/sites/'.$mine->id.'/files')->assertOk()->assertSee('adapansiyon.com');
        $this->get('/sites/'.$mine->id.'/ftp')->assertOk()->assertSee('ada_');
        $this->get('/sites/'.$this->site->id.'/files')->assertNotFound();
        $this->get('/sites/'.$this->site->id.'/ftp')->assertNotFound();
        $this->getJson('/sites/'.$this->site->id.'/files/text?path=public_html/index.php')->assertNotFound();
        $this->get('/sites/'.$this->site->id.'/files/download?path=public_html/index.php')->assertNotFound();
        $this->assertSame([], array_filter($this->agent->called('files.text'), fn ($p) => $p['domain'] === 'coffeeshop.com'));

        $page = Livewire::test(SiteFtp::class, ['site' => $mine->id])
            ->call('openCreate')
            ->set('suffix', 'web')
            ->call('save')
            ->assertHasNoErrors();
        $this->assertSame('ada_web', FtpAccount::sole()->name);
        $page->set('credentials', null)
            ->call('openCreate')
            ->assertSet('editing', false)
            ->assertDispatched('toast', fn ($name, $p) => str_contains($p['message'], 'FTP account'));

        // 无法通过 id 访问他人的账户。
        $theirs = $this->account();
        $page->call('openEdit', $theirs->id)->assertNotFound();
    }

    public function test_suspending_the_customer_locks_their_accounts(): void
    {
        $customer = Customer::factory()->create(['username' => 'ada']);
        $site = Site::factory()->for(app(Customers::class)->account($customer))->create(['domain' => 'adapansiyon.com']);
        FtpAccount::create(['site_id' => $site->id, 'system_user_id' => $site->system_user_id, 'name' => 'ada_web', 'directory' => 'public_html']);

        app(Customers::class)->suspend($customer, 'Payment overdue');
        Queue::assertPushed(SyncFtpAccounts::class, fn ($job) => $job->systemUserId === $site->system_user_id);
        (new SyncFtpAccounts($site->system_user_id))->handle(app(FtpAccounts::class));
        $this->assertTrue($this->agent->called('ftp.account.apply')[0]['locked']);
        $this->assertArrayNotHasKey('password', $this->agent->called('ftp.account.apply')[0]);

        app(Customers::class)->unsuspend($customer->fresh());
        (new SyncFtpAccounts($site->system_user_id))->handle(app(FtpAccounts::class));
        $this->assertFalse($this->agent->called('ftp.account.apply')[1]['locked']);
    }
}
