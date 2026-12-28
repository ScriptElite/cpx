<?php

namespace App\Support;

/**
 * 与 cpx-agent 共享的 DNS 记录规则（agent/internal/dns/records.go）。
 * 最终以 agent 的判断为准；这里的规则为表单提供更早、更友好的错误提示，
 * 并按 agent 期望的形式保存记录。
 */
class DnsRecords
{
    public const TYPES = ['A', 'AAAA', 'CNAME', 'MX', 'TXT', 'NS', 'SRV', 'CAA'];

    /** 优先级单独存放在独立列中的类型。 */
    public const WITH_PRIORITY = ['MX', 'SRV'];

    public const MIN_TTL = 60;

    public const MAX_TTL = 604800;

    /** 表单中提供的 TTL 选项，单位为秒。 */
    public const TTLS = [300 => '5 minutes', 3600 => '1 hour', 14400 => '4 hours', 86400 => '1 day'];

    private const LABEL = '/^[a-z0-9_]([a-z0-9_-]{0,61}[a-z0-9_])?$/';

    /**
     * 各类型的值字段使用的可读标签和示例。
     *
     * @return array{0: string, 1: string}
     */
    public static function valueField(string $type): array
    {
        return match ($type) {
            'A' => [__('IPv4 address'), '203.0.113.21'],
            'AAAA' => [__('IPv6 address'), '2001:db8:4:2a::21'],
            'CNAME' => [__('Target domain'), 'example.com.'],
            'MX' => [__('Mail server'), 'mail.example.com.'],
            'TXT' => [__('Value'), 'v=spf1 a mx ~all'],
            'NS' => [__('Name server'), 'ns1.example.com.'],
            'SRV' => [__('Weight, port and target'), '5 5060 sip.example.com.'],
            'CAA' => [__('Value'), '0 issue "letsencrypt.org"'],
            default => [__('Value'), ''],
        };
    }

    public static function ttlLabel(int $ttl): string
    {
        return match (true) {
            isset(self::TTLS[$ttl]) => self::TTLS[$ttl],
            $ttl % 86400 === 0 => __(':ttl day|:ttl days', ['ttl' => ($ttl / 86400)]),
            $ttl % 3600 === 0 => __(':ttl hour|:ttl hours', ['ttl' => ($ttl / 3600)]),
            $ttl % 60 === 0 => __(':ttl minute|:ttl minutes', ['ttl' => ($ttl / 60)]),
            default => __(':seconds s', ['seconds' => $ttl]),
        };
    }

    /**
     * 将用户输入的主机名（""、"@"、"www"、"www.example.com."）转换为
     * 保存用的相对名称；若无效则返回 null。
     */
    public static function normalizeName(string $name, string $zone): ?string
    {
        $name = rtrim(mb_strtolower(trim($name)), '.');
        if ($name === '' || $name === '@' || $name === $zone) {
            return '@';
        }
        if (str_ends_with($name, '.'.$zone)) {
            $name = substr($name, 0, -strlen('.'.$zone));
        }
        $labels = explode('.', $name);
        foreach ($labels as $i => $label) {
            if ($label === '*' && $i === 0) {
                continue;
            }
            if (! preg_match(self::LABEL, $label)) {
                return null;
            }
        }

        return strlen($name.'.'.$zone) <= 253 ? $name : null;
    }

    /**
     * 相对名称的绝对显示形式。
     */
    public static function fqdn(string $name, string $zone): string
    {
        return $name === '@' ? $zone : $name.'.'.$zone;
    }

    /**
     * 校验值，返回 [保存的内容, 错误消息]。主机名会被补全为绝对名称；
     * 裸标签（“mail”）会被视为相对于所在区域。
     *
     * @return array{0: ?string, 1: ?string}
     */
    public static function normalizeContent(string $type, string $value, string $zone): array
    {
        $value = trim($value);
        if ($value === '') {
            return [null, __('Enter a value.')];
        }

        switch ($type) {
            case 'A':
                return filter_var($value, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)
                    ? [$value, null]
                    : [null, __('Enter a valid IPv4 address, for example 203.0.113.21.')];
            case 'AAAA':
                $packed = filter_var($value, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) ? inet_pton($value) : false;

                return $packed !== false && ! str_starts_with($packed, str_repeat("\0", 10)."\xff\xff")
                    ? [inet_ntop($packed), null]
                    : [null, __('Enter a valid IPv6 address, for example 2001:db8:4:2a::21.')];
            case 'CNAME':
            case 'NS':
            case 'MX':
                $host = self::hostname($value, $zone);

                return $host !== null || ($type === 'MX' && $value === '.')
                    ? [$host ?? '.', null]
                    : [null, __('Enter a valid domain, for example :type', ['type' => self::valueField($type)[1]])];
            case 'SRV':
                $parts = preg_split('/\s+/', $value);
                if (count($parts) !== 3 || ! self::isUint16($parts[0]) || ! self::isUint16($parts[1])) {
                    return [null, __('Write the weight, port and target separated by spaces, for example 5 5060 sip.example.com.')];
                }
                $host = $parts[2] === '.' ? '.' : self::hostname($parts[2], $zone);

                return $host === null
                    ? [null, __('The target must be a valid domain.')]
                    : [(int) $parts[0].' '.(int) $parts[1].' '.$host, null];
            case 'TXT':
                return strlen($value) <= 4000
                    ? [$value, null]
                    : [null, __('A TXT value can be 4000 characters at most.')];
            case 'CAA':
                if (! preg_match('/^(\d{1,3})\s+(issue|issuewild|iodef)\s+"?([\x21\x23-\x5b\x5d-\x7e]+)"?$/i', $value, $m) || (int) $m[1] > 255) {
                    return [null, __('Write the flag, tag and value, for example 0 issue "letsencrypt.org".')];
                }

                return [(int) $m[1].' '.strtolower($m[2]).' "'.$m[3].'"', null];
        }

        return [null, __('Unsupported record type.')];
    }

    public static function isValidPriority(mixed $priority): bool
    {
        return is_numeric($priority) && self::isUint16((string) $priority);
    }

    /**
     * 带末尾点的绝对主机名，或 null。
     */
    public static function hostname(string $host, string $zone): ?string
    {
        $host = rtrim(mb_strtolower(trim($host)), '.');
        if ($host !== '' && ! str_contains($host, '.')) {
            $host .= '.'.$zone;
        }
        $host = Hostnames::normalize($host);
        if ($host === '' || strlen($host) > 253) {
            return null;
        }
        foreach (explode('.', $host) as $label) {
            if (! preg_match(self::LABEL, $label)) {
                return null;
            }
        }

        return $host.'.';
    }

    private static function isUint16(string $v): bool
    {
        return ctype_digit($v) && (int) $v <= 65535;
    }
}
