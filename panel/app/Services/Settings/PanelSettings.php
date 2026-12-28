<?php

namespace App\Services\Settings;

use App\Enums\CertificateStatus;
use App\Models\Certificate;
use App\Models\Setting;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Services\Databases\DatabaseServers;
use App\Services\Security\Firewall;
use App\Services\Security\RememberedBrowsers;
use App\Support\Locales;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * 设置 → 常规与服务器：面板的时区、会话时长和端口，以及服务器的名称和时区。
 *
 * 时区是服务器（通过 timedatectl，使 cron 和日志保持一致）和面板（显示时间、
 * 如 03:00 备份等计划任务）共用的一项设置。日期始终以 UTC 存储。
 *
 * 更改端口绝不会把任何人锁在外面：cpx-web 会同时监听旧端口和新端口，
 * 直到管理员从新端口确认。若在 CONFIRM_MINUTES 内无人确认，
 * cpx:settings-check 会退回旧端口。
 */
class PanelSettings
{
    public const CACHE_KEY = 'cpx.panel.settings';

    /** 无活动多久后登录状态结束（分钟）。 */
    public const DEFAULT_SESSION_MINUTES = 120;

    /** 勾选“记住我”的浏览器默认被记住的天数。 */
    public const DEFAULT_REMEMBER_DAYS = 30;

    /** 设置 → 常规中可选的“记住我”天数；0 表示关闭。 */
    public const REMEMBER_CHOICES = [0, 1, 7, 30, 90];

    /** 端口更改等待从新端口确认的时长。 */
    public const CONFIRM_MINUTES = 10;

    /** 面板不可占用的端口：站点的 Web 端口、Nginx 之后的 Apache、PowerDNS 的 API。 */
    public const RESERVED_PORTS = [80, 443, 7080, 8081];

    public function __construct(private readonly AgentClient $agent) {}

    /**
     * 将已保存的时区和会话时长应用到本次请求或命令（AppServiceProvider）。
     * 数据库尚不存在时静默地不做任何事。
     */
    public static function apply(): void
    {
        try {
            $saved = Cache::rememberForever(self::CACHE_KEY, fn () => [
                'timezone' => Setting::get('panel.timezone'),
                'session' => Setting::get('panel.session_minutes'),
                'locale' => Setting::get('panel.locale'),
            ]);
        } catch (Throwable) {
            $saved = [];
        }
        if (! empty($saved['timezone'])) {
            config(['cpx.timezone' => $saved['timezone']]);
        }
        if (! empty($saved['session'])) {
            config(['session.lifetime' => (int) $saved['session']]);
        }
        config(['app.schedule_timezone' => config('cpx.timezone')]);
        if (Locales::supports($saved['locale'] ?? null)) {
            config(['cpx.locale' => $saved['locale']]);
        }
        // 命令、任务以及任何不涉及个人的场景都使用服务器语言；
        // SetLocale 会将请求切换为该用户的语言。
        Locales::apply(Locales::serverDefault());
    }

    public function timezone(): string
    {
        return (string) (Setting::get('panel.timezone') ?: config('cpx.timezone'));
    }

    /**
     * 服务器的默认语言：用于浏览器未请求面板支持的任何语言时的登录页，
     * 用于尚未选择语言的用户，也用于命令和 Webhook。
     */
    public function locale(): string
    {
        return Locales::supports($saved = Setting::get('panel.locale')) ? $saved : Locales::serverDefault();
    }

    public function setLocale(string $locale): void
    {
        Setting::put('panel.locale', $locale);
        config(['cpx.locale' => $locale]);
        $this->forget();
    }

    /** @return array{enabled: bool, text: string} */
    public function sshBanner(): array
    {
        try {
            $saved = (array) $this->agent->call('system.banner.get');

            return ['enabled' => (bool) ($saved['enabled'] ?? false), 'text' => (string) ($saved['text'] ?? '')];
        } catch (AgentException) {
            return ['enabled' => false, 'text' => ''];
        }
    }

    /** @throws AgentException */
    public function setSshBanner(bool $enabled, string $text): void
    {
        $this->agent->call('system.banner.set', ['enabled' => $enabled, 'text' => $text], config('cpx.agent.job_timeout'));
    }

    public function sessionMinutes(): int
    {
        return (int) (Setting::get('panel.session_minutes') ?: self::DEFAULT_SESSION_MINUTES);
    }

    /**
     * 先设置服务器时区，再设置面板时区。
     *
     * @throws AgentException
     */
    public function setTimezone(string $timezone): void
    {
        $this->agent->call('system.timezone.set', ['timezone' => $timezone], config('cpx.agent.job_timeout'));
        Setting::put('panel.timezone', $timezone);
        $this->forget();
    }

    public function setSessionMinutes(int $minutes): void
    {
        Setting::put('panel.session_minutes', $minutes);
        $this->forget();
    }

    /**
     * 勾选“记住我”的浏览器被记住的天数，从登录起算；0 表示关闭。
     */
    public function rememberDays(): int
    {
        $days = Setting::get('panel.remember_days');

        return $days === null ? self::DEFAULT_REMEMBER_DAYS : max(0, (int) $days);
    }

    /**
     * 更短的天数会同时缩短已被记住的浏览器，0 会全部忘记；
     * 更长的天数从下一次登录开始生效。
     */
    public function setRememberDays(int $days): void
    {
        Setting::put('panel.remember_days', $days);
        app(RememberedBrowsers::class)->limitTo($days);
    }

    /**
     * 服务器已知的时区，形如 Asia/Shanghai。
     *
     * @return list<string>
     */
    public function timezones(): array
    {
        try {
            $zones = (array) $this->agent->call('system.timezones');
        } catch (AgentException) {
            $zones = [];
        }

        return $zones !== [] ? array_values($zones) : ['Asia/Shanghai', 'UTC'];
    }

    /**
     * 服务器信息：主机名、操作系统、CPU、内存、时区、运行时长和地址。
     *
     * @return array<string, mixed>
     *
     * @throws AgentException
     */
    public function server(): array
    {
        return (array) $this->agent->call('system.info');
    }

    /**
     * @throws AgentException
     */
    public function setHostname(string $hostname): void
    {
        $this->agent->call('system.hostname.set', ['hostname' => $hostname], config('cpx.agent.job_timeout'));
        Setting::put('server.hostname', $hostname);
    }

    /**
     * 站点、面板和 Webmail 的轮转日志保留多少天（agent 每天轮转它们）。
     *
     * @throws AgentException
     */
    public function logKeepDays(): int
    {
        return (int) (((array) $this->agent->call('logs.rotation.get'))['keep_days'] ?? 14);
    }

    /**
     * @throws AgentException
     */
    public function setLogKeepDays(int $days): void
    {
        $this->agent->call('logs.rotation.set', ['keep_days' => $days], config('cpx.agent.job_timeout'));
    }

    /**
     * 面板（以及 phpMyAdmin、Adminer）响应的端口。
     */
    public function port(): int
    {
        return app(DatabaseServers::class)->managerPort();
    }

    /**
     * 等待确认的端口更改：{from, to, until}。
     *
     * @return array{from: int, to: int, until: string}|null
     */
    public function portChange(): ?array
    {
        return Setting::get('panel.port_change');
    }

    /**
     * cpx-web 当前监听的所有端口；有待确认的更改时新端口排在前面。
     *
     * @return list<int>
     */
    public function ports(): array
    {
        $change = $this->portChange();

        return $change ? [(int) $change['to'], (int) $change['from']] : [$this->port()];
    }

    /**
     * $port 不能作为面板端口的原因，或 null。
     */
    public function portProblem(int $port): ?string
    {
        return match (true) {
            $port < 1024 || $port > 65535 => __('The port must be between 1024 and 65535.'),
            in_array($port, self::RESERVED_PORTS, true) => __(':port is the port of the sites, Apache or the DNS server; choose another port.', ['port' => $port]),
            $port === $this->port() => __('The panel is already on this port.'),
            default => null,
        };
    }

    /**
     * 让面板同时监听 $port。旧端口会继续工作，直到从新端口确认更改或将其撤销。
     *
     * @throws AgentException
     */
    public function changePort(int $port): void
    {
        $from = $this->port();
        $this->agent->call('panel.web.ports', ['ports' => [$port, $from]], config('cpx.agent.job_timeout'));
        Setting::put('panel.port_change', ['from' => $from, 'to' => $port, 'until' => now()->addMinutes(self::CONFIRM_MINUTES)->toIso8601String()]);
        $this->reapplyFirewall();
    }

    /**
     * 保留新端口并关闭旧端口。
     *
     * @throws AgentException
     */
    public function confirmPort(): void
    {
        $change = $this->portChange();
        if ($change === null) {
            return;
        }
        $this->agent->call('panel.web.ports', ['ports' => [(int) $change['to']]], config('cpx.agent.job_timeout'));
        Setting::put('databases.manager_port', (int) $change['to']);
        Setting::put('panel.port_change', null);
        $this->reapplyFirewall();
    }

    /**
     * 只退回旧端口。
     *
     * @throws AgentException
     */
    public function revertPort(): void
    {
        $change = $this->portChange();
        if ($change === null) {
            return;
        }
        $this->agent->call('panel.web.ports', ['ports' => [(int) $change['from']]], config('cpx.agent.job_timeout'));
        Setting::put('panel.port_change', null);
        $this->reapplyFirewall();
    }

    /**
     * 随 db.manager.setup 发送的端口：有待确认的更改时不发送，
     * 以便 agent 同时保留两个端口。
     *
     * @return array{port?: int}
     */
    public function managerSetupParams(): array
    {
        return $this->portChange() === null ? ['port' => $this->port()] : [];
    }

    /**
     * 当端口更改等待确认的时间过长时为 true。
     */
    public function portChangeExpired(): bool
    {
        $change = $this->portChange();

        return $change !== null && Carbon::parse($change['until'])->isPast();
    }

    /**
     * 安装面板自有证书，替代 Let's Encrypt 的证书。
     *
     * @throws AgentException
     */
    public function uploadCertificate(string $certificate, string $key, string $chain): Certificate
    {
        // agent 接收的是位于证书之后的证书链，合并为一个 PEM。
        $info = $this->agent->call('ssl.panel.install', [
            'certificate' => trim($certificate)."\n".(trim($chain) === '' ? '' : trim($chain)."\n"),
            'private_key' => trim($key)."\n",
        ], config('cpx.agent.job_timeout'));
        $panel = Certificate::firstOrNew(['kind' => 'panel'], ['name' => 'panel']);
        $panel->fill([
            'source' => Certificate::CUSTOM,
            'challenge' => null,
            'auto_renew' => false,
            'status' => CertificateStatus::Active,
        ])->save();
        $panel->recordInstalled($info);

        return $panel;
    }

    private function reapplyFirewall(): void
    {
        try {
            app(Firewall::class)->reapply();
        } catch (AgentException $e) {
            report($e);
        }
    }

    private function forget(): void
    {
        Cache::forget(self::CACHE_KEY);
        self::apply();
    }
}
