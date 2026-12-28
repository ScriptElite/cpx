<?php

namespace App\Services\Files;

use App\Models\Site;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Services\Customers\Quotas;
use Illuminate\Support\Str;

/**
 * 站点的文件管理器。agent 在一个以站点自身用户身份运行、且从不离开
 * 站点文件夹（/home/<account>/web/<domain>）的辅助程序中完成工作；
 * 此类负责命名站点，并把 agent 的拒绝转换为语句。
 *
 * 被删除的条目、编辑器覆盖保存的版本，以及被上传或解压替换的文件，
 * 都会进入站点的回收站保留 TRASH_DAYS 天，此处的每次撤销都从中
 * 恢复。
 */
class FileManager
{
    /** 文件操作的 agent 错误码。 */
    public const ERROR = -32008;

    /** 每次上传请求和每次下载读取的字节数（agent 的分块）。 */
    public const CHUNK = 4 * 1024 * 1024;

    public const MAX_UPLOAD = 2 * 1024 ** 3;

    public const MAX_EDIT = 2 * 1024 * 1024;

    public const TRASH_DAYS = 7;

    /** 编辑器按名称直接打开的文件；其他文件则尝试打开（仅限文本）。 */
    public const EDITABLE = ['php', 'phtml', 'html', 'htm', 'css', 'scss', 'less', 'js', 'mjs', 'cjs', 'ts', 'jsx', 'tsx', 'vue', 'json', 'xml', 'svg', 'txt', 'md', 'markdown',
        'env', 'ini', 'conf', 'cnf', 'cfg', 'yml', 'yaml', 'toml', 'neon', 'htaccess', 'htpasswd', 'log', 'sql', 'csv', 'tsv', 'twig', 'tpl', 'sh', 'py', 'rb', 'pl', 'lock', 'gitignore',
        'gitattributes', 'editorconfig', 'example', 'dist', 'map', 'po', 'pot', 'rst', 'webmanifest'];

    public const ARCHIVES = ['zip', 'tar', 'gz', 'tgz', 'bz2', 'tbz2'];

    public function __construct(private readonly AgentClient $agent) {}

    /**
     * 对站点的文件执行一个操作。
     *
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    public function call(Site $site, string $op, array $params = [], ?float $timeout = null): array
    {
        $site->loadMissing('systemUser');

        return (array) $this->agent->call('files.'.$op, ['user' => $site->systemUser->name, 'domain' => $site->domain] + $params, $timeout ?? config('cpx.agent.job_timeout'));
    }

    /**
     * 站点在服务器上的文件夹。
     */
    public static function root(Site $site): string
    {
        return '/home/'.$site->systemUser->name.'/web/'.$site->domain;
    }

    /**
     * 站点的所有者现在不能添加数据的原因（磁盘已满），或 null。
     */
    public function uploadRefusal(Site $site): ?string
    {
        return app(Quotas::class)->refusal($site->customer(), 'disk');
    }

    public static function editable(string $name): bool
    {
        $lower = Str::lower($name);
        if (str_ends_with($lower, '.blade.php')) {
            return true;
        }
        $ext = str_contains($lower, '.') ? Str::afterLast($lower, '.') : '';

        // 没有扩展名的名称（Makefile、.env）会尝试按文本处理。
        return $ext === '' || str_starts_with($lower, '.') || in_array($ext, self::EDITABLE, true);
    }

    public static function isArchive(string $name): bool
    {
        return (bool) preg_match('/\.(zip|tar|tar\.gz|tgz|tar\.bz2|tbz2)$/i', $name);
    }

    /**
     * 为 agent 的拒绝生成语句（"exists: public_html/a.txt: ..."）。
     */
    public static function message(AgentException $e): string
    {
        if ($e->getCode() !== self::ERROR) {
            return $e->reason !== '' ? __('The server could not complete the operation: :reason', ['reason' => $e->reason]) : __('The server agent cannot be reached.');
        }
        $parts = explode(': ', $e->reason, 3);
        $code = $parts[0];
        $path = count($parts) === 3 ? $parts[1] : '';
        $name = $path !== '' ? '"'.basename($path).'"' : '';

        return match ($code) {
            'exists' => trim(__(':name already exists.', ['name' => ($name ?: __('This name'))])),
            'not_found' => trim(__(':name was not found; someone else may have deleted or moved it.', ['name' => $name ?: __('File')])),
            'not_dir' => trim(__(':name is not a folder.', ['name' => $name])),
            'is_dir' => trim(__(':name is a folder; it cannot be opened as a file.', ['name' => $name])),
            'outside' => __('This path goes outside the site folder; that is not allowed.'),
            'invalid_name' => __('Invalid name: it cannot contain "/", cannot be empty and can be 255 bytes at most.'),
            'binary' => trim(__(':name is not a text file; it cannot be opened in the editor. You can download it.', ['name' => $name])),
            'too_big' => trim(__(':name is too large.', ['name' => $name])),
            'conflict' => __('The file changed while you were editing it. Open it again before saving.'),
            'denied' => __('Permission denied: the site user cannot change this file (another user may own it).'),
            'archive' => __('The archive could not be opened: only zip, tar, tar.gz and tar.bz2 are supported, and the file must not be damaged.'),
            'too_many' => __('The archive has too many files.'),
            'into_itself' => __('A folder cannot be moved or copied into itself.'),
            'no_space' => __('No space left on the disk.'),
            'quota' => __('Disk quota full: all of the plan\'s disk space is in use. Free up space or upgrade the plan.'),
            'invalid' => __('Invalid request: :parts', ['parts' => ($parts[count($parts) - 1] ?? '')]),
            default => __('The operation could not be completed: :reason', ['reason' => ($parts[count($parts) - 1] ?? $e->reason)]),
        };
    }
}
