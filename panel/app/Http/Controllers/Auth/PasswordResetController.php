<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Services\Security\LoginLog;
use App\Services\Security\PasswordReset;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rules\Password;
use Illuminate\View\View;

use function Illuminate\Support\defer;

/**
 * “忘记密码？”：通过电子邮件申请链接，并用该链接设置新密码。请求的
 * 响应绝不会透露该地址是否有账户。设置新密码不会让用户直接登录：
 * 仍需凭新密码（含两步验证码）登录。
 */
class PasswordResetController extends Controller
{
    public function create(PasswordReset $resets): View
    {
        return view('auth.forgot-password', ['mailProblem' => $resets->mailProblem() !== null, 'minutes' => PasswordReset::MINUTES]);
    }

    public function store(Request $request, PasswordReset $resets): RedirectResponse
    {
        $email = $request->validate(['email' => ['required', 'string', 'email', 'max:255']], [], ['email' => 'email'])['email'];
        if ($resets->mailProblem() !== null) {
            return back()->withInput();
        }
        // 在响应之后执行，这样已知地址不会响应得更慢。
        $ip = $request->ip();
        defer(fn () => $resets->request($email, $ip));

        return back()->with('status', __('If this address has an account, we have sent it a password reset link. Check your inbox and spam folder; the link works for :minutes minutes.', ['minutes' => PasswordReset::MINUTES]));
    }

    public function edit(Request $request, PasswordReset $resets, string $token): View
    {
        $user = $resets->account((string) $request->query('email', ''));

        return view('auth.reset-password', [
            'token' => $token,
            'email' => (string) $request->query('email', ''),
            'valid' => $resets->valid($user, $token),
            'minLength' => $user !== null ? $resets->minLength($user) : 10,
        ]);
    }

    public function update(Request $request, PasswordReset $resets): RedirectResponse
    {
        $request->validate(['token' => ['required', 'string', 'max:100'], 'email' => ['required', 'string', 'email', 'max:255']]);
        $user = $resets->account((string) $request->input('email'));
        if (! $resets->valid($user, (string) $request->input('token'))) {
            LoginLog::failed($request->ip(), (string) $request->input('email'), 'reset link');

            return redirect()->route('password.request')->withErrors(['email' => __('This reset link is not valid or has expired. Ask for a new one.')]);
        }
        $data = $request->validate([
            'password' => ['required', 'confirmed', Password::min($resets->minLength($user))],
        ], [], ['password' => 'password']);
        $resets->reset($user, $data['password'], $request->ip());

        return redirect()->route('login')
            ->withInput(['email' => $user->email])
            ->with('status', __('Your password was changed. Sign in with your new password.'));
    }
}
