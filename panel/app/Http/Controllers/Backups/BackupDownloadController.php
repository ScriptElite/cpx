<?php

namespace App\Http\Controllers\Backups;

use App\Http\Controllers\Controller;
use App\Models\BackupItem;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * 从服务器流式下载备份中的一个归档，按块从 agent 读取：一个普通的 tar
 * 包，内含 manifest.json、站点文件、数据库转储、邮件和 site.json。
 * 客户可下载其自己站点的归档；仅存放在目标位置的备份会先从页面获取。
 */
class BackupDownloadController extends Controller
{
    public function __invoke(int $item, AgentClient $agent): StreamedResponse
    {
        $user = auth()->user();
        $file = BackupItem::visibleTo($user)->with('backup')->where('status', 'succeeded')->findOrFail($item);
        abort_unless($file->backup->isUsable() && $file->backup->onServer(), 404);
        abort_if($file->isPanel() && ! $user->is_admin, 403);
        abort_unless($user->allows('backups'), 403);
        $key = $file->backup->key;
        $name = $file->name;

        return response()->streamDownload(function () use ($agent, $key, $name) {
            $offset = 0;
            do {
                try {
                    $chunk = $agent->call('backup.read', ['key' => $key, 'name' => $name, 'offset' => $offset], config('cpx.agent.job_timeout'));
                } catch (AgentException) {
                    return;
                }
                $data = base64_decode((string) ($chunk['data'] ?? ''), true);
                if ($data === false || $data === '') {
                    return;
                }
                echo $data;
                flush();
                $offset = (int) $chunk['offset'];
            } while ($offset < (int) ($chunk['size'] ?? 0));
        }, $file->fileName(), ['Content-Type' => 'application/x-tar']);
    }
}
