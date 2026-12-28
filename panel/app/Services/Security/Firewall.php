<?php

namespace App\Services\Security;

use App\Models\DnsZone;
use App\Models\Setting;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Services\Agent\AgentUnavailableException;
use App\Services\Databases\DatabaseServers;
use App\Services\Mail\MailSettings;
use App\Services\Monitor\IpBlocks;
use App\Services\Monitor\MonitorException;
use App\Services\Settings\PanelSettings;
use Illuminate\Support\Str;

/**
 * 端口防火墙（安全 → 防火墙）：开启后，服务器只响应其规则开放的端口。
 * Cpx 自身的服务有预置规则（面板的规则无法关闭）；管理员可以添加自己的规则，
 * 对所有人开放或仅对部分地址开放，也可以拒绝部分指定地址。IP 封禁
 * （Live Monitor）是独立的，并且优先执行。
 *
 * agent 会拒绝会切断管理员自身与面板连接的规则，因此误操作不会把人锁在门外。
 */
class Firewall
{
    private const KEY = 'security.firewall';

    public const PROTOCOLS = ['tcp' => 'TCP', 'udp' => 'UDP', 'both' => 'TCP and UDP'];

    public const MAX_RULES = 80;

    public const PORTS_PATTERN = '/^\d{1,5}(?:-\d{1,5})?(?:\s*,\s*\d{1,5}(?:-\d{1,5})?)*$/';

    public function __construct(private readonly AgentClient $agent) {}

    /**
     * 已保存的设置：是否开启、启用了哪些预置规则，以及管理员自定义的规则。
     *
     * @return array{enabled: bool, services: array<string, bool>, rules: list<array<string, mixed>>}
     */
    public function settings(): array
    {
        $s = (array) Setting::get(self::KEY, []);

        return [
            'enabled' => (bool) ($s['enabled'] ?? false),
            'services' => (array) ($s['services'] ?? []),
            'rules' => array_values((array) ($s['rules'] ?? [])),
        ];
    }

    public function enabled(): bool
    {
        return $this->settings()['enabled'];
    }

    /**
     * Cpx 的预置规则：id => 名称、端口、协议、是否启用、
     * 是否允许关闭，以及存在的原因。
     *
     * @param  array{enabled: bool, services: array<string, bool>, rules: list<array<string, mixed>>}|null  $settings  为 null 时使用已保存的设置
     * @return array<string, array<string, mixed>>
     */
    public function services(?array $settings = null): array
    {
        $on = ($settings ?? $this->settings())['services'];
        $panel = implode(', ', app(PanelSettings::class)->ports());
        $mail = app(MailSettings::class)->isSetUp();
        $dns = (Setting::get('dns.server', [])['state'] ?? null) === 'ready' || DnsZone::exists();
        $list = [
            'panel' => [__('Cpx panel'), (string) $panel, 'tcp', true, true, __('Panel, phpMyAdmin and Adminer; cannot be closed')],
            'web' => [__('Websites'), '80, 443', 'tcp', true, false, __('HTTP and HTTPS')],
            'ssh' => [__('SSH and SFTP'), implode(', ', $this->sshPorts()), 'tcp', true, false, __('Server management and FTP accounts')],
            'mail' => [__('Email'), '25, 465, 587, 110, 995, 143, 993', 'tcp', $mail, false, __('SMTP, POP3 and IMAP')],
            'dns' => [__('DNS server'), '53', 'both', $dns, false, __('The name server of your domains')],
            'databases' => [__('Remote database connection'), '3306, 5432', 'tcp', false, false, __('MySQL/MariaDB and PostgreSQL; only if connecting from outside')],
        ];
        $out = [];
        foreach ($list as $id => [$name, $ports, $protocol, $default, $locked, $help]) {
            $out[$id] = [
                'id' => $id, 'name' => $name, 'ports' => $ports, 'protocol' => $protocol, 'help' => $help, 'locked' => $locked,
                'enabled' => $locked || (bool) ($on[$id] ?? $default),
            ];
        }

        return $out;
    }

    /**
     * 最近一次从服务器读取到的 SSH 端口。
     *
     * @return list<int>
     */
    public function sshPorts(): array
    {
        $ports = (array) Setting::get('security.ssh_ports', [22]);

        return $ports ?: [22];
    }

    /**
     * agent 所需的规则形式。
     *
     * @param  array{enabled: bool, services: array<string, bool>, rules: list<array<string, mixed>>}  $settings
     * @return list<array<string, mixed>>
     */
    private function compile(array $settings): array
    {
        $out = [];
        foreach ($this->services($settings) as $id => $s) {
            if ($s['enabled']) {
                $out[] = ['id' => 'svc-'.$id, 'name' => $s['name'], 'ports' => $s['ports'], 'protocol' => $s['protocol'], 'sources' => [], 'action' => 'allow'];
            }
        }
        foreach ($settings['rules'] as $r) {
            if ($r['enabled'] ?? true) {
                $out[] = ['id' => $r['id'], 'name' => $r['name'], 'ports' => $r['ports'], 'protocol' => $r['protocol'], 'sources' => array_values($r['sources'] ?? []), 'action' => $r['action']];
            }
        }

        return $out;
    }

    /**
     * 保存新设置并应用。当 agent 拒绝这些设置时不做任何修改
     * （例如因为它们会把 $ip 挡在门外）。
     *
     * @param  array{enabled: bool, services: array<string, bool>, rules: list<array<string, mixed>>}  $settings
     *
     * @throws AgentException
     * @throws MonitorException 携带面向用户的消息
     */
    public function save(array $settings, ?string $ip): void
    {
        $params = ['enabled' => $settings['enabled'], 'rules' => $this->compile($settings)];
        if ($ip !== null && $ip !== '' && filter_var($ip, FILTER_VALIDATE_IP)) {
            $params['protect'] = ['address' => $ip, 'port' => app(DatabaseServers::class)->managerPort()];
        }
        try {
            $this->agent->call('firewall.rules.apply', $params, config('cpx.agent.job_timeout'));
        } catch (AgentException $e) {
            if ($e->getCode() === AgentException::INVALID_PARAMS) {
                throw new MonitorException(self::message($e), previous: $e);
            }
            throw $e;
        }
        Setting::put(self::KEY, $settings);
    }

    /**
     * 再次应用已保存的设置（在面板端口或 SSH 端口发生变化之后）。
     *
     * @throws AgentException
     */
    public function reapply(): void
    {
        $settings = $this->settings();
        if ($settings['enabled']) {
            $this->agent->call('firewall.rules.apply', ['enabled' => true, 'rules' => $this->compile($settings)], config('cpx.agent.job_timeout'));
        }
    }

    /**
     * 过滤规则在服务器上是否生效，以及哪些服务在监听。
     *
     * @return array<string, mixed>
     *
     * @throws AgentException
     */
    public function status(): array
    {
        return (array) $this->agent->call('firewall.rules', [], 30);
    }

    /**
     * 校验一条规则；按字段返回错误。
     *
     * @param  array<string, mixed>  $rule
     * @return array<string, string>
     */
    public function problems(array $rule): array
    {
        $out = [];
        if (trim((string) $rule['name']) === '' || mb_strlen((string) $rule['name']) > 80) {
            $out['name'] = __('Give the rule a name of 1-80 characters.');
        }
        $ports = trim((string) $rule['ports']);
        $valid = preg_match(self::PORTS_PATTERN, $ports);
        foreach ($valid ? explode(',', $ports) : [] as $part) {
            [$lo, $hi] = array_pad(array_map('intval', explode('-', trim($part))), 2, null);
            $hi ??= $lo;
            $valid = $valid && $lo >= 1 && $hi <= 65535 && $lo <= $hi;
        }
        if (! $valid) {
            $out['ports'] = __('Write ports like 8080, or 3000, 3001, or 49152-49352.');
        }
        if (! array_key_exists($rule['protocol'], self::PROTOCOLS)) {
            $out['protocol'] = __('Choose a protocol.');
        }
        foreach ($rule['sources'] as $source) {
            try {
                IpBlocks::normalize($source);
            } catch (MonitorException) {
                $out['sources'] = __('":source" is not an IP address or range.', ['source' => $source]);
            }
        }
        if (count($rule['sources']) > 50) {
            $out['sources'] = __('At most 50 addresses can be written.');
        }
        if ($rule['action'] === 'deny' && $rule['sources'] === []) {
            $out['sources'] = __('Write at least one address for a block rule; to close the port to everyone, delete the rule.');
        }

        return $out;
    }

    public static function newId(): string
    {
        return 'r-'.Str::lower(Str::random(10));
    }

    public static function message(AgentException $e): string
    {
        return match (true) {
            $e instanceof AgentUnavailableException => __('The server agent cannot be reached.'),
            str_contains($e->reason, 'your own connection to the panel') => __('These rules would cut your current connection to the panel; nothing was changed.'),
            default => __('The firewall setting could not be applied: :reason', ['reason' => $e->reason]),
        };
    }
}
