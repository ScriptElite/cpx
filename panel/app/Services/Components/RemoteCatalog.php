<?php

namespace App\Services\Components;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * 一个可选的 JSON 文件，用于调整内置软件列表，并提供
 * 独立管理的自定义安装脚本。每小时获取一次；
 * 来源无法访问时，内置列表保持不变。
 *
 * 结构：
 * {
 *   "hidden": ["snappymail"],
 *   "software": [
 *     {"id": "nginx", "name": "Nginx", "description": "…", "tab": "web", "group": "Web 服务器"}
 *   ],
 *   "custom": [
 *     {"id": "docker", "name": "Docker CE", "description": "…", "install_url": "https://get.docker.com",
 *      "sha256": "…", "uninstall_url": "…", "uninstall_sha256": "…",
 *      "menu": {"name": "Docker", "url": "https://…"}}
 *   ]
 * }
 */
class RemoteCatalog
{
    private const EMPTY = ['meta' => [], 'hidden' => [], 'custom' => []];

    /** @var array{meta: array<string, array{0: string, 1: string, 2: string, 3: ?string}>, hidden: list<string>, custom: list<array{id: string, name: string, description: string, install_url: string, sha256: string, uninstall_url: string, uninstall_sha256: string, menu: array{name: string, url: string}|null}>}|null */
    private ?array $loaded = null;

    /**
     * @return array{meta: array<string, array{0: string, 1: string, 2: string, 3: ?string}>, hidden: list<string>, custom: list<array{id: string, name: string, description: string, install_url: string, sha256: string, uninstall_url: string, uninstall_sha256: string, menu: array{name: string, url: string}|null}>}
     */
    public function load(): array
    {
        if ($this->loaded !== null) {
            return $this->loaded;
        }
        $url = trim((string) config('cpx.components.catalog_url'));
        if ($url === '') {
            return $this->loaded = self::EMPTY;
        }
        $key = $this->cacheKey($url);
        // 测试套件绝不隐式获取。测试可以向缓存预置数据，或像
        // 手动按钮那样配合 Http::fake() 使用 refresh()。
        if (app()->environment('testing') && ! Cache::has($key)) {
            return $this->loaded = self::EMPTY;
        }

        return $this->loaded = Cache::remember($key, 3600, fn () => $this->fetch($url));
    }

    /**
     * 仅清除此目录 URL 的缓存，并立即重新获取。
     *
     * @return array{meta: array<string, array{0: string, 1: string, 2: string, 3: ?string}>, hidden: list<string>, custom: list<array{id: string, name: string, description: string, install_url: string, sha256: string, uninstall_url: string, uninstall_sha256: string, menu: array{name: string, url: string}|null}>}
     */
    public function refresh(): array
    {
        $url = trim((string) config('cpx.components.catalog_url'));
        $this->loaded = null;
        if ($url === '') {
            return $this->loaded = self::EMPTY;
        }
        Cache::forget($this->cacheKey($url));

        return $this->loaded = Cache::remember($this->cacheKey($url), 3600, fn () => $this->fetch($url));
    }

    private function cacheKey(string $url): string
    {
        return 'components.remote.'.sha1($url);
    }

    /**
     * 当前缓存的内容，绝不发起获取：侧边栏不能在每个页面都
     * 等待目录的 HTTP 请求。
     *
     * @return array{meta: array<string, array{0: string, 1: string, 2: string, 3: ?string}>, hidden: list<string>, custom: list<array{id: string, name: string, description: string, install_url: string, sha256: string, uninstall_url: string, uninstall_sha256: string, menu: array{name: string, url: string}|null}>}
     */
    public function cached(): array
    {
        $url = trim((string) config('cpx.components.catalog_url'));
        if ($url === '') {
            return self::EMPTY;
        }
        $data = Cache::get($this->cacheKey($url));

        return is_array($data) ? $data : self::EMPTY;
    }

    /**
     * @return array{meta: array<string, array{0: string, 1: string, 2: string, 3: ?string}>, hidden: list<string>, custom: list<array{id: string, name: string, description: string, install_url: string, sha256: string, uninstall_url: string, uninstall_sha256: string, menu: array{name: string, url: string}|null}>}
     */
    private function fetch(string $url): array
    {
        try {
            $response = Http::timeout(8)
                ->connectTimeout(4)
                ->acceptJson()
                ->withOptions(['allow_redirects' => ['max' => 3, 'protocols' => ['http', 'https'], 'strict' => true]])
                ->get($url);
        } catch (\Throwable) {
            return self::EMPTY;
        }
        $data = $response->ok() && strlen($response->body()) <= 1_048_576 ? $response->json() : null;
        if (! is_array($data)) {
            return self::EMPTY;
        }

        $tabs = ['web', 'databases', 'other', 'packages', 'php'];
        $meta = [];
        foreach ((array) ($data['software'] ?? []) as $entry) {
            if (! is_array($entry)) {
                continue;
            }
            $id = trim((string) ($entry['id'] ?? ''));
            $name = trim((string) ($entry['name'] ?? ''));
            if ($id === '' || $name === '') {
                continue;
            }
            $tab = (string) ($entry['tab'] ?? 'other');
            $group = isset($entry['group']) && is_string($entry['group']) && trim($entry['group']) !== '' ? trim($entry['group']) : null;
            $meta[$id] = [
                $name,
                (string) ($entry['description'] ?? ''),
                in_array($tab, $tabs, true) ? $tab : 'other',
                $group,
            ];
        }

        $hidden = array_values(array_filter(
            array_map(fn ($id) => is_string($id) ? trim($id) : '', (array) ($data['hidden'] ?? [])),
            fn (string $id) => $id !== ''
        ));

        return ['meta' => $meta, 'hidden' => $hidden, 'custom' => $this->custom($data['custom'] ?? [])];
    }

    /**
     * 只有完整、无歧义的自定义条目才会到达页面。agent 在下载或
     * 执行任何内容之前会再次校验快照。
     * 卸载地址有误的条目会被丢弃；菜单链接有误则只会让该条目
     * 失去侧边栏链接。
     *
     * @return list<array{id: string, name: string, description: string, install_url: string, sha256: string, uninstall_url: string, uninstall_sha256: string, menu: array{name: string, url: string}|null}>
     */
    private function custom(mixed $entries): array
    {
        if (! is_array($entries)) {
            return [];
        }
        $out = [];
        $seen = [];
        foreach ($entries as $entry) {
            if (! is_array($entry)) {
                continue;
            }
            $fields = [];
            foreach (['id', 'name', 'description', 'install_url'] as $field) {
                if (! isset($entry[$field]) || ! is_string($entry[$field])) {
                    continue 2;
                }
                $fields[$field] = trim($entry[$field]);
            }
            [$id, $name, $description, $url] = [$fields['id'], $fields['name'], $fields['description'], $fields['install_url']];
            $sha = $this->sha($entry['sha256'] ?? null);
            if (! preg_match('/^[a-z0-9][a-z0-9.-]{0,31}$/', $id) || isset($seen[$id])
                || $name === '' || mb_strlen($name) > 100 || $description === '' || mb_strlen($description) > 1000
                || ! $this->safeURL($url) || $sha === null) {
                continue;
            }
            $uninstall = '';
            $uninstallSha = '';
            if (isset($entry['uninstall_url']) && $entry['uninstall_url'] !== '') {
                if (! is_string($entry['uninstall_url'])) {
                    continue;
                }
                $uninstall = trim($entry['uninstall_url']);
                $uninstallSha = $this->sha($entry['uninstall_sha256'] ?? null);
                if (! $this->safeURL($uninstall) || $uninstallSha === null) {
                    continue;
                }
            }
            $seen[$id] = true;
            $out[] = [
                'id' => $id, 'name' => $name, 'description' => $description,
                'install_url' => $url, 'sha256' => $sha,
                'uninstall_url' => $uninstall, 'uninstall_sha256' => $uninstallSha,
                'menu' => $this->menu($entry['menu'] ?? null),
            ];
        }

        return $out;
    }

    /**
     * 以小写十六进制表示的 SHA-256，缺失时为 ""，值不合法时为
     * null。
     */
    private function sha(mixed $value): ?string
    {
        $sha = strtolower(trim(is_string($value) ? $value : ''));

        return $sha !== '' && ! preg_match('/^[0-9a-f]{64}$/', $sha) ? null : $sha;
    }

    /**
     * 脚本地址：仅限 HTTP(S)，且不含凭据或片段。
     */
    private function safeURL(string $url): bool
    {
        $parts = $url === '' ? false : parse_url($url);

        return $parts !== false && strlen($url) <= 2048
            && in_array($parts['scheme'] ?? null, ['http', 'https'], true)
            && ($parts['host'] ?? '') !== ''
            && ! isset($parts['user']) && ! isset($parts['pass']) && ! isset($parts['fragment']);
    }

    /**
     * 已安装自定义应用的可选侧边栏链接。
     *
     * @return array{name: string, url: string}|null
     */
    private function menu(mixed $value): ?array
    {
        if (! is_array($value)) {
            return null;
        }
        $name = is_string($value['name'] ?? null) ? trim($value['name']) : '';
        $url = is_string($value['url'] ?? null) ? trim($value['url']) : '';
        if ($name === '' || mb_strlen($name) > 60 || ! $this->safeURL($url)) {
            return null;
        }

        return ['name' => $name, 'url' => $url];
    }
}
