<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Security\EmailChange;
use App\Support\Locales;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use RuntimeException;

/**
 * 发送到新登录地址的链接。打开后会显示一个按钮；只有按下按钮时地址
 * 才会变更，因此仅打开链接的邮件扫描器不会造成任何改动。无论是否
 * 已登录、在任何设备上都可用：链接本身就证明了邮箱所有权。
 */
class EmailChangeController extends Controller
{
    public function show(Request $request, EmailChange $changes, string $token): View
    {
        $user = $changes->account($token);
        $this->speak($request, $user);

        return view('auth.confirm-email', ['token' => $token, 'user' => $user, 'hours' => EmailChange::HOURS]);
    }

    public function store(Request $request, EmailChange $changes, string $token): RedirectResponse|View
    {
        $user = $changes->account($token);
        $this->speak($request, $user);
        if ($user === null) {
            return view('auth.confirm-email', ['token' => $token, 'user' => null, 'hours' => EmailChange::HOURS]);
        }
        try {
            $changes->confirm($user, $request->ip());
        } catch (RuntimeException $e) {
            return view('auth.confirm-email', ['token' => $token, 'user' => null, 'hours' => EmailChange::HOURS, 'error' => $e->getMessage()]);
        }
        $message = __('Your e-mail address is now :email.', ['email' => $user->email]);
        if ($request->user()?->is($user)) {
            return redirect()->route('account.profile')->with('toast', ['message' => $message]);
        }

        // 登录页面也以该用户的语言显示。
        $request->session()->put('locale', Locales::forUser($user));

        return redirect()->route('login')->withInput(['email' => $user->email])->with('status', $message.' '.__('Sign in with your new address.'));
    }

    /**
     * 未登录时，页面按链接所属账户的语言显示，除非在表单下方
     * 另行选择了语言。
     */
    private function speak(Request $request, ?User $user): void
    {
        if ($user !== null && $request->user() === null && ! Locales::supports($request->session()->get('locale'))) {
            Locales::apply(Locales::forUser($user));
        }
    }
}
