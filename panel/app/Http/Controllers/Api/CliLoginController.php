<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Cli\CliLogins;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * 命令行通过浏览器登录的服务端部分（见 CliLogins）：无需密钥，
 * 只需要登录的 secret。
 */
class CliLoginController extends Controller
{
    /**
     * POST /api/v1/cli/login {client}：新建一次登录，返回其代码
     * 以及用于批准它的页面。
     */
    public function start(Request $request, CliLogins $logins): JsonResponse
    {
        $data = $request->validate(['client' => ['nullable', 'string', 'max:120']]);
        [$login, $device] = $logins->start((string) ($data['client'] ?? ''), $request->ip());

        return response()->json([
            'code' => $login->code,
            'device' => $device,
            'url' => route('cli.approve', ['code' => $login->code]),
            'interval' => CliLogins::INTERVAL,
            'expires_in' => CliLogins::MINUTES * 60,
        ], 201);
    }

    /**
     * POST /api/v1/cli/login/token {device}：等待时返回 202，批准后
     * 返回 200 及密钥，拒绝返回 403，过期返回 410。
     */
    public function collect(Request $request, CliLogins $logins): JsonResponse
    {
        $data = $request->validate(['device' => ['required', 'string', 'max:100']]);
        $result = $logins->collect($data['device']);

        return match ($result['status'] ?? null) {
            'approved' => response()->json(['status' => 'approved', 'key' => $result['key'], 'name' => $result['user']->name, 'email' => $result['user']->email]),
            'pending' => response()->json(['status' => 'pending', 'message' => __('Waiting for the approval in the browser.')], 202),
            'denied' => response()->json(['status' => 'denied', 'message' => __('The sign-in was refused in the browser.')], 403),
            default => response()->json(['status' => 'expired', 'message' => __('This sign-in has expired; start again with cpx login.')], 410),
        };
    }
}
