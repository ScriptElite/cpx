<?php

namespace App\Services\Git;

use App\Enums\CertificateStatus;
use App\Models\Certificate;
use App\Models\Setting;
use App\Services\Settings\Notifications;
use Illuminate\Support\Facades\Crypt;
use Throwable;

/**
 * 人们可以连接其账户的 Git 主机，由管理员在"工具与设置 → Git 服务商"
 * 中配置。每个主机都需要在该主机上注册一个 OAuth 应用，并使用本面板
 * 的回调地址；client secret 加密存储。
 */
class GitProviders
{
    public const KEY = 'git.providers';

    /** @var array<string, class-string<GitProvider>> */
    public const CLASSES = ['github' => GitHub::class, 'gitlab' => GitLab::class, 'bitbucket' => Bitbucket::class];

    public const LABELS = ['github' => 'GitHub', 'gitlab' => 'GitLab', 'bitbucket' => 'Bitbucket'];

    /**
     * 各主机已保存的设置；secret 保持加密状态。
     *
     * @return array<string, array{client_id: string, client_secret: ?string, url: string}>
     */
    public function settings(): array
    {
        $saved = (array) Setting::get(self::KEY, []);
        $settings = [];
        foreach (array_keys(self::CLASSES) as $key) {
            $s = (array) ($saved[$key] ?? []);
            $settings[$key] = [
                'client_id' => (string) ($s['client_id'] ?? ''),
                'client_secret' => is_string($s['client_secret'] ?? null) ? $s['client_secret'] : null,
                'url' => (string) ($s['url'] ?? ($key === 'gitlab' ? GitLab::DEFAULT_URL : '')),
            ];
        }

        return $settings;
    }

    /**
     * @param  array{client_id: string, client_secret: ?string, url?: string}  $values  secret 为 null 时保留已保存的值，'' 表示删除
     */
    public function save(string $key, array $values): void
    {
        $all = $this->settings();
        $current = $all[$key];
        $all[$key] = [
            'client_id' => trim($values['client_id']),
            'client_secret' => match ($values['client_secret']) {
                null => $current['client_secret'],
                '' => null,
                default => Crypt::encryptString($values['client_secret']),
            },
            'url' => $key === 'gitlab' ? (rtrim(trim($values['url'] ?? ''), '/') ?: GitLab::DEFAULT_URL) : '',
        ];
        Setting::put(self::KEY, $all);
    }

    /**
     * 将某个主机已保存的设置恢复原样（用于撤销）。
     *
     * @param  array{client_id: string, client_secret: ?string, url: string}  $settings  secret 为存储时的原值
     */
    public function restore(string $key, array $settings): void
    {
        $all = $this->settings();
        $all[$key] = [
            'client_id' => (string) ($settings['client_id'] ?? ''),
            'client_secret' => is_string($settings['client_secret'] ?? null) ? $settings['client_secret'] : null,
            'url' => (string) ($settings['url'] ?? ''),
        ];
        Setting::put(self::KEY, $all);
    }

    public function isConfigured(string $key): bool
    {
        return $this->get($key) !== null;
    }

    /**
     * 管理员已配置好时返回该主机。
     */
    public function get(string $key): ?GitProvider
    {
        $s = $this->settings()[$key] ?? null;
        if ($s === null || $s['client_id'] === '' || $s['client_secret'] === null) {
            return null;
        }
        try {
            $secret = Crypt::decryptString($s['client_secret']);
        } catch (Throwable) {
            return null;
        }

        return $this->make($key, ['client_id' => $s['client_id'], 'client_secret' => $secret, 'url' => $s['url']]);
    }

    /**
     * @param  array{client_id: string, client_secret: string, url?: string}  $config
     */
    public function make(string $key, array $config): GitProvider
    {
        $class = self::CLASSES[$key];

        return new $class($config);
    }

    /**
     * 已配置好的主机，以键索引。
     *
     * @return array<string, GitProvider>
     */
    public function configured(): array
    {
        return array_filter(array_map(fn ($key) => $this->get($key), array_combine(array_keys(self::CLASSES), array_keys(self::CLASSES))));
    }

    /**
     * 用户允许访问后主机将其送回的位置；需填写到主机上的
     * OAuth 应用中。
     */
    public function callbackUrl(string $key): string
    {
        return $this->panelBase().route('git.callback', $key, false);
    }

    /**
     * Git 主机向其发送推送事件的地址。
     */
    public function webhookUrl(string $token): string
    {
        return $this->panelBase().route('laravel.webhook', $token, false);
    }

    /**
     * Git 主机访问面板时使用的地址：有主机名时用其名称与端口，
     * 否则用打开面板时的地址。
     */
    public function panelBase(): string
    {
        if (Setting::get('panel.hostname')) {
            return app(Notifications::class)->panelUrl();
        }

        return app()->runningInConsole() && ! app()->runningUnitTests() ? rtrim((string) config('app.url'), '/') : request()->getSchemeAndHttpHost();
    }

    /**
     * Webhook 是否可以强制要求有效证书：仅当面板有主机名并为其
     * 配有受信任的证书。通过 IP 地址打开的面板使用自签名
     * 证书。
     */
    public function panelHasTrustedCertificate(): bool
    {
        return Setting::get('panel.hostname') && Certificate::where('kind', 'panel')->where('status', CertificateStatus::Active)->exists();
    }
}
