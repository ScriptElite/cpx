<?php

namespace App\Services\Security;

use App\Models\Setting;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Services\Agent\AgentUnavailableException;
use App\Services\Databases\DatabaseServers;
use App\Services\Settings\PanelSettings;
use Illuminate\Support\Facades\Cache;

/**
 * Cpx 管理的服务器 SSH 设置：root 是否可以登录（以及如何登录），
 * 以及是否接受密码。SFTP 账户无论何种设置都保留其密码。当服务器上没有
 * 任何可登录的管理员账户拥有 SSH 密钥时，agent 会拒绝关闭密码登录。
 *
 * 其端口分两步变更，以免有人被锁在门外：新端口在旧端口旁边开放，
 * 管理员通过新端口登录后，才关闭旧端口（或放弃此次变更）。在此之前两者
 * 都保持开放；没有截止时间，因为两者同时开放是安全的。
 */
class Ssh
{
    public const ROOT_LOGIN = [
        'prohibit-password' => 'SSH key only',
        'no' => 'Off',
        'yes' => 'With a password or key',
    ];

    /** 等待确认的端口变更：{from, to, at}。 */
    private const PORT_CHANGE = 'security.ssh_port_change';

    /**
     * Cpx 运行或可能安装的服务所用端口：web、邮件、DNS、
     * 数据库、缓存、Nginx 后端的 Apache，以及更新辅助程序。
     */
    public const RESERVED_PORTS = [53, 80, 443, 25, 465, 587, 110, 995, 143, 993, 4190, 3306, 5432, 5433, 6379, 11211, 7080, 8081, 11332, 11333, 11334];

    public function __construct(private readonly AgentClient $agent) {}

    /**
     * sshd 的有效设置：是否安装、root_login、password_auth、
     * ports、managed 和 key_accounts。
     *
     * @return array<string, mixed>
     *
     * @throws AgentException
     */
    public function status(): array
    {
        $status = (array) $this->agent->call('ssh.status', [], 30);
        $ports = array_values(array_map('intval', $status['ports'] ?? []));
        if ($ports !== [] && $ports !== app(Firewall::class)->sshPorts()) {
            Setting::put('security.ssh_ports', $ports);
            try {
                app(Firewall::class)->reapply();
            } catch (AgentException) {
                // 防火墙页面会显示差异，并在保存时应用。
            }
        }

        return $status;
    }

    /**
     * @return array<string, mixed>
     *
     * @throws AgentException
     */
    public function apply(string $rootLogin, bool $passwordAuth): array
    {
        return (array) $this->agent->call('ssh.apply', ['root_login' => $rootLogin, 'password_auth' => $passwordAuth], config('cpx.agent.job_timeout'));
    }

    /**
     * 当前的 SSH 端口：变更等待期间为旧端口。
     */
    public function port(): int
    {
        $change = $this->portChange();

        return $change ? (int) $change['from'] : app(Firewall::class)->sshPorts()[0];
    }

    /**
     * @return array{from: int, to: int, at: string}|null
     */
    public function portChange(): ?array
    {
        return Setting::get(self::PORT_CHANGE);
    }

    /**
     * $port 不能作为 SSH 端口的原因；可以时返回 null。
     */
    public function portProblem(int $port): ?string
    {
        $panel = app(PanelSettings::class)->ports();

        return match (true) {
            $port !== 22 && ($port < 1024 || $port > 65535) => __('The port must be 22 or between 1024 and 65535.'),
            $port === $this->port() => __('SSH is already on this port.'),
            in_array($port, $panel, true) || $port === app(DatabaseServers::class)->managerPort() => __(':port is the panel\'s port; choose another port.', ['port' => $port]),
            in_array($port, self::RESERVED_PORTS, true) => __(':port belongs to the web, mail, DNS or database services; choose another port.', ['port' => $port]),
            default => null,
        };
    }

    /**
     * 同时让 SSH 在 $port 上开放；旧端口在变更被确认或放弃之前继续工作。
     *
     * @throws AgentException
     */
    public function changePort(int $port): void
    {
        $from = $this->port();
        $this->applyPorts([$port, $from]);
        Setting::put(self::PORT_CHANGE, ['from' => $from, 'to' => $port, 'at' => now()->toIso8601String()]);
    }

    /**
     * 保留新端口并关闭旧端口。
     *
     * @throws AgentException
     */
    public function confirmPort(): void
    {
        $change = $this->portChange();
        if ($change !== null) {
            $this->applyPorts([(int) $change['to']]);
            Setting::put(self::PORT_CHANGE, null);
        }
    }

    /**
     * 仅回退到旧端口。
     *
     * @throws AgentException
     */
    public function revertPort(): void
    {
        $change = $this->portChange();
        if ($change !== null) {
            $this->applyPorts([(int) $change['from']]);
            Setting::put(self::PORT_CHANGE, null);
        }
    }

    /**
     * 让 sshd 监听 $ports，随后让防火墙、SFTP 连接信息以及
     * Fail2ban（由 agent 处理）随之更新。
     *
     * @param  list<int>  $ports
     *
     * @throws AgentException
     */
    private function applyPorts(array $ports): void
    {
        $status = (array) $this->agent->call('ssh.ports.apply', ['ports' => $ports], config('cpx.agent.job_timeout'));
        Setting::put('security.ssh_ports', array_values(array_map('intval', $status['ports'] ?? $ports)));
        Cache::forget('cpx.ftp.port');
        try {
            app(Firewall::class)->reapply();
        } catch (AgentException $e) {
            report($e);
        }
    }

    public static function message(AgentException $e): string
    {
        return match (true) {
            $e instanceof AgentUnavailableException => __('The server agent cannot be reached.'),
            str_contains($e->reason, 'no administrator account') => __('No administrator account on the server has an SSH key. Before turning off password sign-in, add a key to root or an account with sudo; otherwise you cannot get into the server over SSH.'),
            str_contains($e->reason, 'not installed') => __('The SSH server is not installed.'),
            str_contains($e->reason, 'sshd rejected') => __('The SSH server did not accept the new setting; the previous setting was kept.'),
            str_contains($e->reason, 'in use by another program') => __('Another program on the server uses this port; choose another port.'),
            str_contains($e->reason, 'does not answer on port') => __('The SSH server did not answer on the new port; the previous setting was restored and SSH runs on its old port.'),
            str_contains($e->reason, 'ListenAddress') => __('A ListenAddress line in sshd_config names its own port; fix that line by hand. Nothing was changed.'),
            default => __('The SSH setting could not be applied: :reason', ['reason' => $e->reason]),
        };
    }
}
