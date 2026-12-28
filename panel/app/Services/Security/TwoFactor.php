<?php

namespace App\Services\Security;

use App\Models\Setting;
use App\Models\User;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use PragmaRX\Google2FA\Google2FA;

/**
 * 使用身份验证器应用的两步登录（TOTP：Google Authenticator、Microsoft Authenticator、
 * 1Password、Bitwarden 等）。对每个账户都是可选的；管理员可以要求管理员
 * 或所有人启用。十个一次性恢复码用于手机丢失时使用。
 */
class TwoFactor
{
    public const REQUIRE = [
        'none' => 'Not required',
        'admins' => 'Required for administrators',
        'all' => 'Required for everyone',
    ];

    private const KEY = 'security.require_2fa';

    public function __construct(private readonly Google2FA $google) {}

    public function required(): string
    {
        $value = (string) Setting::get(self::KEY, 'none');

        return array_key_exists($value, self::REQUIRE) ? $value : 'none';
    }

    public function setRequired(string $value): void
    {
        Setting::put(self::KEY, $value);
    }

    /**
     * 账户在使用面板前是否必须先设置两步登录。
     */
    public function mustSetUp(User $user): bool
    {
        return ! $user->hasTwoFactor() && $this->isRequiredFor($user);
    }

    /**
     * 账户是否不允许不使用两步登录。
     */
    public function isRequiredFor(User $user): bool
    {
        return match ($this->required()) {
            'all' => true,
            'admins' => (bool) $user->is_admin,
            default => false,
        };
    }

    public function newSecret(): string
    {
        return $this->google->generateSecretKey(32);
    }

    /**
     * 身份验证器应用扫描的二维码，以内联 SVG 表示。
     */
    public function qrSvg(User $user, string $secret): string
    {
        $url = $this->google->getQRCodeUrl('Cpx ('.parse_url((string) config('app.url'), PHP_URL_HOST).')', $user->email, $secret);
        $svg = (new Writer(new ImageRenderer(new RendererStyle(184, 0), new SvgImageBackEnd)))->writeString($url);

        return trim(preg_replace('/^<\?xml[^>]*>\s*/', '', $svg));
    }

    /**
     * 校验六位验证码；一个验证码只能使用一次。
     */
    public function checkCode(string $secret, string $code, int $userId): bool
    {
        $code = preg_replace('/\s+/', '', $code);
        if (! preg_match('/^\d{6}$/', $code)) {
            return false;
        }
        $key = '2fa.last.'.$userId;
        $at = $this->google->verifyKeyNewer($secret, $code, Cache::get($key), 1);
        if ($at === false) {
            return false;
        }
        Cache::put($key, $at === true ? $this->google->getTimestamp() : $at, 300);

        return true;
    }

    /**
     * 当应用生成的第一个验证码匹配时开启两步登录。返回仅展示一次的恢复码，
     * 验证码错误时返回 null。
     *
     * @return list<string>|null
     */
    public function enable(User $user, string $secret, string $code): ?array
    {
        if (! $this->checkCode($secret, $code, $user->id)) {
            return null;
        }
        $codes = self::recoveryCodes();
        $user->forceFill([
            'two_factor_secret' => $secret,
            'two_factor_recovery_codes' => array_map(fn ($c) => hash('sha256', $c), $codes),
            'two_factor_confirmed_at' => now(),
        ])->save();

        return $codes;
    }

    /**
     * 生成新的恢复码；旧的随即失效。
     *
     * @return list<string>
     */
    public function regenerate(User $user): array
    {
        $codes = self::recoveryCodes();
        $user->forceFill(['two_factor_recovery_codes' => array_map(fn ($c) => hash('sha256', $c), $codes)])->save();

        return $codes;
    }

    public function disable(User $user): void
    {
        $user->forceFill(['two_factor_secret' => null, 'two_factor_recovery_codes' => null, 'two_factor_confirmed_at' => null])->save();
    }

    /**
     * 校验来自应用的验证码或恢复码（恢复码会被用掉）。
     */
    public function verify(User $user, string $code): bool
    {
        if (! $user->hasTwoFactor()) {
            return false;
        }
        if ($this->checkCode($user->two_factor_secret, $code, $user->id)) {
            return true;
        }
        $hash = hash('sha256', Str::upper(preg_replace('/[\s-]+/', '', $code)));
        $codes = $user->two_factor_recovery_codes ?? [];
        if (in_array($hash, $codes, true)) {
            $user->forceFill(['two_factor_recovery_codes' => array_values(array_diff($codes, [$hash]))])->save();

            return true;
        }

        return false;
    }

    public function recoveryCodesLeft(User $user): int
    {
        return count($user->two_factor_recovery_codes ?? []);
    }

    /**
     * 十个形如 7KQ4-M2XD 的恢复码。
     *
     * @return list<string>
     */
    private static function recoveryCodes(): array
    {
        $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        $codes = [];
        for ($i = 0; $i < 10; $i++) {
            $c = '';
            for ($j = 0; $j < 8; $j++) {
                $c .= $alphabet[random_int(0, strlen($alphabet) - 1)];
            }
            $codes[] = $c;
        }

        return $codes;
    }

    /**
     * 恢复码的展示形式：7KQ4-M2XD。
     */
    public static function format(string $code): string
    {
        return substr($code, 0, 4).'-'.substr($code, 4);
    }
}
