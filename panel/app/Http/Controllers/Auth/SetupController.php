<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Services\Settings\PanelSettings;
use App\Services\Setup\FirstRun;
use App\Support\Locales;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\View\View;

/**
 * install.sh 打印的安装链接：首位管理员设置姓名、电子邮箱和密码，
 * 随后登录并进入安装向导。已使用或已过期的链接会说明如何获取新的
 * 链接。
 */
class SetupController extends Controller
{
    public function show(FirstRun $firstRun, string $token): View|Response
    {
        if (! $firstRun->validToken($token)) {
            return response()->view('auth.setup-link', ['used' => ! $firstRun->needsAdministrator()], 410);
        }

        return view('auth.setup', ['token' => $token]);
    }

    public function store(Request $request, FirstRun $firstRun, PanelSettings $settings, string $token): RedirectResponse|Response
    {
        if (! $firstRun->validToken($token)) {
            return response()->view('auth.setup-link', ['used' => ! $firstRun->needsAdministrator()], 410);
        }
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'email' => ['required', 'string', 'email:rfc', 'max:255'],
            'password' => ['required', 'confirmed', Password::min(12)],
            'locale' => ['required', Rule::in(array_keys(Locales::all()))],
        ], [], ['name' => __('full name'), 'email' => 'email', 'password' => 'password', 'locale' => __('language')]);

        $user = $firstRun->createAdministrator($data['name'], $data['email'], $data['password'], null);
        // 首位管理员选择的语言会成为服务器语言。
        $settings->setLocale($data['locale']);
        $firstRun->start();
        Auth::login($user);
        $request->session()->regenerate();
        $user->forceFill(['last_login_at' => now()])->save();

        return redirect()->route('setup');
    }
}
