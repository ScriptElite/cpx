<?php

namespace App\Services\Mail;

/**
 * 邮箱密码：面板为其计算 Dovecot 所需的哈希，因此 agent 和
 * 数据库都不保存密码。
 */
class MailPassword
{
    public const MIN_LENGTH = 8;

    private const SALT = './0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz';

    /**
     * Dovecot 的 SHA512-CRYPT 哈希：{SHA512-CRYPT}$6$<salt>$<hash>。
     */
    public static function hash(string $password): string
    {
        $salt = '';
        for ($i = 0; $i < 16; $i++) {
            $salt .= self::SALT[random_int(0, strlen(self::SALT) - 1)];
        }

        return '{SHA512-CRYPT}'.crypt($password, '$6$'.$salt.'$');
    }

    public static function verify(string $password, string $hash): bool
    {
        $crypt = substr($hash, strlen('{SHA512-CRYPT}'));

        return str_starts_with($hash, '{SHA512-CRYPT}') && hash_equals($crypt, crypt($password, $crypt));
    }

    /**
     * 易于读出和输入的密码：三组各四个字母和数字，
     * 不含形近字符（0/O、1/l/I）。
     */
    public static function generate(): string
    {
        $chars = 'abcdefghjkmnpqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        do {
            $groups = [];
            for ($g = 0; $g < 3; $g++) {
                $part = '';
                for ($i = 0; $i < 4; $i++) {
                    $part .= $chars[random_int(0, strlen($chars) - 1)];
                }
                $groups[] = $part;
            }
            $password = implode('-', $groups);
        } while (self::weakness($password) !== null);

        return $password;
    }

    /**
     * 密码过于简单的原因，合格时为 null。
     */
    public static function weakness(string $password, string $address = ''): ?string
    {
        if (mb_strlen($password) < self::MIN_LENGTH) {
            return __('The password must be at least :min_length characters.', ['min_length' => self::MIN_LENGTH]);
        }
        if (! preg_match('/\pL/u', $password) || ! preg_match('/\d/', $password)) {
            return __('The password must contain both letters and digits.');
        }
        $local = strstr($address, '@', true) ?: $address;
        if ($local !== '' && mb_strlen($local) >= 3 && str_contains(mb_strtolower($password), mb_strtolower($local))) {
            return __('The password must not contain the email address.');
        }

        return null;
    }
}
