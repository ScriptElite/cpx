<?php

namespace App\Http\Controllers\Sites;

use App\Http\Controllers\Controller;
use App\Models\Site;
use App\Services\Agent\AgentException;
use App\Services\Files\FileManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * 文件管理器的传输操作，这些操作无法通过 Livewire 完成：下载（从
 * agent 分块流式读取）、上传（由页面分块发送）以及编辑器文本（可能
 * 超出 Livewire 请求的大小限制）。客户只能访问自己的站点。
 */
class SiteFileController extends Controller
{
    public function __construct(private readonly FileManager $files) {}

    private function site(int $site): Site
    {
        return Site::visibleTo(auth()->user())->with('systemUser')->findOrFail($site);
    }

    public function download(Request $request, int $site): StreamedResponse
    {
        $model = $this->site($site);
        $path = (string) $request->query('path', '');
        $files = $this->files;
        // 第一块会在下载开始前就回应文件缺失或禁止访问的情况。
        try {
            $first = $files->call($model, 'read', ['path' => $path, 'offset' => 0]);
        } catch (AgentException $e) {
            abort(404, FileManager::message($e));
        }

        return response()->streamDownload(function () use ($files, $model, $path, $first) {
            $chunk = $first;
            while (true) {
                $data = base64_decode((string) ($chunk['data'] ?? ''), true);
                if ($data === false || $data === '') {
                    return;
                }
                echo $data;
                flush();
                $offset = (int) $chunk['offset'];
                if ($offset >= (int) ($chunk['size'] ?? 0)) {
                    return;
                }
                try {
                    $chunk = $files->call($model, 'read', ['path' => $path, 'offset' => $offset]);
                } catch (AgentException) {
                    return;
                }
            }
        }, basename($path) ?: 'file', ['Content-Type' => 'application/octet-stream', 'Content-Length' => (string) (int) ($first['size'] ?? 0)]);
    }

    public function text(Request $request, int $site): JsonResponse
    {
        $model = $this->site($site);
        try {
            $res = $this->files->call($model, 'text', ['path' => (string) $request->query('path', '')]);
        } catch (AgentException $e) {
            return response()->json(['error' => FileManager::message($e), 'code' => explode(':', $e->reason)[0]], 422);
        }

        return response()->json(['content' => $res['content'] ?? '', 'mtime' => (int) ($res['mtime'] ?? 0), 'size' => (int) ($res['size'] ?? 0)]);
    }

    public function save(Request $request, int $site): JsonResponse
    {
        $model = $this->site($site);
        // 使用原始请求体：请求的 input 会去掉首尾空白并将空字符串
        // 转为 null，这会改变文件内容。
        $input = json_decode($request->getContent(), true);
        $input = is_array($input) ? $input : [];
        $content = $input['content'] ?? null;
        if (! is_string($content) || strlen($content) > FileManager::MAX_EDIT) {
            return response()->json(['error' => __('Too large for the file editor (2 MB at most).')], 422);
        }
        try {
            $res = $this->files->call($model, 'save', [
                'path' => (string) ($input['path'] ?? ''),
                'data' => base64_encode($content),
                'mtime' => (int) ($input['mtime'] ?? 0),
            ]);
        } catch (AgentException $e) {
            return response()->json(['error' => FileManager::message($e), 'code' => explode(':', $e->reason)[0]], 422);
        }

        return response()->json(['mtime' => (int) ($res['mtime'] ?? 0), 'trash' => (string) ($res['trash'] ?? '')]);
    }

    /**
     * 为拖入的文件夹创建该文件夹及其所有父级：浏览器会发送完整的
     * 相对路径。已存在的文件夹不受影响。
     */
    public function mkdir(Request $request, int $site): JsonResponse
    {
        $model = $this->site($site);
        $path = trim((string) $request->query('path', ''));
        $parts = array_values(array_filter(explode('/', $path), fn (string $p) => $p !== '' && $p !== '.'));
        if ($parts === []) {
            return response()->json(['error' => __('The folder could not be created')], 422);
        }
        $parent = '';
        foreach ($parts as $part) {
            try {
                $this->files->call($model, 'mkdir', ['path' => $parent, 'name' => $part]);
            } catch (AgentException $e) {
                if (explode(':', $e->reason)[0] !== 'exists') {
                    return response()->json(['error' => FileManager::message($e)], 422);
                }
            }
            $parent = $parent === '' ? $part : $parent.'/'.$part;
        }

        return response()->json(['path' => $parent]);
    }

    /**
     * 上传的一个分块（请求体）。最后一块会把文件移动到目标位置；
     * 已存在的文件仅在明确要求时替换，并被移入回收站。
     */
    public function upload(Request $request, int $site): JsonResponse
    {
        $model = $this->site($site);
        $offset = (int) $request->query('offset', 0);
        $data = $request->getContent();
        if ($offset < 0 || strlen($data) > FileManager::CHUNK) {
            return response()->json(['error' => __('The chunk is too large.')], 422);
        }
        if ($offset + strlen($data) > FileManager::MAX_UPLOAD) {
            return response()->json(['error' => __('Files can be 2 GB at most. Upload larger ones over SFTP.')], 422);
        }
        if ($offset === 0 && ($refusal = $this->files->uploadRefusal($model))) {
            return response()->json(['error' => $refusal], 422);
        }
        try {
            $res = $this->files->call($model, 'upload', [
                'path' => (string) $request->query('path', ''),
                'name' => (string) $request->query('name', ''),
                'upload' => (string) $request->query('upload', ''),
                'offset' => $offset,
                'data' => base64_encode($data),
                'final' => $request->boolean('final'),
                'overwrite' => $request->boolean('overwrite'),
            ]);
        } catch (AgentException $e) {
            return response()->json(['error' => FileManager::message($e), 'code' => explode(':', $e->reason)[0]], 422);
        }

        return response()->json(['size' => (int) ($res['size'] ?? 0), 'path' => (string) ($res['path'] ?? ''), 'trash' => (string) ($res['trash'] ?? '')]);
    }
}
