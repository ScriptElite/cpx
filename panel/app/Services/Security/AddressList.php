<?php

namespace App\Services\Security;

use App\Services\Monitor\IpBlocks;

/**
 * 粘贴的地址列表，用于批量封禁：每行一个，或以逗号、分号、空格或制表符
 * 分隔，与从邮件、电子表格和其他防火墙复制来的列表格式一致。
 * "#" 开始一段备注。
 */
class AddressList
{
    /** 地址或前缀的最长长度。 */
    private const LONGEST = 64;

    /**
     * 每个条目按输入顺序各出现一次。若条目是地址或前缀，则返回 agent 存储时
     * 的形式；否则携带其错误说明，措辞跟随条目（"… is not an IP address"）。
     *
     * @return list<array{text: string, address: ?string, error: ?string}>
     */
    public static function parse(string $text): array
    {
        $entries = [];
        $seen = [];
        foreach (preg_split('/\R/u', mb_scrub($text)) ?: [] as $line) {
            $line = explode('#', $line, 2)[0];
            // 从网页复制的列表会带有不换行空格和零宽空格。
            foreach (preg_split('/[\s,;\x{00A0}\x{200B}\x{FEFF}]+/u', $line, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $token) {
                $token = mb_substr($token, 0, self::LONGEST);
                $error = IpBlocks::flaw($token);
                $address = $error === null ? IpBlocks::normalize($token) : null;
                $key = $address ?? '!'.$token;
                if (isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;
                $entries[] = ['text' => $token, 'address' => $address, 'error' => $error];
            }
        }

        return $entries;
    }
}
