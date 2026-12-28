<?php

namespace App\Services\Laravel;

use App\Models\Mailbox;
use App\Models\Site;
use App\Services\Mail\MailPassword;
use App\Services\Mail\MailSettings;

/**
 * 应用能否从本服务器发送邮件，以及实现这一点所需的邮箱登录
 * .env 值。
 *
 * 站点只能通过 587 端口上的邮箱登录来发送邮件，与任何邮件
 * 客户端一样：站点系统用户不能使用 sendmail（PHP 的 mail()），
 * 服务器上未经认证的 SMTP 也无处可中继，因为无人登录的邮件
 * 正是被入侵站点发送垃圾邮件时的样子。
 * Laravel 的 .env.example 保留 MAIL_MAILER=log（或不带登录的
 * 指向 127.0.0.1:2525 的 SMTP）以及 hello@example.com，因此新
 * 应用在其所有者为其开通邮箱之前不会发送任何邮件。
 *
 * 使用外部 SMTP 服务器或邮件 API（SES、Postmark、Mailgun…）的
 * 应用由所有者自行负责；此处只会报告示例发件地址。
 */
class MailEnv
{
    public const PORT = '587';

    /** 不发送邮件的 Mailer：消息只会写入日志或内存。 */
    private const NOT_SENDING = ['', 'log', 'array'];

    /** 将消息交给 sendmail 的 Mailer。 */
    private const SENDMAIL = ['sendmail', 'mail', 'native'];

    private const LOCAL_HOSTS = ['', '127.0.0.1', 'localhost', '::1', '[::1]', '0.0.0.0', 'mailpit', 'mailhog'];

    /** 通过 SMTP 或邮件 API 发送邮件的 WordPress 插件，按 slug 区分。 */
    private const WORDPRESS_SMTP = ['wp-mail-smtp', 'fluent-smtp', 'post-smtp', 'easy-wp-smtp', 'smtp-mailer', 'wp-smtp', 'gmail-smtp', 'mailgun', 'sendgrid-email-delivery-simplified', 'wp-ses', 'mailin'];

    public function __construct(private readonly MailSettings $settings) {}

    /**
     * 服务器没有邮件服务器时为 false，此时没有可用于发送的
     * 邮箱。
     */
    public function available(): bool
    {
        return $this->settings->isSetUp();
    }

    /**
     * 服务器上的应用用于登录的主机：邮件服务器的名称，其证书
     * 正是 STARTTLS 校验的对象。
     */
    public function host(): ?string
    {
        return $this->settings->hostname();
    }

    /**
     * .env 中的邮件设置，采用 problems() 读取的结构。
     *
     * @param  array<string, string>  $env
     * @return array{mailer: string, host: string, port: string, username: string, from: string}
     */
    public static function fromEnv(array $env): array
    {
        $get = fn (string $key) => self::clean($env[$key] ?? '');

        return [
            'mailer' => strtolower($get('MAIL_MAILER') !== '' ? $get('MAIL_MAILER') : $get('MAIL_DRIVER')),
            'host' => strtolower($get('MAIL_HOST')),
            'port' => $get('MAIL_PORT'),
            'username' => strtolower($get('MAIL_USERNAME')),
            'from' => strtolower($get('MAIL_FROM_ADDRESS')),
        ];
    }

    /**
     * 导致应用无法发送邮件的问题，以句子形式给出；能发送时为空
     * （或没有邮件服务器时）。
     *
     * @param  array{mailer?: mixed, host?: mixed, port?: mixed, username?: mixed, from?: mixed}  $mail
     * @return list<string>
     */
    public function problems(array $mail): array
    {
        if (! $this->available()) {
            return [];
        }
        $mailer = strtolower(self::clean($mail['mailer'] ?? ''));
        $host = strtolower(self::clean($mail['host'] ?? ''));
        $username = strtolower(self::clean($mail['username'] ?? ''));
        $from = strtolower(self::clean($mail['from'] ?? ''));
        $ours = in_array($host, [...self::LOCAL_HOSTS, strtolower((string) $this->host())], true);
        $problems = [];
        if (in_array($mailer, self::NOT_SENDING, true)) {
            $problems[] = __('Mail is not sent, only written to the application\'s log (MAIL_MAILER=:mailer).', ['mailer' => $mailer === '' ? 'log' : $mailer]);
        } elseif (in_array($mailer, self::SENDMAIL, true)) {
            $problems[] = __('Sending with sendmail (PHP mail()) is off on this server.');
        } elseif ($mailer === 'smtp' && $ours && $username === '') {
            $problems[] = __('The app connects to :address without logging in. This server does not accept mail sent without a login.', ['address' => ($host ?: '127.0.0.1').':'.(self::clean($mail['port'] ?? '') ?: '25')]);
        }
        if ($from === '' || self::isExample($from)) {
            $problems[] = $from === '' ? __('The sender address (MAIL_FROM_ADDRESS) is empty.') : __('The sender address :from is an example address.', ['from' => $from]);
        } elseif ($mailer === 'smtp' && $ours && str_contains($username, '@') && $from !== $username) {
            $problems[] = __('The sender address :from is not the mailbox :username that logs in. A mailbox may send only as its own address.', ['from' => $from, 'username' => $username]);
        }

        return $problems;
    }

    /**
     * 以 $mailbox 身份发送邮件所需的 .env 值：邮件服务器 587 端口上的
     * SMTP 及其登录信息，并以该邮箱地址作为发件人。
     *
     * @param  array<string, string>  $env
     * @return array<string, string>
     */
    public function values(Mailbox $mailbox, string $password, array $env): array
    {
        $values = [
            'MAIL_MAILER' => 'smtp',
            'MAIL_HOST' => (string) $this->host(),
            'MAIL_PORT' => self::PORT,
            'MAIL_USERNAME' => $mailbox->address(),
            'MAIL_PASSWORD' => $password,
            'MAIL_FROM_ADDRESS' => $mailbox->address(),
        ];
        // Laravel 6 读取的是 MAIL_DRIVER。
        if (array_key_exists('MAIL_DRIVER', $env) && ! array_key_exists('MAIL_MAILER', $env)) {
            $values['MAIL_DRIVER'] = $values['MAIL_MAILER'];
            unset($values['MAIL_MAILER']);
        }
        // 587 端口上的 STARTTLS，而不是从第一个字节开始的 TLS。
        if (array_key_exists('MAIL_SCHEME', $env)) {
            $values['MAIL_SCHEME'] = 'smtp';
        }
        if (array_key_exists('MAIL_ENCRYPTION', $env)) {
            $values['MAIL_ENCRYPTION'] = 'tls';
        }

        return $values;
    }

    /**
     * 站点应用可以其身份发送邮件的邮箱：其邮件域中的
     * 各个邮箱。
     *
     * @return list<Mailbox>
     */
    public static function mailboxes(Site $site): array
    {
        return $site->mailDomain?->mailboxes()->orderBy('name')->get()->all() ?? [];
    }

    public static function passwordMatches(Mailbox $mailbox, string $password): bool
    {
        return MailPassword::verify($password, (string) $mailbox->password_hash);
    }

    /**
     * 将 $values 设置到 $content 中，其余各行保持不变。
     *
     * @param  array<string, string>  $values
     */
    public static function write(string $content, array $values): string
    {
        return EnvFile::apply($content, $values + EnvFile::values($content));
    }

    /**
     * 通过 SMTP 或邮件 API 发送邮件的已启用 WordPress 插件；
     * WordPress 使用 PHP 的 mail() 时为 null。
     *
     * @param  list<array<string, mixed>>  $plugins
     */
    public static function wordpressSmtpPlugin(array $plugins): ?string
    {
        foreach ($plugins as $plugin) {
            $slug = strtolower((string) ($plugin['name'] ?? ''));
            if (in_array((string) ($plugin['status'] ?? ''), ['active', 'active-network', 'must-use'], true)
                && (in_array($slug, self::WORDPRESS_SMTP, true) || str_contains($slug, 'smtp'))) {
                return (string) (($plugin['title'] ?? '') ?: $slug);
            }
        }

        return null;
    }

    private static function isExample(string $address): bool
    {
        $domain = strtolower(substr(strrchr($address, '@') ?: '@', 1));

        return $domain === ''
            || in_array($domain, ['example.com', 'example.org', 'example.net', 'localhost', 'laravel.com'], true)
            || preg_match('/\.(example|test|local|localhost|invalid)$/', $domain) === 1;
    }

    /**
     * phpdotenv 会把 null 和 (null) 读取为 null。
     */
    private static function clean(mixed $value): string
    {
        $value = trim((string) $value);

        return in_array(strtolower($value), ['null', '(null)'], true) ? '' : $value;
    }
}
