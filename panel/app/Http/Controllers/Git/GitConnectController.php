<?php

namespace App\Http\Controllers\Git;

use App\Http\Controllers\Controller;
use App\Services\Audit\AuditLog;
use App\Services\Git\GitAccounts;
use App\Services\Git\GitProviderException;
use App\Services\Git\GitProviders;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * 通过 OAuth 连接 GitHub、GitLab 或 Bitbucket 账户：“连接”会把用户
 * 送到托管方，托管方再带着 code 把他们送回回调。state 将响应与浏览器
 * 及发起请求的用户绑定；整个流程始终运行在托管方登记的 panel 地址上，
 * 因此用户返回时会话仍然存在。
 */
class GitConnectController extends Controller
{
    private const SESSION = 'git_oauth';

    public function redirect(Request $request, string $provider, GitProviders $providers): RedirectResponse
    {
        $host = $providers->get($provider);
        $back = $this->returnPath($request->query('return'));
        if ($request->user()->isReadOnly()) {
            return redirect($back)->with('toast', __('Read-only accounts cannot connect a Git account.'));
        }
        if ($host === null) {
            return redirect($back)->with('toast', __('The :provider connection is not turned on on this server.', ['provider' => GitProviders::LABELS[$provider]]));
        }
        $callback = $providers->callbackUrl($provider);
        $base = $this->origin($callback);
        if ($base !== $request->getSchemeAndHttpHost()) {
            // 在登记的地址上重新开始，这样回调所校验的会话正是
            // 发起时的那一个。
            return redirect()->away($base.$request->getRequestUri());
        }
        $state = Str::random(40);
        $request->session()->put(self::SESSION, ['state' => $state, 'provider' => $provider, 'return' => $back, 'user' => $request->user()->id, 'at' => now()->timestamp]);

        return redirect()->away($host->authorizeUrl($callback, $state));
    }

    public function callback(Request $request, string $provider, GitProviders $providers, GitAccounts $accounts): RedirectResponse
    {
        $flow = $request->session()->pull(self::SESSION);
        $back = $this->returnPath($flow['return'] ?? null);
        $state = $request->query('state');
        if (! is_array($flow) || ! is_string($state) || ! hash_equals((string) $flow['state'], $state) || $flow['provider'] !== $provider
            || $flow['user'] !== $request->user()->id || now()->timestamp - (int) $flow['at'] > 900) {
            return redirect($back)->with('toast', __('The connection request is invalid or has expired; try again.'));
        }
        $host = $providers->get($provider);
        $code = $request->query('code');
        if ($host === null || ! is_string($code) || $code === '') {
            return redirect($back)->with('toast', __(':provider did not grant access.', ['provider' => GitProviders::LABELS[$provider]]));
        }
        try {
            $account = $accounts->connect($request->user(), $host, $code);
        } catch (GitProviderException $e) {
            return redirect($back)->with('toast', $e->getMessage());
        }
        AuditLog::record(__('Connected the :provider account :name', ['provider' => $host->label(), 'name' => $account->username]), extra: ['section' => __('Account details')]);

        return redirect($back)->with('toast', __(':provider account connected: :name', ['provider' => $host->label(), 'name' => $account->username]));
    }

    /**
     * 面板内部的返回路径；其他任何路径都会跳转到账户的 Git 页面。
     */
    private function returnPath(mixed $path): string
    {
        return is_string($path) && preg_match('~^/(?![/\\\\])[^\s]*$~', $path) ? $path : route('account.git', absolute: false);
    }

    private function origin(string $url): string
    {
        $parts = parse_url($url);

        return $parts['scheme'].'://'.$parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : '');
    }
}
