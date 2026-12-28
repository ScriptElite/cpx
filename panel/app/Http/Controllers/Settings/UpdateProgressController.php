<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Models\PanelUpdate;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Services\Updates\Updates;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * 以 JSON 形式返回更新进度，供更新页面使用。面板因切换而处于维护
 * 状态时也会响应（见 bootstrap/app.php），并且其结构在各版本间保持
 * 一致：旧版本的页面会从新版本读取它。
 */
class UpdateProgressController extends Controller
{
    public function __invoke(Request $request, string $run, AgentClient $agent, Updates $updates): JsonResponse
    {
        $update = PanelUpdate::where('run', $run)->firstOrFail();
        $offset = max(0, (int) $request->query('offset', 0));
        $out = ['data' => '', 'offset' => $offset, 'more' => false, 'status' => $update->status, 'error' => $update->error, 'agent' => true];
        if (in_array($update->status, ['queued', 'backing_up'], true)) {
            return response()->json($out + ['done' => false]);
        }
        try {
            $chunk = $agent->call('update.run.read', ['run' => $run, 'offset' => $offset]);
        } catch (AgentException) {
            // 更新期间 agent 会重启。
            return response()->json(['agent' => false, 'done' => false] + $out);
        }
        $next = (int) ($chunk['offset'] ?? $offset);
        $more = $next < (int) ($chunk['size'] ?? 0);
        if (($chunk['done'] ?? false) && $update->isRunning()) {
            $updates->reconcile();
            $update->refresh();
        }

        return response()->json([
            'data' => (string) ($chunk['data'] ?? ''),
            'offset' => $next,
            'more' => $more,
            'done' => ! $more && ! $update->isRunning(),
            'status' => $update->status,
            'error' => $update->error,
            'agent' => true,
        ]);
    }
}
