<?php

namespace Tests\Feature;

use App\Enums\WordPressOperationStatus;
use App\Livewire\Account\AccountProfile;
use App\Livewire\Settings\GeneralSettings;
use App\Mail\PanelMail;
use App\Models\Certificate;
use App\Models\CloudflareAccount;
use App\Models\Customer;
use App\Models\Database;
use App\Models\DnsZone;
use App\Models\LaravelApp;
use App\Models\MailDomain;
use App\Models\Setting;
use App\Models\Site;
use App\Models\User;
use App\Models\WordPressInstall;
use App\Models\WordPressOperation;
use App\Services\Agent\AgentClient;
use App\Services\Audit\AuditLog;
use App\Services\Customers\Customers;
use App\Services\Settings\Notifications;
use App\Services\Settings\PanelSettings;
use App\Support\Bytes;
use App\Support\Locales;
use App\Support\Num;
use App\Support\When;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\Support\FakeAgent;
use Tests\TestCase;

/**
 * 语言：中文与英文、服务器默认语言、每个人的自有选择、登录前浏览器的语言，
 * 以及按阅读者语言呈现的格式、邮件与 webhook；英文页面中不得残留土耳其语。
 */
class LanguagesTest extends TestCase
{
    use RefreshDatabase;

    private FakeAgent $agent;

    /** 可能残留在页面上的旧语言常用词（仅 ASCII）。 */
    private const LEFTOVER_WORDS = [
        'ayarlar', 'guncelle', 'guvenlik', 'hizmetler', 'musteriler', 'siteler', 'yedekler',
        'sunucu', 'parola', 'sifre', 'giris', 'cikis', 'kaydet', 'duzenle', 'bildirim',
        'kullanici', 'eposta', 'veritabani', 'gorunum', 'olustur', 'yukle', 'indir',
    ];

    /** @var array<string, list<string>> url => 页面上残留的旧语言 */
    private array $leftovers = [];

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        config(['cpx.disk_paths' => []]);
        $this->agent = new FakeAgent([
            'php.versions' => ['8.3', '8.4'],
            'system.addresses' => ['ipv4' => ['203.0.113.10'], 'ipv6' => []],
            'system.info' => ['hostname' => 'srv-01', 'os' => 'Ubuntu 24.04.3 LTS', 'kernel' => '6.8.0-60-generic', 'cpus' => 8, 'memory_bytes' => 16 * 1024 ** 3,
                'timezone' => 'UTC', 'uptime_seconds' => 86400, 'addresses' => ['ipv4' => ['203.0.113.10'], 'ipv6' => []]],
            'system.timezones' => ['Asia/Shanghai', 'UTC'],
            'system.timezone.set' => fn ($p) => ['timezone' => $p['timezone']],
            'dns.status' => ['installed' => true, 'running' => true],
            'mail.status' => ['installed' => false, 'configured' => false, 'running' => false, 'services' => []],
            'site.logs' => fn ($p) => ['kind' => $p['kind'], 'exists' => true, 'size' => 0, 'content' => '', 'truncated' => false],
        ]);
        $this->app->instance(AgentClient::class, $this->agent);
    }

    public function test_the_sign_in_page_reads_the_server_default_until_a_language_is_picked(): void
    {
        // 浏览器的语言并不决定。
        $this->get('/login', ['Accept-Language' => 'en-US,en;q=0.9'])->assertOk()->assertSee('Sign in to the panel');

        app(PanelSettings::class)->setLocale('en');
        $this->get('/login', ['Accept-Language' => 'zh-CN,zh;q=0.9'])->assertOk()
            ->assertSee('Sign in to the panel')->assertSee('<html lang="en"', false);

        // 在页面上选定后，会在会话内保持。
        $this->get('/login?lang=zh')->assertOk()->assertSee('登录面板');
        $this->get('/login')->assertOk()->assertSee('登录面板');
        $this->get('/login?lang=xx')->assertOk()->assertSee('登录面板');
    }

    public function test_an_unset_server_default_falls_back_to_english(): void
    {
        config(['cpx.locale' => null]);
        $this->assertSame('en', Locales::serverDefault());
        $this->get('/login', ['Accept-Language' => 'zh-CN,zh;q=0.9'])->assertOk()->assertSee('Sign in to the panel');
    }

    public function test_after_sign_in_the_person_s_own_language_wins_then_the_server_default(): void
    {
        $admin = User::factory()->create(['role' => 'full', 'locale' => null]);
        $this->actingAs($admin);

        $this->get('/', ['Accept-Language' => 'en'])->assertOk()->assertSee('Overview');

        app(PanelSettings::class)->setLocale('zh');
        $this->get('/')->assertOk()->assertSee('概览');

        $admin->forceFill(['locale' => 'en'])->save();
        $this->get('/', ['Accept-Language' => 'en'])->assertOk()->assertSee('Overview');
    }

    public function test_error_pages_are_in_the_reader_s_language(): void
    {
        $this->get('/no-such-page')->assertNotFound()->assertSee('Page not found');
        $this->get('/no-such-page?lang=zh')->assertNotFound()->assertSee('页面未找到');

        $this->actingAs(User::factory()->create(['role' => 'full', 'locale' => 'en']));
        $this->get('/no-such-page')->assertNotFound()->assertSee('Page not found');
    }

    public function test_the_activity_log_shows_the_panel_s_own_sentences_in_the_reader_s_language(): void
    {
        $sam = User::factory()->create(['role' => 'full', 'locale' => 'en']);
        $jane = User::factory()->create(['role' => 'full', 'locale' => 'zh']);
        AuditLog::record('Signed in to the panel.', $sam);
        AuditLog::record('Signed in to the panel.', $jane);
        AuditLog::record('Site acme.example created.', $jane);

        $this->actingAs($jane)->get(route('settings.audit'))->assertOk()->assertSee('已登录面板')->assertSee('Site acme.example created.');
        $this->actingAs($sam)->get(route('settings.audit'))->assertOk()->assertDontSee('已登录面板')->assertSee('Signed in to the panel.');
    }

    public function test_the_server_default_is_saved_in_general_settings_with_undo(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'full']));

        $this->get(route('settings.general'))->assertOk()->assertSee('Language')->assertSee('English');
        $page = Livewire::test(GeneralSettings::class)
            ->set('locale', 'zh')
            ->call('save')
            ->assertHasNoErrors();
        $this->assertSame('zh', Setting::get('panel.locale'));
        $this->assertSame('zh', config('cpx.locale'));

        $page->call('undoSave', ['hostname' => null, 'timezone' => 'UTC', 'locale' => 'en', 'session' => 120]);
        $this->assertSame('en', Setting::get('panel.locale'));

        Livewire::test(GeneralSettings::class)->set('locale', 'de')->call('save')->assertHasErrors('locale');
    }

    public function test_a_person_picks_their_language_on_their_account_page_with_undo(): void
    {
        $admin = User::factory()->create(['role' => 'full']);
        $this->actingAs($admin);

        Livewire::test(AccountProfile::class)
            ->set('locale', 'zh')
            ->call('saveLocale')
            ->assertHasNoErrors()
            ->assertRedirect(route('account.profile'));
        $this->assertSame('zh', $admin->fresh()->locale);
        $this->assertSame('语言已保存', session('toast')['message']);
        $this->assertSame(['undoLocale', [null]], [session('toast')['undo']['method'], session('toast')['undo']['args']]);

        Livewire::test(AccountProfile::class)->call('undoLocale', null);
        $this->assertNull($admin->fresh()->locale);

        Livewire::test(AccountProfile::class)->set('locale', 'xx')->call('saveLocale')->assertHasErrors('locale');
    }

    public function test_a_customer_has_their_own_language(): void
    {
        $customer = Customer::factory()->withLogin()->create(['company' => '示例公司', 'username' => 'acme']);
        Site::factory()->for(app(Customers::class)->account($customer))->create(['domain' => 'acme.example']);
        $customer->user->forceFill(['locale' => 'en'])->save();
        $this->actingAs($customer->user);

        $this->get('/sites')->assertOk()->assertSee('acme.example')->assertSee('Sites');
    }

    public function test_dates_numbers_and_sizes_follow_the_language(): void
    {
        config(['cpx.timezone' => 'UTC']);
        $at = Carbon::parse('2026-10-20 11:05:00', 'UTC');

        Locales::apply('zh');
        $this->assertSame('2026-10-20 11:05', When::dateTime($at));
        $this->assertSame('10月20日', When::dayMonth($at));
        $this->assertSame('1,234.5', Num::format(1234.5, 1));
        $this->assertSame('1.2 GB', Bytes::format((int) (1.2 * 1024 ** 3)));
        $this->assertSame('85%', Num::percent(85));

        Locales::apply('en');
        $this->assertSame('Oct 20, 2026 11:05 AM', When::dateTime($at));
        $this->assertSame('1,234.5', Num::format(1234.5, 1));
        $this->assertSame('1.2 GB', Bytes::format((int) (1.2 * 1024 ** 3)));
        $this->assertSame('85%', Num::percent(85));
    }

    public function test_plurals_and_labels(): void
    {
        Locales::apply('en');
        // 数值中的数量决定单复数形式，通过 __() 时也是如此。
        $this->assertSame('1 site could not be restored.', trans_choice(':count site could not be restored.|:count sites could not be restored.', 1));
        $this->assertSame('3 sites could not be restored.', trans_choice(':count site could not be restored.|:count sites could not be restored.', 3));
        $this->assertSame('1 problem', __(':count problem|:count problems', ['count' => 1]));
        $this->assertSame('1,234 problems', __(':count problem|:count problems', ['count' => '1,234']));
        // 作为值给出的固定标签会以读者语言显示。
        $this->assertSame('Getting a Let\'s Encrypt certificate', Locales::label('Getting a Let\'s Encrypt certificate'));
        $this->assertSame('PHP-FPM', (string) Locales::html(':name', ['name' => 'PHP-FPM']));
        // 面板不认识的文本会按原样显示。
        $this->assertSame('example.com', Locales::label('example.com'));
    }

    public function test_mail_and_webhooks_go_out_in_the_reader_s_language(): void
    {
        Mail::fake();
        Http::fake(['hooks.example.com/*' => Http::response('', 204)]);
        User::factory()->create(['role' => 'full', 'email' => 'sam@example.com', 'locale' => 'en']);
        User::factory()->create(['role' => 'full', 'email' => 'mei@example.com', 'locale' => 'zh']);
        $notifications = app(Notifications::class);
        $notifications->save(['emails' => ['sam@example.com', 'mei@example.com'], 'webhook_url' => 'https://hooks.example.com/cpx', 'webhook_locale' => 'en']);
        Setting::put('panel.mail', ['mode' => 'smtp', 'host' => 'smtp.example.com', 'port' => 587, 'encryption' => 'starttls', 'username' => '', 'password' => null, 'from_address' => '', 'from_name' => 'Cpx']);
        Certificate::factory()->create(['site_id' => null, 'kind' => 'panel', 'name' => 'panel', 'not_after' => now()->addDays(3), 'renew_error' => 'DNS']);

        $this->assertSame(['opened' => 1, 'resolved' => 0], $notifications->check());

        Mail::assertSent(PanelMail::class, 2);
        Mail::assertSent(PanelMail::class, fn ($m) => $m->hasTo('sam@example.com') && str_contains($m->title, 'certificate'));
        Mail::assertSent(PanelMail::class, fn ($m) => $m->hasTo('mei@example.com') && ! preg_match('/\b('.implode('|', self::LEFTOVER_WORDS).')\b/iu', $m->title.$m->body));
        Http::assertSent(fn ($request) => str_contains(json_decode($request->body(), true)['problems'][0]['title'], 'certificate'));
    }

    public function test_the_translations_are_complete(): void
    {
        $this->artisan('cpx:lang-check', ['--agent' => base_path('../agent')])->assertSuccessful();
    }

    public function test_english_admin_pages_have_no_leftover_translation(): void
    {
        $admin = User::factory()->create(['name' => '李明', 'email' => 'alex@example.com', 'role' => 'full', 'locale' => 'en']);
        $site = Site::factory()->create(['domain' => 'example.com']);
        $zone = DnsZone::factory()->create(['name' => 'example.com', 'site_id' => $site->id]);
        $mail = MailDomain::factory()->create(['name' => 'example.com', 'site_id' => $site->id]);
        $database = Database::factory()->forSite($site, 'shop')->create();
        $app = LaravelApp::factory()->for($site)->create();
        $customer = Customer::factory()->create(['company' => '示例公司', 'name' => '李晓梅', 'username' => 'acme']);
        $customer->package->update(['name' => '标准套餐']);
        Certificate::factory()->create(['site_id' => $site->id, 'domains' => ['example.com']]);
        $this->actingAs($admin);

        $routes = ['dashboard', 'sites.index', 'dns.index', 'mail.index', 'databases.index', 'ssl.index', 'laravel.index', 'customers.index',
            'monitor.index', 'security.index', 'backups.index', 'services.index', 'components.index', 'ai.index', 'account.profile', 'account.security',
            'settings.general', 'settings.server', 'settings.notifications', 'settings.admins', 'settings.api', 'settings.audit', 'settings.updates',
            'ai.settings', 'ai.audit', 'dns.settings', 'dns.cloudflare', 'mail.settings', 'ssl.settings', 'databases.settings'];
        $urls = array_map(fn ($route) => route($route), $routes);
        foreach (['sites.show', 'sites.ssl', 'sites.domains', 'sites.php', 'sites.cron', 'sites.errors', 'sites.stats', 'sites.files', 'sites.ftp',
            'sites.logs', 'sites.disk', 'sites.protect', 'sites.waf', 'sites.scan', 'sites.directives', 'sites.wordpress', 'sites.mail', 'sites.dns', 'sites.databases', 'sites.backups'] as $route) {
            $urls[] = route($route, $site);
        }
        // Cloudflare 上的一个区域，等待其名称服务器。
        $account = CloudflareAccount::create(['name' => '示例公司', 'token' => str_repeat('a', 40), 'account_name' => '示例公司', 'zones_count' => 3, 'checks' => ['dns' => true, 'ssl' => false, 'create' => true]]);
        $cfZone = DnsZone::factory()->create(['name' => 'shop.example', 'cloudflare_account_id' => $account->id, 'cloudflare_zone_id' => str_repeat('b', 32),
            'cloudflare_info' => ['status' => 'pending', 'ssl' => 'flexible', 'name_servers' => ['ada.ns.cloudflare.com'], 'original_name_servers' => ['ns1.old.example'], 'dnssec' => ['status' => 'disabled'],
                'last_change' => ['created' => 2, 'updated' => 1, 'deleted' => 0, 'imported' => 1, 'removed' => 0]]]);
        $cfZone->records()->create(['name' => '@', 'type' => 'A', 'content' => '203.0.113.10', 'ttl' => 3600, 'proxied' => true]);
        $urls[] = route('dns.show', $cfZone);
        $urls[] = route('dns.show', ['zone' => $cfZone, 'tab' => 'settings']);
        array_push($urls, route('dns.show', $zone), route('mail.show', $mail), route('databases.show', $database), route('laravel.show', $app),
            route('customers.show', $customer), route('customers.usage', $customer));
        $blog = Site::factory()->create(['domain' => 'blog.example']);
        $wordpress = WordPressInstall::create(['site_id' => $blog->id, 'path' => 'public_html', 'version' => '6.8.3', 'core_update' => '6.9', 'update_count' => 2,
            'problem' => 'PHP Fatal error', 'checked_at' => now(), 'state' => [
                'home_url' => 'https://blog.example', 'database' => 'blog_wp', 'admins' => ['admin'], 'auto_update_core' => 'minor', 'hardening' => ['file_edit' => true],
                'plugins' => [['name' => 'akismet', 'title' => 'Akismet', 'version' => '5.5', 'update' => '5.6', 'status' => 'inactive', 'auto_update' => false]],
                'themes' => [['name' => 'twentytwentyfive', 'title' => 'Twenty Twenty-Five', 'version' => '1.3', 'update' => '', 'status' => 'active', 'auto_update' => false]],
            ]]);
        WordPressOperation::create(['wordpress_install_id' => $wordpress->id, 'kind' => 'update', 'run' => 'wp-update-a', 'status' => WordPressOperationStatus::RolledBack,
            'request' => ['core' => true], 'changes' => [['kind' => 'core', 'name' => 'wordpress', 'from' => '6.8.3', 'to' => '6.9']], 'started_at' => now(), 'finished_at' => now()]);
        foreach (['plugins', 'themes', 'security', 'history'] as $tab) {
            $urls[] = route('sites.wordpress', ['site' => $blog, 'tab' => $tab]);
        }
        foreach ($urls as $url) {
            $this->checkEnglish($url);
        }
        // 中文页面也只转义一次文本。
        $admin->forceFill(['locale' => 'zh'])->save();
        foreach ($urls as $url) {
            $this->checkEscaping($url, (string) $this->get($url)->assertOk()->getContent());
        }
        $this->assertSame([], $this->leftovers);
    }

    public function test_english_sign_in_and_customer_pages_have_no_leftover_translation(): void
    {
        $this->checkEnglish('/login?lang=en');

        $customer = Customer::factory()->withLogin()->create(['company' => '示例公司', 'name' => '李晓梅', 'username' => 'acme']);
        $customer->package->update(['name' => '标准套餐']);
        $site = Site::factory()->for(app(Customers::class)->account($customer))->create(['domain' => 'acme.example']);
        $customer->user->forceFill(['locale' => 'en'])->save();
        $this->actingAs($customer->user);

        foreach (['/', '/sites', route('sites.show', $site), route('usage'), route('account.profile'), route('account.security')] as $url) {
            $this->checkEnglish($url);
        }
        $this->assertSame([], $this->leftovers);
    }

    /**
     * @param  array<string, string>  $headers
     */
    private function checkEnglish(string $url, array $headers = []): void
    {
        $html = $this->get($url, $headers)->assertOk()->getContent();
        $text = $this->visibleText((string) $html);
        $this->checkEscaping($url, (string) $html);
        $pattern = '/\b('.implode('|', self::LEFTOVER_WORDS).')\b/iu';
        if (preg_match_all($pattern, $text, $m, PREG_OFFSET_CAPTURE)) {
            foreach ($m[0] as [, $at]) {
                $this->leftovers[$url][] = trim((string) preg_replace('/\s+/', ' ', mb_strcut($text, max(0, $at - 60), 120)));
            }
            $this->leftovers[$url] = array_values(array_unique($this->leftovers[$url]));
        }
    }

    /**
     * 被转义两次的文本（已翻译的组件属性）会在页面上显示出实体编码。
     */
    private function checkEscaping(string $url, string $html): void
    {
        if (preg_match('/&amp;(#0?39|quot|amp|lt|gt);/', $html, $m)) {
            $this->leftovers[$url.' ('.app()->getLocale().')'][] = 'escaped twice: '.$m[0];
        }
    }

    /**
     * 页面的正文，以及 title、placeholder、aria-label 和 alt 属性，
     * 不含脚本、样式和 Livewire 的数据。
     */
    private function visibleText(string $html): string
    {
        $html = (string) preg_replace('#<(script|style|template)\b[^>]*>.*?</\1>#si', ' ', $html);
        preg_match_all('/\s(?:title|placeholder|aria-label|alt)="([^"]*)"/i', $html, $m);
        $text = strip_tags((string) preg_replace('/<[^>]+>/', ' ', $html));

        return html_entity_decode($text.' '.implode(' ', $m[1]), ENT_QUOTES | ENT_HTML5);
    }
}
