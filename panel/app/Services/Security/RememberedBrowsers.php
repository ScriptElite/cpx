<?php

namespace App\Services\Security;

use App\Models\RememberedBrowser;
use App\Models\User;
use App\Services\Audit\AuditLog;
use App\Services\Settings\PanelSettings;
use App\Support\Locales;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * 登录页的“记住我”。勾选过的浏览器在会话结束后无需密码即可回到面板，
 * 天数为从该次登录起算的时长（设置 → 常规；默认 30 天，0 表示关闭）。
 * 使用不会延长这个期限。
 *
 * 每个浏览器单独一条记录，因此可以只忘记其中一个（账户安全 → 打开的会话）；
 * 到期时间由服务器自己判断，而不依赖浏览器删除 cookie。cookie 中保存记录的
 * id 和一个密钥，记录中保存该密钥的哈希。
 *
 * 它取代了 Laravel 自带的 remember cookie：后者有效期为 400 天，整个账户
 * 共用一个令牌，且无法单独结束某个浏览器。
 */
class RememberedBrowsers
{
    public const COOKIE = 'cpx_remember';

    /** 会话中保存浏览器记录 id 的位置。 */
    public const SESSION_KEY = 'auth.remembered';

    /**
     * 浏览器被记住的天数；0 表示已关闭。
     */
    public function days(): int
    {
        return app(PanelSettings::class)->rememberDays();
    }

    /**
     * 记住刚刚登录的 $user 所用的浏览器。
     */
    public function remember(User $user, Request $request): void
    {
        $days = $this->days();
        if ($days < 1) {
            return;
        }
        // 同一个浏览器再次登录时，重新开始一条记录。
        $this->forgetCurrent($request);
        RememberedBrowser::where('expires_at', '<=', now())->delete();

        $secret = Str::random(64);
        $browser = RememberedBrowser::create([
            'user_id' => $user->id,
            'token_hash' => hash('sha256', $secret),
            'password_hash' => self::fingerprint($user),
            'ip_address' => $request->ip(),
            'user_agent' => Str::limit((string) $request->userAgent(), 500, ''),
            'last_used_at' => now(),
            'expires_at' => now()->addDays($days),
        ]);
        $request->session()->put(self::SESSION_KEY, $browser->id);
        Cookie::queue(Cookie::make(self::COOKIE, $browser->id.'|'.$secret, $days * 1440));
    }

    /**
     * 当 cookie 仍然代表一个被记住的浏览器时，让会话已结束的浏览器重新登录。
     * 不再有效的 cookie 会被删除。不再要求两步验证码：记住浏览器时已经验证过。
     */
    public function signIn(Request $request): ?User
    {
        $cookie = $request->cookie(self::COOKIE);
        if (! is_string($cookie) || $cookie === '') {
            return null;
        }
        $browser = $this->fromCookie($cookie);
        $user = $browser?->user;
        if ($browser === null || $user === null || ! $this->stillGood($browser, $user)) {
            // 错误的密钥找不到记录，因此猜错也不会让真实浏览器被忘记。
            $browser?->delete();
            Cookie::queue(Cookie::forget(self::COOKIE));

            return null;
        }

        Auth::guard('web')->login($user);
        $request->session()->put(self::SESSION_KEY, $browser->id);
        $browser->forceFill(['last_used_at' => now(), 'ip_address' => $request->ip(), 'user_agent' => Str::limit((string) $request->userAgent(), 500, '')])->save();
        $user->forceFill(['last_login_at' => now(), 'last_login_ip' => $request->ip()])->saveQuietly();
        Locales::apply(Locales::forUser($user));
        AuditLog::record(__('Signed in again from a remembered browser.'), $user);

        return $user;
    }

    /**
     * 当前会话所属的浏览器记录。
     */
    public function currentId(): ?int
    {
        $id = session(self::SESSION_KEY);

        return is_numeric($id) ? (int) $id : null;
    }

    /**
     * 忘记发出本次请求的浏览器（退出登录时）。
     */
    public function forgetCurrent(Request $request): void
    {
        $ids = [];
        if ($request->hasSession() && is_numeric($id = $request->session()->pull(self::SESSION_KEY))) {
            $ids[] = (int) $id;
        }
        $cookie = $request->cookie(self::COOKIE);
        if (is_string($cookie) && $cookie !== '') {
            $ids[] = $this->fromCookie($cookie)?->id;
            Cookie::queue(Cookie::forget(self::COOKIE));
        }
        if ($ids = array_filter($ids)) {
            RememberedBrowser::whereIn('id', $ids)->delete();
        }
    }

    /**
     * 忘记该账户的某个浏览器。
     */
    public function forget(User $user, ?int $id): void
    {
        if ($id !== null) {
            RememberedBrowser::where('user_id', $user->id)->where('id', $id)->delete();
        }
    }

    /**
     * 忘记该账户除 $keep 之外的所有浏览器。
     */
    public function forgetOthers(User $user, ?int $keep): void
    {
        RememberedBrowser::where('user_id', $user->id)->when($keep, fn ($q) => $q->where('id', '!=', $keep))->delete();
    }

    /**
     * 账户自己修改密码时，保留正在使用的浏览器；新密码会结束其他所有浏览器。
     */
    public function keepThroughPasswordChange(User $user): void
    {
        $this->forgetOthers($user, $keep = $this->currentId());
        if ($keep !== null) {
            RememberedBrowser::where('user_id', $user->id)->where('id', $keep)->update(['password_hash' => self::fingerprint($user)]);
        }
    }

    /**
     * 设置发生变化：任何浏览器都不再保留超过从登录起算的 $days 天，
     * 0 表示全部忘记；更长的时间只对之后的登录生效。
     */
    public function limitTo(int $days): void
    {
        if ($days < 1) {
            RememberedBrowser::query()->delete();

            return;
        }
        RememberedBrowser::query()->update(['expires_at' => DB::raw("LEAST(expires_at, created_at + interval '1 day' * ".$days.')')]);
        RememberedBrowser::where('expires_at', '<=', now())->delete();
    }

    private function fromCookie(string $cookie): ?RememberedBrowser
    {
        [$id, $secret] = array_pad(explode('|', $cookie, 2), 2, '');
        if (! ctype_digit($id) || strlen($id) > 18 || $secret === '') {
            return null;
        }
        $browser = RememberedBrowser::find((int) $id);

        return $browser !== null && hash_equals($browser->token_hash, hash('sha256', $secret)) ? $browser : null;
    }

    /**
     * 密码登录所遵循的规则，以及日期。
     */
    private function stillGood(RememberedBrowser $browser, User $user): bool
    {
        return $this->days() > 0
            && $browser->expires_at->isFuture()
            && $user->removed_at === null
            && hash_equals($browser->password_hash, self::fingerprint($user))
            && ($user->customer_id === null || ($user->customer !== null && ! $user->customer->isSuspended()));
    }

    private static function fingerprint(User $user): string
    {
        return hash_hmac('sha256', (string) $user->password, (string) config('app.key'));
    }
}
