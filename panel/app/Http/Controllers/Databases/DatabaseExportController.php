<?php

namespace App\Http\Controllers\Databases;

use App\Http\Controllers\Controller;
use App\Models\Database;
use App\Services\Agent\AgentException;
use App\Services\Databases\Databases;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * 以 .sql.gz 形式下载数据库：agent 在服务器上执行转储，此处分块流式
 * 传输，因此大型数据库不会占用面板内存。
 */
class DatabaseExportController extends Controller
{
    public function __invoke(Request $request, int $database, Databases $databases): StreamedResponse|RedirectResponse
    {
        $db = Database::visibleTo($request->user())->findOrFail($database);
        abort_if($db->trashed(), 404);
        if ($db->systemUser?->customer?->isSuspended()) {
            return $this->fail($db, __('The account is suspended; the database cannot be exported.'));
        }

        try {
            $dump = $databases->export($db);
        } catch (AgentException $e) {
            return $this->fail($db, __('The backup could not be made: :reason', ['reason' => $e->reason]));
        }
        $file = (string) ($dump['file'] ?? '');
        if ($file === '') {
            return $this->fail($db, __('The backup could not be made.'));
        }

        return response()->streamDownload(function () use ($databases, $file) {
            $offset = 0;
            do {
                try {
                    $chunk = $databases->exportChunk($file, $offset);
                } catch (AgentException) {
                    return;
                }
                $data = base64_decode((string) ($chunk['data'] ?? ''), true);
                if ($data === false || $data === '') {
                    return;
                }
                echo $data;
                flush();
                $offset = (int) ($chunk['offset'] ?? 0);
                $size = (int) ($chunk['size'] ?? 0);
            } while ($offset < $size);
        }, $db->name.'.sql.gz', ['Content-Type' => 'application/gzip']);
    }

    private function fail(Database $database, string $message): RedirectResponse
    {
        return redirect()->route('databases.show', $database)->with('toast', $message);
    }
}
