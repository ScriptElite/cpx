<?php

namespace App\Services\Setup;

use App\Models\BackupTarget;
use App\Models\Certificate;
use App\Models\Setting;
use App\Models\User;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Services\Dns\DnsSettings;
use App\Services\Security\Firewall;
use App\Services\Settings\Notifications;
use App\Services\Settings\PanelSettings;
use App\Services\Updates\Updates;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * 新服务器的首次运行：在尚无人拥有账户时用于打开面板的一次性设置链接，
 * 以及设置向导的进度。
 *
 * install.sh 会打印该链接（cpx:setup-url）；打开它的人创建第一位管理员。
 * 在此之前，该链接是唯一入口，仅能使用一次，有效期为 SETUP_HOURS，且只有
 * 服务器上的 root 才能生成新链接（sudo cpx setup-url）。root 的密码永远不会
 * 经过浏览器。
 *
 * 向导会依次带领完成一台全新托管服务器所需的配置。每个步骤都保存或跳过；
 * 在管理员完成向导之前，概览页会列出仍未完成的事项，向导可从工具与设置中
 * 再次运行。
 */
class FirstRun
{
    /** 设置链接的有效期。 */
    public const SETUP_HOURS = 24;

    /** 管理员账户之后的向导步骤：slug => 名称。 */
    public const STEPS = [
        'server' => 'Server',
        'nameservers' => 'Name servers',
        'panel' => 'Panel address',
        'notifications' => 'Notifications',
        'firewall' => 'Firewall',
        'defaults' => 'Defaults',
        'backups' => 'Backups',
    ];

    private const TOKEN = 'setup.token';

    private const PROGRESS = 'setup.wizard';

    public function __construct(private readonly AgentClient $agent) {}

    /**
     * 当服务器没有可更改面板的管理员时为 true：这正是设置链接所针对的状态。
     */
    public function needsAdministrator(): bool
    {
        return ! User::where('is_admin', true)->whereNull('customer_id')->whereNull('removed_at')->whereNull('invite_token')
            ->where(fn ($q) => $q->where('role', 'full')->orWhereNull('role'))->exists();
    }

    /**
     * 新设置链接的令牌；之前的链接随即失效。
     *
     * @return array{token: string, expires_at: Carbon}
     */
    public function newToken(): array
    {
        $token = Str::random(48);
        $expires = now()->addHours(self::SETUP_HOURS);
        Setting::put(self::TOKEN, ['hash' => hash('sha256', $token), 'expires_at' => $expires->toIso8601String()]);

        return ['token' => $token, 'expires_at' => $expires];
    }

    /**
     * 当 $token 是当前设置链接的令牌且仍然有效时为 true。
     */
    public function validToken(string $token): bool
    {
        $saved = Setting::get(self::TOKEN);
        if (! is_array($saved) || ! isset($saved['hash'], $saved['expires_at']) || ! $this->needsAdministrator()) {
            return false;
        }

        return hash_equals($saved['hash'], hash('sha256', $token)) && Carbon::parse($saved['expires_at'])->isFuture();
    }

    /**
     * 通过设置链接创建第一位管理员，并关闭该链接。
     */
    public function createAdministrator(string $name, string $email, string $password, ?string $locale): User
    {
        $user = User::create([
            'name' => $name,
            'email' => mb_strtolower($email),
            'password' => $password,
        ]);
        $user->forceFill(['role' => 'full', 'locale' => $locale, 'email_verified_at' => now()])->save();
        Setting::put(self::TOKEN, null);

        return $user;
    }

    /**
     * 面板响应的地址，供设置链接使用：服务器的第一个 IPv4 地址
     * （新服务器上面板自身名称很少已指向这里），其次是其名称。
     *
     * @return list<string> https://host:port
     */
    public function panelUrls(): array
    {
        $port = app(PanelSettings::class)->port();
        $hosts = [];
        try {
            $found = (array) $this->agent->call('system.addresses');
            if (! empty($found['ipv4'][0])) {
                $hosts[] = $found['ipv4'][0];
            }
        } catch (AgentException) {
            // 在能解析的情况下，下面的名称仍然可用。
        }
        foreach ([Setting::get('panel.hostname'), Setting::get('server.hostname'), gethostname() ?: null] as $name) {
            if (is_string($name) && str_contains($name, '.') && ! in_array($name, $hosts, true)) {
                $hosts[] = $name;
                break;
            }
        }
        if ($hosts === []) {
            $hosts[] = (string) (gethostname() ?: 'localhost');
        }

        return array_map(fn ($h) => 'https://'.$h.':'.$port, $hosts);
    }

    /**
     * @return array{steps: array<string, string>, started_at: ?string, completed_at: ?string}
     */
    public function progress(): array
    {
        $saved = (array) Setting::get(self::PROGRESS, []);

        return [
            'steps' => array_intersect_key((array) ($saved['steps'] ?? []), self::STEPS),
            'started_at' => $saved['started_at'] ?? null,
            'completed_at' => $saved['completed_at'] ?? null,
        ];
    }

    /**
     * 将某步骤记录为已保存（done）或已跳过（skipped）。
     */
    public function mark(string $step, string $state): void
    {
        if (! isset(self::STEPS[$step]) || ! in_array($state, ['done', 'skipped'], true)) {
            return;
        }
        $progress = $this->progress();
        // 已保存的步骤在之后被跳过时仍保持已保存状态。
        if ($state === 'done' || ($progress['steps'][$step] ?? null) !== 'done') {
            $progress['steps'][$step] = $state;
        }
        $this->save($progress);
    }

    public function start(): void
    {
        $progress = $this->progress();
        if ($progress['started_at'] === null) {
            $progress['started_at'] = now()->toIso8601String();
            $this->save($progress);
        }
    }

    public function complete(): void
    {
        $progress = $this->progress();
        $progress['started_at'] ??= now()->toIso8601String();
        $progress['completed_at'] = now()->toIso8601String();
        $this->save($progress);
    }

    public function started(): bool
    {
        return $this->progress()['started_at'] !== null;
    }

    public function completed(): bool
    {
        return $this->progress()['completed_at'] !== null;
    }

    /**
     * 概览页的“首次运行设置”列表：每个步骤是已完成（向导已保存，
     * 或设置已就位）、已跳过还是待处理，以及该步骤在向导中的地址。
     *
     * @return list<array{step: string, name: string, state: string, detail: ?string}>
     */
    public function checklist(): array
    {
        $saved = $this->progress()['steps'];
        $out = [];
        foreach (self::STEPS as $step => $name) {
            [$configured, $detail] = $this->configured($step);
            $state = ($saved[$step] ?? null) === 'done' || $configured ? 'done' : ($saved[$step] ?? 'open');
            $out[] = ['step' => $step, 'name' => __($name), 'state' => $state, 'detail' => $detail];
        }

        return $out;
    }

    /**
     * 既未完成也未跳过的步骤。
     */
    public function openCount(): int
    {
        return count(array_filter($this->checklist(), fn ($i) => $i['state'] === 'open'));
    }

    /**
     * 某步骤的设置是否在未经向导的情况下已经就位（例如在向导出现之前
     * 完成设置的服务器），以及关于已设置内容的简要说明（步骤完成后显示）。
     *
     * @return array{0: bool, 1: ?string}
     */
    private function configured(string $step): array
    {
        return match ($step) {
            'nameservers' => ($ns = app(DnsSettings::class)->nameservers()) !== [] ? [true, implode(', ', $ns)] : [false, null],
            'panel' => ($host = Setting::get('panel.hostname')) && Certificate::where('kind', 'panel')->whereNotNull('not_after')->exists() ? [true, $host] : [false, $host ?: __('IP address and port')],
            'notifications' => ($emails = app(Notifications::class)->settings()['emails']) !== [] ? [true, implode(', ', $emails)] : [false, null],
            'firewall' => app(Firewall::class)->enabled() ? [true, __('On')] : [false, null],
            'backups' => BackupTarget::exists() ? [true, BackupTarget::orderBy('id')->value('name')] : [false, null],
            'server' => [false, Setting::get('server.hostname')],
            'defaults' => [false, implode(' · ', array_filter([
                Setting::get('web.default_stack') === 'apache' ? 'Apache' : 'Nginx',
                ($php = Setting::get('php.default_version')) ? 'PHP '.$php : null,
                __(Updates::CHANNELS[app(Updates::class)->channel()]),
            ]))],
            default => [false, null],
        };
    }

    /**
     * @param  array{steps: array<string, string>, started_at: ?string, completed_at: ?string}  $progress
     */
    private function save(array $progress): void
    {
        Setting::put(self::PROGRESS, $progress);
    }
}
