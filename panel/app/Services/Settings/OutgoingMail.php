<?php

namespace App\Services\Settings;

use App\Mail\PanelMail;
use App\Models\Setting;
use App\Services\Mail\MailSettings;
use App\Services\Mail\ReverseDns;
use Illuminate\Contracts\Mail\Mailer;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Throwable;

/**
 * 面板发送自身邮件（通知、邀请）的方式：通过本服务器的邮件服务器
 * （配置好邮件功能后的 Postfix），或管理员自行选择的 SMTP 服务器。
 * SMTP 密码以加密方式保存。
 */
class OutgoingMail
{
    public const KEY = 'panel.mail';

    /** coreutils 的 timeout，用于终止未能完成发送的 sendmail。 */
    private const TIMEOUT = '/usr/bin/timeout';

    /** 加密方式选项：key => 名称。 */
    public const ENCRYPTION = [
        'starttls' => 'STARTTLS (587)',
        'tls' => 'SSL/TLS (465)',
        'none' => 'None',
    ];

    private const DEFAULTS = [
        'mode' => 'server',
        'host' => '',
        'port' => 587,
        'encryption' => 'starttls',
        'username' => '',
        'password' => null,
        'from_address' => '',
        'from_name' => 'Cpx',
    ];

    /**
     * 已保存的设置；密码保持加密状态。
     *
     * @return array<string, mixed>
     */
    public function settings(): array
    {
        return array_replace(self::DEFAULTS, (array) Setting::get(self::KEY, []));
    }

    /**
     * @param  array<string, mixed>  $values  password 为 null 时沿用已保存的密码
     */
    public function save(array $values): void
    {
        $settings = array_replace($this->settings(), array_intersect_key($values, self::DEFAULTS));
        if (array_key_exists('password', $values) && $values['password'] !== null) {
            $settings['password'] = $values['password'] === '' ? null : Crypt::encryptString($values['password']);
        } else {
            $settings['password'] = $this->settings()['password'];
        }
        Setting::put(self::KEY, $settings);
    }

    /**
     * 当前无法发送邮件的原因；可以发送时返回 null。
     */
    public function problem(): ?string
    {
        $s = $this->settings();
        if ($s['mode'] === 'smtp') {
            return $s['host'] === '' ? __('No SMTP server was entered.') : null;
        }

        return app(MailSettings::class)->isSetUp() || is_executable((string) config('cpx.mail.sendmail'))
            ? null
            : __('No mail server is installed on this server. Set it up in the Email section or enter an SMTP server.');
    }

    /**
     * 面板发出的邮件虽能送出，但可能在途中被拒的原因：
     * 通过 Postfix 发送时，涉及本服务器的反向 DNS。
     */
    public function deliveryWarning(): ?string
    {
        if ($this->problem() !== null || $this->settings()['mode'] === 'smtp') {
            return null;
        }

        return app(ReverseDns::class)->problem();
    }

    public function fromAddress(): string
    {
        $s = $this->settings();
        if ($s['from_address'] !== '') {
            return $s['from_address'];
        }
        $host = Setting::get('panel.hostname') ?: Setting::get('mail.hostname') ?: 'localhost.localdomain';

        return 'cpx@'.preg_replace('/^(panel|mail)\./', '', (string) $host);
    }

    /**
     * 将 $body 发送给 $to。返回 null，或失败的原因。
     *
     * @param  list<string>  $to
     */
    public function send(array $to, string $subject, string $body): ?string
    {
        if ($to === []) {
            return __('No recipients.');
        }
        if ($problem = $this->problem()) {
            return $problem;
        }
        $started = microtime(true);
        try {
            $mail = (new PanelMail($subject, $body))->from($this->fromAddress(), $this->settings()['from_name'] ?: 'Cpx');
            $this->mailer()->to($to)->send($mail);
        } catch (Throwable $e) {
            $limit = $this->sendmailTimeout();
            if ($this->settings()['mode'] !== 'smtp' && $limit !== null && microtime(true) - $started >= $limit) {
                return __('The server\'s mail program (sendmail) did not answer within :seconds seconds and was stopped.', ['seconds' => $limit]);
            }

            return Str::limit($e->getMessage(), 300);
        }

        return null;
    }

    /**
     * 以 SMTP 方式（-bs）与 sendmail 通信，使拒绝信息能以应答形式返回。
     * 它运行在 timeout(1) 之下：sendmail 自身没有时间限制，而 Postfix 在
     * 无法写入邮件队列时会一直等待。timeout 会终止它及其启动的进程。
     */
    public function sendmailCommand(): string
    {
        $command = config('cpx.mail.sendmail').' -bs -i';
        $limit = $this->sendmailTimeout();

        return $limit === null ? $command : self::TIMEOUT.' -k 5 '.$limit.' '.$command;
    }

    /**
     * sendmail 获得的秒数；无法限制时返回 null。
     */
    private function sendmailTimeout(): ?int
    {
        $seconds = (int) config('cpx.mail.sendmail_timeout');

        return $seconds > 0 && is_executable(self::TIMEOUT) ? $seconds : null;
    }

    private function mailer(): Mailer
    {
        $s = $this->settings();
        $config = $s['mode'] === 'smtp' ? [
            'transport' => 'smtp',
            'scheme' => $s['encryption'] === 'tls' ? 'smtps' : 'smtp',
            'host' => $s['host'],
            'port' => (int) $s['port'],
            'username' => $s['username'] ?: null,
            'password' => $s['password'] ? Crypt::decryptString($s['password']) : null,
            'timeout' => 15,
            'auto_tls' => $s['encryption'] !== 'none',
        ] : [
            'transport' => 'sendmail',
            'path' => $this->sendmailCommand(),
        ];
        config(['mail.mailers.cpx' => $config]);
        Mail::purge('cpx');

        return Mail::mailer('cpx');
    }
}
