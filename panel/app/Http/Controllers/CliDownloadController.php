<?php

namespace App\Http\Controllers;

use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * 供开发者电脑使用的 cpx 命令行工具，取自本服务器自身的发行版本
 * （因此仓库为私有期间也能使用，且其版本与面板一致）：
 *
 *   curl -fsSL https://panel.example.com:8443/cli/install.sh | sh
 */
class CliDownloadController extends Controller
{
    /**
     * install-cli.sh，已设置为从本面板下载。
     */
    public function script(): Response
    {
        $path = config('cpx.cli_downloads').'/install-cli.sh';
        if (! is_file($path)) {
            // 从 git 检出的情况：脚本位于仓库中。
            $path = dirname(base_path()).'/scripts/install-cli.sh';
        }
        abort_unless(is_file($path), 404);
        $script = (string) file_get_contents($path);
        $script = preg_replace('/^SOURCE=.*$/m', 'SOURCE='.escapeshellarg(url('/cli/download')), $script, 1);

        return response($script, 200, ['Content-Type' => 'text/x-shellscript; charset=utf-8', 'Cache-Control' => 'no-cache']);
    }

    public function download(string $file): BinaryFileResponse
    {
        $path = config('cpx.cli_downloads').'/'.$file;
        abort_unless(is_file($path), 404, __('This server\'s release does not include the command line files.'));

        return response()->download($path, $file, ['Content-Type' => $file === 'SHA256SUMS' ? 'text/plain; charset=utf-8' : 'application/octet-stream']);
    }
}
