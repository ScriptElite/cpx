<?php

namespace App\Support;

/**
 * 与 cpx-agent 共享的主机名和账户名规则
 * （agent/internal/site/validate.go）。最终以 agent 的判断为准；
 * 这里的规则只是为表单提供更早、更友好的错误提示。
 */
class Hostnames
{
    public const SYSTEM_USER_PATTERN = '/^[a-z][a-z0-9_-]{0,31}$/';

    /** agent 拒绝使用的账户名。 */
    public const RESERVED_USERS = [
        'root', 'daemon', 'bin', 'sys', 'sync', 'games', 'man', 'lp', 'mail', 'news', 'uucp', 'proxy',
        'www-data', 'backup', 'list', 'irc', 'gnats', 'nobody', 'syslog', 'ubuntu', 'admin',
        'administrator', 'nginx', 'apache', 'httpd', 'postgres', 'mysql', 'redis', 'cpx',
        'cpx-agent', 'ftp', 'sshd', 'dovecot', 'postfix', 'pdns', 'named', 'bind', 'clamav',
    ];

    /**
     * 将国际化域名（café.example.com）转为小写、去除首尾空白，并转换成
     * ASCII 形式（xn--caf-dma.example.com）。无法转换时返回小写后的输入，
     * 以便校验环节报告错误。
     */
    public static function normalize(string $domain): string
    {
        $domain = mb_strtolower(trim($domain));
        $domain = preg_replace('#^https?://#', '', $domain);
        $domain = rtrim((string) $domain, './');

        if (preg_match('/[^\x20-\x7e]/', $domain) && function_exists('idn_to_ascii')) {
            $ascii = idn_to_ascii($domain, IDNA_NONTRANSITIONAL_TO_ASCII, INTL_IDNA_VARIANT_UTS46);
            if ($ascii !== false) {
                return $ascii;
            }
        }

        return $domain;
    }

    public static function isValidDomain(string $domain): bool
    {
        if ($domain === '' || strlen($domain) > 253) {
            return false;
        }
        $labels = explode('.', $domain);
        if (count($labels) < 2) {
            return false;
        }
        foreach ($labels as $label) {
            if (! preg_match('/^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?$/', $label)) {
                return false;
            }
        }

        return (bool) preg_match('/^([a-z]{2,63}|xn--[a-z0-9-]{1,59})$/', end($labels));
    }

    /**
     * 根据域名建议账户名：例如 “www.coffee-shop.example.com”
     * 会变成 “coffeeshop”。
     */
    public static function suggestUser(string $domain): string
    {
        $first = explode('.', preg_replace('/^www\./', '', $domain))[0] ?? '';
        $name = substr((string) preg_replace('/[^a-z0-9]/', '', $first), 0, 16);
        if ($name === '' || ! ctype_alpha($name[0])) {
            $name = 'site'.$name;
        }
        if (in_array($name, self::RESERVED_USERS, true)) {
            $name .= 'site';
        }

        return substr($name, 0, 32);
    }
}
