<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Security\LoginLog;
use App\Services\Security\RememberedBrowsers;
use App\Services\Security\TwoFactor;
use App\Services\Setup\FirstRun;
use App\Support\Impersonation;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * 登录：邮箱和密码，然后对启用了两步登录的账户校验身份验证器应用
 * 的验证码。失败次数按账户和按地址分别限制，并记录供 Fail2ban 使用。
 * 勾选“记住我”后，整个登录流程完成时会记住该浏览器（RememberedBrowsers）。
 */
class LoginController extends Controller
{
    /** 一个地址在十分钟内允许的登录失败次数（跨所有账户）。 */
    private const PER_IP = 30;

    /** 密码通过后，第二步最长可等待的时间。 */
    private const CHALLENGE_MINUTES = 10;

    public function create(FirstRun $firstRun, RememberedBrowsers $browsers): View
    {
        return view('auth.login', ['needsSetup' => $firstRun->needsAdministrator(), 'rememberDays' => $browsers->days()]);
    }

    public function store(Request $request, RememberedBrowsers $browsers): RedirectResponse
    {
        $credentials = $request->validate([
            'email' => ['required', 'string', 'email'],
            'password' => ['required', 'string'],
        ], [], ['email' => 'email', 'password' => 'password']);

        $key = Str::transliterate(Str::lower($credentials['email']).'|'.$request->ip());
        $ipKey = 'login-ip|'.$request->ip();
        if (RateLimiter::tooManyAttempts($key, 5) || RateLimiter::tooManyAttempts($ipKey, self::PER_IP)) {
            $wait = max(RateLimiter::availableIn($key), RateLimiter::tooManyAttempts($ipKey, self::PER_IP) ? RateLimiter::availableIn($ipKey) : 0);

            throw ValidationException::withMessages([
                'email' => __('Too many attempts. Try again in :wait seconds.', ['wait' => $wait]),
            ]);
        }

        $provider = Auth::guard('web')->getProvider();
        $user = $provider->retrieveByCredentials($credentials);
        if (! $user instanceof User || $user->removed_at !== null || ! $provider->validateCredentials($user, $credentials)) {
            RateLimiter::hit($key, 60);
            RateLimiter::hit($ipKey, 600);
            LoginLog::failed($request->ip(), $credentials['email']);

            throw ValidationException::withMessages([
                'email' => __('Wrong email or password.'),
            ]);
        }
        $provider->rehashPasswordIfRequired($user, $credentials);

        RateLimiter::clear($key);
        if ($user->customer_id !== null && ($user->customer === null || $user->customer->isSuspended())) {
            throw ValidationException::withMessages(['email' => __(Impersonation::SUSPENDED)]);
        }
        $request->session()->regenerate();
        if ($user->hasTwoFactor()) {
            $request->session()->put('login.two_factor', [
                'id' => $user->id,
                'remember' => $request->boolean('remember'),
                'until' => now()->addMinutes(self::CHALLENGE_MINUTES)->getTimestamp(),
            ]);

            return redirect()->route('login.two-factor');
        }
        $this->signIn($user, $request, $request->boolean('remember'), $browsers);

        return $this->home($user);
    }

    /**
     * 第二步：身份验证器应用中的验证码，或恢复码。
     */
    public function challenge(Request $request): View|RedirectResponse
    {
        if ($this->pending($request) === null) {
            return redirect()->route('login');
        }

        return view('auth.two-factor');
    }

    public function verify(Request $request, TwoFactor $twoFactor, RememberedBrowsers $browsers): RedirectResponse
    {
        $user = $this->pending($request);
        if ($user === null) {
            return redirect()->route('login')->withErrors(['email' => __('The verification expired; sign in again.')]);
        }
        $request->validate(['code' => ['required', 'string', 'max:20']], [], ['code' => 'code']);
        $key = 'login-2fa|'.$user->id;
        if (RateLimiter::tooManyAttempts($key, 5)) {
            throw ValidationException::withMessages(['code' => __('Too many attempts. Try again in :key seconds.', ['key' => RateLimiter::availableIn($key)])]);
        }
        if (! $twoFactor->verify($user, (string) $request->input('code'))) {
            RateLimiter::hit($key, 300);
            RateLimiter::hit('login-ip|'.$request->ip(), 600);
            LoginLog::failed($request->ip(), $user->email, 'two-factor code');

            throw ValidationException::withMessages(['code' => __('The code is wrong or has expired.')]);
        }
        RateLimiter::clear($key);
        $remember = (bool) $request->session()->pull('login.two_factor')['remember'];
        $this->signIn($user, $request, $remember, $browsers);
        $request->session()->regenerate();

        return $this->home($user);
    }

    /**
     * 登录浏览器（会话会获得新 id），并在要求时记住它。
     * 从不使用 Laravel 自带的 remember cookie。
     */
    private function signIn(User $user, Request $request, bool $remember, RememberedBrowsers $browsers): void
    {
        Auth::guard('web')->login($user);
        if ($remember) {
            $browsers->remember($user, $request);
        }
    }

    /**
     * 登录后跳转的位置：原本要去的页面；否则在完整管理员首次登录新
     * 面板时跳转到安装向导；否则到概览页。
     */
    private function home(User $user): RedirectResponse
    {
        $firstRun = app(FirstRun::class);
        $going = (string) session('url.intended', '');
        if ($user->isFullAdmin() && ! $firstRun->started() && ($going === '' || $going === route('dashboard'))) {
            $firstRun->start();

            return redirect()->route('setup');
        }

        return redirect()->intended(route('dashboard'));
    }

    private function pending(Request $request): ?User
    {
        $pending = $request->session()->get('login.two_factor');
        if (! is_array($pending) || ($pending['until'] ?? 0) < now()->getTimestamp()) {
            return null;
        }
        $user = User::find($pending['id'] ?? 0);

        return $user?->hasTwoFactor() ? $user : null;
    }

    public function destroy(Request $request, RememberedBrowsers $browsers): RedirectResponse
    {
        // 退出登录会忘记当前浏览器；账户的其他浏览器保持原样
        // （账户安全页面负责结束那些）。
        $browsers->forgetCurrent($request);
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login');
    }
}
