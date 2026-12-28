<?php

namespace App\Http\Controllers\Backups;

use App\Http\Controllers\Controller;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Services\Backups\BackupImports;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * 接收从备份页面分块上传的归档（请求体），并把每一块交给 agent，
 * 由其追加到上传中。所有块到齐后，页面会导入该上传。仅限管理员。
 */
class BackupUploadController extends Controller
{
    public function __invoke(Request $request, string $upload, AgentClient $agent): JsonResponse
    {
        $offset = (int) $request->query('offset', 0);
        $data = $request->getContent();
        if ($offset < 0 || strlen($data) > BackupImports::UPLOAD_CHUNK) {
            return response()->json(['error' => __('The chunk is too large.')], 422);
        }
        try {
            $result = $agent->call('backup.upload.write', ['upload' => $upload, 'offset' => $offset, 'data' => base64_encode($data)], 120);
        } catch (AgentException $e) {
            return response()->json(['error' => $e->reason ?: __('The server agent cannot be reached.')], 422);
        }

        return response()->json(['size' => (int) ($result['size'] ?? $offset + strlen($data))]);
    }
}
