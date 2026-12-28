<?php

namespace Tests\Feature;

use App\Livewire\Laravel\Sections\Environment;
use App\Livewire\Laravel\Sections\Logs;
use App\Livewire\Laravel\Sections\Overview;
use App\Models\Customer;
use App\Models\LaravelApp;
use App\Models\Mailbox;
use App\Models\MailDomain;
use App\Models\Setting;
use App\Models\Site;
use App\Models\SystemUser;
use App\Models\User;
use App\Services\Agent\AgentClient;
use App\Services\Laravel\EnvFile;
use App\Services\Laravel\LogParser;
use App\Services\Laravel\MailEnv;
use App\Services\Mail\MailPassword;
use App\Services\Mail\MailSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Mockery;
use Tests\TestCase;

/**
 * Laravel 应用只能通过 587 端口上的邮箱登录
 * 从本服务器发信：sendmail 和未认证的 SMTP 对
 * 站点一律拒绝，因此面板会说明这一点，并把邮箱登录写入 .env。
 */
class LaravelMailTest extends TestCase
{
    use RefreshDatabase;

    /** Laravel 13 的 .env.example 为新应用提供的内容。 */
    private const EXAMPLE = "APP_NAME=Laravel\nMAIL_MAILER=log\nMAIL_SCHEME=null\nMAIL_HOST=127.0.0.1\nMAIL_PORT=2525\nMAIL_USERNAME=null\nMAIL_PASSWORD=null\nMAIL_FROM_ADDRESS=\"hello@example.com\"\nMAIL_FROM_NAME=\"\${APP_NAME}\"\n";

    private string $env = self::EXAMPLE;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::factory()->create(['name' => '李明']));
        app(MailSettings::class)->saveServer(['setup_at' => now()->toIso8601String()]);
        Setting::put('mail.hostname', 'mail.roifex.com');
        $agent = Mockery::mock(AgentClient::class);
        $agent->shouldReceive('call')->andReturnUsing(fn (string $method, array $params = []) => $this->answer($method, $params));
        $this->app->instance(AgentClient::class, $agent);
    }

    /**
     * @param  array<string, mixed>  $params
     */
    private function answer(string $method, array $params): mixed
    {
        return match ($method) {
            'laravel.env.get' => ['env' => $this->env, 'example' => self::EXAMPLE],
            'laravel.env.set' => (function () use ($params) {
                $this->env = $params['content'];

                return ['cached' => true];
            })(),
            'mail.senders.apply' => [],
            'laravel.health' => ['ok' => true, 'status' => 200, 'ms' => 30],
            'laravel.status' => ['exists' => true, 'current' => '1', 'releases' => [], 'workers' => [], 'schedule' => ['enabled' => false]],
            'laravel.probe' => ['laravel' => '13.6.0', 'environment' => 'production', 'debug' => false, 'queue' => 'database', 'cache' => 'database', 'database' => 'mysql', 'session' => 'database',
                'mail' => ['mailer' => 'sendmail', 'from' => 'noreply@roifex.com', 'host' => '', 'port' => '', 'username' => '']],
            'laravel.logs' => ['files' => [['name' => 'laravel.log', 'size' => 300]], 'file' => 'laravel.log', 'truncated' => false,
                'content' => "[2026-10-29 15:20:11] production.ERROR: Expected response code \"250\" but got code \"451\", with message \"451 4.3.0 Error: internal error 512\". {\"exception\":\"[object] (Symfony\\\\Component\\\\Mailer\\\\Exception\\\\UnexpectedResponseException\"}\n#0 trace\n[2026-10-29 15:21:00] production.INFO: Order received\n"],
            default => throw new \RuntimeException("unexpected agent call {$method}"),
        };
    }

    private function laravelApp(?Customer $customer = null): LaravelApp
    {
        $user = SystemUser::factory()->state(['name' => 'roifex', 'customer_id' => $customer?->id]);
        $site = Site::factory()->for($user)->create(['domain' => 'roifex.com', 'web_root' => 'laravel/current/public']);

        return LaravelApp::factory()->for($site)->create(['current_release' => '1']);
    }

    private function mailbox(Site $site, string $name = 'noreply'): Mailbox
    {
        $domain = $site->mailDomain()->first() ?? MailDomain::factory()->create(['name' => $site->domain, 'site_id' => $site->id]);

        return Mailbox::factory()->for($domain, 'domain')->create(['name' => $name, 'password_hash' => MailPassword::hash('Posta-password-42')]);
    }

    /**
     * @return list<string>
     */
    private function problems(string $env): array
    {
        return app(MailEnv::class)->problems(MailEnv::fromEnv(EnvFile::values($env)));
    }

    public function test_each_kind_of_setting_is_judged(): void
    {
        // Laravel 的默认值：log 邮件驱动和一个示例发件人。
        $this->assertCount(2, $this->problems(self::EXAMPLE));
        $this->assertStringContainsString('MAIL_MAILER=log', $this->problems(self::EXAMPLE)[0]);

        // 发往本服务器的 sendmail 和未认证 SMTP 会被拒绝。
        $this->assertSame(['Sending with sendmail (PHP mail()) is off on this server.'], $this->problems("MAIL_MAILER=sendmail\nMAIL_FROM_ADDRESS=noreply@roifex.com\n"));
        $this->assertStringContainsString('127.0.0.1:25', $this->problems("MAIL_MAILER=smtp\nMAIL_HOST=127.0.0.1\nMAIL_PORT=25\nMAIL_FROM_ADDRESS=info@roifex.com\n")[0]);
        $this->assertStringContainsString('mail.roifex.com:587', $this->problems("MAIL_MAILER=smtp\nMAIL_HOST=mail.roifex.com\nMAIL_PORT=587\nMAIL_FROM_ADDRESS=info@roifex.com\n")[0]);

        // 邮箱登录可用；发件人必须是该邮箱。
        $login = "MAIL_MAILER=smtp\nMAIL_HOST=mail.roifex.com\nMAIL_PORT=587\nMAIL_USERNAME=noreply@roifex.com\nMAIL_PASSWORD=x\n";
        $this->assertSame([], $this->problems($login."MAIL_FROM_ADDRESS=noreply@roifex.com\n"));
        $this->assertStringContainsString('is not the mailbox', $this->problems($login."MAIL_FROM_ADDRESS=satis@roifex.com\n")[0]);

        // 真实 SMTP 服务器或邮件 API 是应用自己的事……
        $this->assertSame([], $this->problems("MAIL_MAILER=smtp\nMAIL_HOST=smtp.postmarkapp.com\nMAIL_PORT=587\nMAIL_USERNAME=key\nMAIL_FROM_ADDRESS=info@roifex.net\n"));
        $this->assertSame([], $this->problems("MAIL_MAILER=ses\nMAIL_FROM_ADDRESS=info@roifex.net\n"));
        // ……示例发件人除外。
        $this->assertSame(['The sender address hello@example.com is an example address.'], $this->problems("MAIL_MAILER=ses\nMAIL_FROM_ADDRESS=hello@example.com\n"));

        // Laravel 6 读取 MAIL_DRIVER。
        $this->assertCount(1, $this->problems("MAIL_DRIVER=sendmail\nMAIL_FROM_ADDRESS=info@roifex.com\n"));

        // 没有邮件服务器就什么都发不出去：不给出警告。
        app(MailSettings::class)->saveServer(['setup_at' => null]);
        $this->assertSame([], $this->problems(self::EXAMPLE));
    }

    public function test_a_mailbox_login_is_written_over_the_defaults(): void
    {
        $box = $this->mailbox($this->laravelApp()->site);
        $mail = app(MailEnv::class);

        $values = $mail->values($box, 'Posta-password-42', EnvFile::values(self::EXAMPLE));
        $this->assertSame([
            'MAIL_MAILER' => 'smtp', 'MAIL_HOST' => 'mail.roifex.com', 'MAIL_PORT' => '587', 'MAIL_USERNAME' => 'noreply@roifex.com',
            'MAIL_PASSWORD' => 'Posta-password-42', 'MAIL_FROM_ADDRESS' => 'noreply@roifex.com', 'MAIL_SCHEME' => 'smtp',
        ], $values);

        $written = MailEnv::write(self::EXAMPLE, $values);
        $this->assertSame([], $this->problems($written));
        // 其余每一行都保持原样，包括 ${APP_NAME}。
        $this->assertStringContainsString('MAIL_FROM_NAME="${APP_NAME}"', $written);
        $this->assertStringStartsWith("APP_NAME=Laravel\n", $written);

        // Laravel 6 读取 MAIL_DRIVER；较旧的应用会设置 MAIL_ENCRYPTION。
        $old = $mail->values($box, 'p', ['MAIL_DRIVER' => 'mail', 'MAIL_ENCRYPTION' => 'null']);
        $this->assertSame('smtp', $old['MAIL_DRIVER']);
        $this->assertArrayNotHasKey('MAIL_MAILER', $old);
        $this->assertSame('tls', $old['MAIL_ENCRYPTION']);
    }

    public function test_environment_page_connects_a_mailbox_with_undo(): void
    {
        $app = $this->laravelApp(Customer::factory()->create());
        $this->mailbox($app->site, 'info');
        $this->mailbox($app->site);

        $page = Livewire::withoutLazyLoading()->test(Environment::class, ['appId' => $app->id])
            ->assertSee('The application cannot send mail from this server')
            ->assertSee('The sender address hello@example.com is an example address.')
            ->call('openMail')
            // 模态框位于页面表单内：自带表单会被浏览器丢弃。
            ->assertSeeHtml('wire:click="saveMail"')
            ->assertSet('mailboxId', Mailbox::where('name', 'noreply')->value('id'))
            ->set('mailPassword', 'wrong')
            ->call('saveMail')
            ->assertHasErrors('mailPassword');
        $this->assertSame(self::EXAMPLE, $this->env);

        $page->set('mailPassword', 'Posta-password-42')
            ->call('saveMail')
            ->assertHasNoErrors()
            ->assertSet('mailPassword', '')
            ->assertDispatched('toast', message: 'Sends as the noreply@roifex.com mailbox (mail.roifex.com, port 587).')
            ->assertDontSee('The application cannot send mail from this server');

        $this->assertStringContainsString("MAIL_MAILER=smtp\n", $this->env);
        $this->assertStringContainsString("MAIL_USERNAME=noreply@roifex.com\n", $this->env);
        $this->assertStringContainsString("MAIL_PASSWORD=Posta-password-42\n", $this->env);

        $page->call('restore', $app->envVersions()->first()->id);
        $this->assertSame(self::EXAMPLE, $this->env);
    }

    public function test_without_a_mailbox_the_page_links_to_open_one(): void
    {
        $app = $this->laravelApp();
        $domain = MailDomain::factory()->create(['name' => 'roifex.com', 'site_id' => $app->site_id]);

        Livewire::withoutLazyLoading()->test(Environment::class, ['appId' => $app->id])
            ->call('openMail')
            ->assertSee('has no mailbox yet')
            ->assertSee('noreply@roifex.com')
            ->assertSee(route('mail.show', $domain))
            ->call('saveMail')
            ->assertHasErrors('mailboxId');
    }

    public function test_overview_and_logs_explain_the_failure(): void
    {
        $app = $this->laravelApp();

        Livewire::withoutLazyLoading()->test(Overview::class, ['appId' => $app->id])
            ->assertSee('noreply@roifex.com')
            ->assertSee('Cannot send from this server');

        Livewire::withoutLazyLoading()->test(Logs::class, ['appId' => $app->id])
            ->assertSee('Mail refused: sending with sendmail (PHP mail()) is off on this server.')
            ->assertSee('Fix the mail settings');

        $this->assertNull(LogParser::mailHint('Order received'));
        $this->assertStringContainsString('sendmail', (string) LogParser::mailHint('sendmail: fatal: roifex(1001): not authorized to use sender=noreply@roifex.com'));
        $this->assertStringContainsString('without logging in', (string) LogParser::mailHint('Expected response code "250" but got code "454", with message "454 4.7.1 <x@gmail.com>: Relay access denied".'));
        $this->assertStringContainsString('without logging in', (string) LogParser::mailHint('554 5.7.1 <noreply@roifex.com>: Sender address rejected: Mail from this server may use roifex.com as sender only with a mailbox login on port 587'));
        $this->assertStringContainsString('password is wrong', (string) LogParser::mailHint('Failed to authenticate on SMTP server with username "noreply@roifex.com" using the following authenticators: "LOGIN", "PLAIN". Authenticator "LOGIN" returned "Expected response code "235" but got code "535", with message "535 5.7.8 Error: authentication failed: authentication failure".'));
        $this->assertStringContainsString('does not belong to the mailbox', (string) LogParser::mailHint('553 5.7.1 <satis@roifex.com>: Sender address rejected: not owned by user noreply@roifex.com'));
        $this->assertStringContainsString('587', (string) LogParser::mailHint('Connection could not be established with host "127.0.0.1:2525": stream_socket_client(): Unable to connect'));
    }

    public function test_wordpress_smtp_plugins_are_recognised(): void
    {
        $this->assertNull(MailEnv::wordpressSmtpPlugin([['name' => 'akismet', 'status' => 'active', 'title' => 'Akismet']]));
        $this->assertNull(MailEnv::wordpressSmtpPlugin([['name' => 'wp-mail-smtp', 'status' => 'inactive', 'title' => 'WP Mail SMTP']]));
        $this->assertSame('WP Mail SMTP', MailEnv::wordpressSmtpPlugin([['name' => 'wp-mail-smtp', 'status' => 'active', 'title' => 'WP Mail SMTP']]));
        $this->assertSame('my-smtp-relay', MailEnv::wordpressSmtpPlugin([['name' => 'my-smtp-relay', 'status' => 'must-use', 'title' => '']]));
    }
}
