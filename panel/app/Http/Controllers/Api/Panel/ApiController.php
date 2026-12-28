<?php

namespace App\Http\Controllers\Api\Panel;

use App\Http\Middleware\AuthenticateApiKey;
use App\Models\Site;
use App\Models\User;
use App\Services\Audit\AuditLog;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * 由面板 API 各控制器共用：每次变更都以 "API: <key name>" 写入
 * 活动日志，且用户可见的内容与面板中一致（Site::visibleTo 及其相关方法）。
 */
abstract class ApiController
{
    protected function audit(Request $request, string $section, string $message, ?string $url = null): void
    {
        $key = AuthenticateApiKey::key($request);
        AuditLog::record($message, $request->user(), 'api', [
            'actor' => 'API: '.$key->name.' ('.$request->user()->name.')',
            'section' => $section,
            'url' => $url,
        ]);
    }

    protected function refuse(string $message, int $status = 422): JsonResponse
    {
        return response()->json(['message' => $message], $status);
    }

    /**
     * 以 404 和 $message 终止请求。
     */
    protected function missing(string $message): never
    {
        throw new HttpResponseException($this->refuse($message, 404));
    }

    protected function user(Request $request): User
    {
        return $request->user();
    }

    /**
     * 名为 $domain 的站点，前提是调用者可见。
     */
    protected function findSite(Request $request, string $domain, array $with = []): Site
    {
        return Site::visibleTo($this->user($request))->with(['systemUser.customer.package', 'certificate', ...$with])
            ->where('domain', mb_strtolower(rtrim($domain, '.')))->first()
            ?? $this->missing(__('There is no site :domain.', ['domain' => $domain]));
    }
}
