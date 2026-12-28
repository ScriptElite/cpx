<?php

namespace App\Support;

use App\Services\Stats\SiteStats;
use Collator;

/**
 * 封禁可指定的国家：采用 ISO 3166-1 的两位字母代码。
 * 构建国家表所用的注册表也使用同一套代码。
 */
class Countries
{
    /** @var list<string> */
    public const CODES = [
        'AD', 'AE', 'AF', 'AG', 'AI', 'AL', 'AM', 'AO', 'AQ', 'AR', 'AS', 'AT', 'AU', 'AW', 'AX', 'AZ',
        'BA', 'BB', 'BD', 'BE', 'BF', 'BG', 'BH', 'BI', 'BJ', 'BL', 'BM', 'BN', 'BO', 'BQ', 'BR', 'BS', 'BT', 'BV', 'BW', 'BY', 'BZ',
        'CA', 'CC', 'CD', 'CF', 'CG', 'CH', 'CI', 'CK', 'CL', 'CM', 'CN', 'CO', 'CR', 'CU', 'CV', 'CW', 'CX', 'CY', 'CZ',
        'DE', 'DJ', 'DK', 'DM', 'DO', 'DZ',
        'EC', 'EE', 'EG', 'EH', 'ER', 'ES', 'ET',
        'FI', 'FJ', 'FK', 'FM', 'FO', 'FR',
        'GA', 'GB', 'GD', 'GE', 'GF', 'GG', 'GH', 'GI', 'GL', 'GM', 'GN', 'GP', 'GQ', 'GR', 'GS', 'GT', 'GU', 'GW', 'GY',
        'HK', 'HM', 'HN', 'HR', 'HT', 'HU',
        'ID', 'IE', 'IL', 'IM', 'IN', 'IO', 'IQ', 'IR', 'IS', 'IT',
        'JE', 'JM', 'JO', 'JP',
        'KE', 'KG', 'KH', 'KI', 'KM', 'KN', 'KP', 'KR', 'KW', 'KY', 'KZ',
        'LA', 'LB', 'LC', 'LI', 'LK', 'LR', 'LS', 'LT', 'LU', 'LV', 'LY',
        'MA', 'MC', 'MD', 'ME', 'MF', 'MG', 'MH', 'MK', 'ML', 'MM', 'MN', 'MO', 'MP', 'MQ', 'MR', 'MS', 'MT', 'MU', 'MV', 'MW', 'MX', 'MY', 'MZ',
        'NA', 'NC', 'NE', 'NF', 'NG', 'NI', 'NL', 'NO', 'NP', 'NR', 'NU', 'NZ',
        'OM',
        'PA', 'PE', 'PF', 'PG', 'PH', 'PK', 'PL', 'PM', 'PN', 'PR', 'PS', 'PT', 'PW', 'PY',
        'QA',
        'RE', 'RO', 'RS', 'RU', 'RW',
        'SA', 'SB', 'SC', 'SD', 'SE', 'SG', 'SH', 'SI', 'SJ', 'SK', 'SL', 'SM', 'SN', 'SO', 'SR', 'SS', 'ST', 'SV', 'SX', 'SY', 'SZ',
        'TC', 'TD', 'TF', 'TG', 'TH', 'TJ', 'TK', 'TL', 'TM', 'TN', 'TO', 'TR', 'TT', 'TV', 'TW', 'TZ',
        'UA', 'UG', 'UM', 'US', 'UY', 'UZ',
        'VA', 'VC', 'VE', 'VG', 'VI', 'VN', 'VU',
        'WF', 'WS',
        'YE', 'YT',
        'ZA', 'ZM', 'ZW',
    ];

    public static function valid(string $code): bool
    {
        return in_array($code, self::CODES, true);
    }

    /**
     * RU 对应的“Russia”，按读者的语言显示。
     */
    public static function name(string $code): string
    {
        return SiteStats::country($code);
    }

    /**
     * 代码等于 $term 或名称包含 $term 的国家：先列代码精确匹配，再列名称
     * 以其开头的，最后列名称包含它的，各按读者语言的字母顺序排列。
     *
     * @return list<string>
     */
    public static function find(string $term): array
    {
        $term = self::fold($term);
        if ($term === '') {
            return [];
        }
        $exact = [];
        $starts = [];
        $holds = [];
        foreach (self::CODES as $code) {
            $name = self::name($code);
            $folded = self::fold($name);
            if (strtolower($code) === $term) {
                $exact[$code] = $name;
            } elseif (str_starts_with($folded, $term)) {
                $starts[$code] = $name;
            } elseif (str_contains($folded, $term)) {
                $holds[$code] = $name;
            }
        }

        return [...array_keys($exact), ...array_keys(self::sorted($starts)), ...array_keys(self::sorted($holds))];
    }

    /**
     * 按读者语言的字母顺序排列名称，保留原有键。
     *
     * @template K of array-key
     *
     * @param  array<K, string>  $names
     * @return array<K, string>
     */
    public static function sorted(array $names): array
    {
        if (class_exists(Collator::class) && ($collator = Collator::create(app()->getLocale())) !== null) {
            $collator->asort($names);
        } else {
            asort($names);
        }

        return $names;
    }

    /**
     * 搜索比较时使用的文本形式：转为小写，并将带点大写 I 的组合点与无点 i
     * 都折叠成普通 i，这样不带这些标记输入的搜索仍能找到对应名称。
     */
    public static function fold(string $text): string
    {
        return str_replace(["\u{0307}", "\u{0131}"], ['', 'i'], mb_strtolower(trim($text)));
    }
}
