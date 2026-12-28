<?php

namespace App\Services\Security;

use App\Models\ProtectedDirectory;
use App\Models\Site;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use Illuminate\Support\Str;

/**
 * 谁可以从站点获取什么：需要用户名和密码的目录，以及 Nginx 直接拒绝的路径
 * （安全扫描对遗留在 web 根目录下备份和密钥的修复）。两者在 Apache 之前
 * 也同样生效。
 */
class WebAccess
{
    public const MAX_PROTECTED = 20;

    public const MAX_LOGINS = 50;

    public const MAX_DENIED = 200;

    /** agent 接受的登录名。 */
    public const LOGIN_PATTERN = '/^[A-Za-z0-9._@-]{1,64}$/';

    public const REALM_PATTERN = '/^[\p{L}\p{N} ._,:()-]{0,60}$/u';

    public function __construct(private readonly AgentClient $agent) {}

    /**
     * 将 "admin"、"/admin" 或 "admin/" 转换为 agent 所需的形式："/admin/"。
     */
    public static function folder(string $path): string
    {
        $path = trim(trim($path), '/');

        return $path === '' ? '/' : '/'.$path.'/';
    }

    public static function validPath(string $path): bool
    {
        return (bool) preg_match(Waf::PATH_PATTERN, $path) && ! str_contains($path, '//') && ! str_contains($path, '/../') && ! str_ends_with($path, '/..');
    }

    /**
     * SHA-512 crypt 哈希，由 Nginx 校验。
     */
    public static function hash(string $password): string
    {
        return crypt($password, '$6$rounds=5000$'.Str::random(16).'$');
    }

    // --- 密码保护的目录 -----------------------------------------------

    /**
     * 校验目录及其登录账户；按字段返回错误。
     *
     * @param  list<array{name: string, password: string}>  $logins  留空密码表示保留旧密码
     * @return array<string, string>
     */
    public function problems(Site $site, string $path, string $realm, array $logins, ?ProtectedDirectory $dir = null): array
    {
        $out = [];
        if ($path === '/' || ! self::validPath($path)) {
            $out['path'] = __('Write the folder like /admin/; it may contain letters, digits and ._~%@+-.');
        } elseif (ProtectedDirectory::withTrashed()->where('site_id', $site->id)->where('path', $path)->whereKeyNot($dir?->id ?? 0)->exists()) {
            $out['path'] = __('This folder is already protected.');
        } elseif ($dir === null && ProtectedDirectory::where('site_id', $site->id)->count() >= self::MAX_PROTECTED) {
            $out['path'] = __('A site can have :max_protected protected folders at most.', ['max_protected' => self::MAX_PROTECTED]);
        }
        if (! preg_match(self::REALM_PATTERN, $realm)) {
            $out['realm'] = __('The title can be 60 characters at most; it may contain letters, digits, spaces and ._,:()-.');
        }
        $names = array_map(fn ($l) => $l['name'], $logins);
        $old = $dir ? $dir->userNames() : [];
        if ($logins === [] || count($logins) > self::MAX_LOGINS) {
            $out['logins'] = __('Add at least one and at most :max_logins users.', ['max_logins' => self::MAX_LOGINS]);
        } elseif (count(array_unique($names)) !== count($names)) {
            $out['logins'] = __('The same username is written twice.');
        } else {
            foreach ($logins as $l) {
                if (! preg_match(self::LOGIN_PATTERN, $l['name'])) {
                    $out['logins'] = __('":name" is not a valid username (letters, digits and ._@-).', ['name' => $l['name']]);
                } elseif ($l['password'] === '' && ! in_array($l['name'], $old, true)) {
                    $out['logins'] = __('Write a password for :name.', ['name' => $l['name']]);
                } elseif ($l['password'] !== '' && (strlen($l['password']) < 8 || strlen($l['password']) > 128)) {
                    $out['logins'] = __('Passwords must be 8-128 characters.');
                }
            }
        }

        return $out;
    }

    /**
     * 保护一个目录，或修改受保护的目录。
     *
     * @param  list<array{name: string, password: string}>  $logins
     *
     * @throws AgentException
     */
    public function protect(Site $site, string $path, string $realm, array $logins, ?ProtectedDirectory $dir = null): ProtectedDirectory
    {
        $hashes = collect($dir?->users ?? [])->keyBy('name');
        $users = array_map(fn ($l) => ['name' => $l['name'], 'hash' => $l['password'] !== '' ? self::hash($l['password']) : $hashes[$l['name']]['hash']], $logins);
        $before = $dir?->only('path', 'realm', 'users');
        if ($dir === null) {
            $dir = ProtectedDirectory::create(['site_id' => $site->id, 'path' => $path, 'realm' => $realm ?: null, 'users' => $users]);
        } else {
            $dir->update(['path' => $path, 'realm' => $realm ?: null, 'users' => $users]);
        }
        try {
            $this->applyProtected($site);
        } catch (AgentException $e) {
            $before === null ? $dir->forceDelete() : $dir->update($before);
            throw $e;
        }

        return $dir;
    }

    /**
     * 重新开放该目录；撤销操作会用相同的登录账户再次保护它。
     *
     * @throws AgentException
     */
    public function unprotect(ProtectedDirectory $dir): void
    {
        $dir->delete();
        try {
            $this->applyProtected($dir->site);
        } catch (AgentException $e) {
            $dir->restore();
            throw $e;
        }
    }

    /**
     * @throws AgentException
     */
    public function restore(ProtectedDirectory $dir): void
    {
        $dir->restore();
        try {
            $this->applyProtected($dir->site);
        } catch (AgentException $e) {
            $dir->delete();
            throw $e;
        }
    }

    /**
     * @throws AgentException
     */
    public function applyProtected(Site $site): void
    {
        $this->agent->call('web.protect.apply', [
            'domain' => $site->domain,
            'dirs' => ProtectedDirectory::where('site_id', $site->id)->orderBy('path')->get()
                ->map(fn (ProtectedDirectory $d) => ['path' => $d->path, 'realm' => (string) $d->realm, 'users' => array_values($d->users)])->values()->all(),
        ], config('cpx.agent.job_timeout'));
    }

    // --- 被阻止的路径 ------------------------------------------------

    /**
     * 添加访客不得获取的路径（"/backup.sql"、"/old/"）。
     *
     * @param  list<string>  $paths
     *
     * @throws AgentException
     */
    public function deny(Site $site, array $paths): void
    {
        $this->setDenied($site, array_values(array_unique([...($site->denied_paths ?? []), ...$paths])));
    }

    /**
     * @param  list<string>  $paths
     *
     * @throws AgentException
     */
    public function allow(Site $site, array $paths): void
    {
        $this->setDenied($site, array_values(array_diff($site->denied_paths ?? [], $paths)));
    }

    /**
     * @param  list<string>  $paths
     *
     * @throws AgentException
     */
    public function setDenied(Site $site, array $paths): void
    {
        sort($paths);
        $before = $site->denied_paths;
        $site->update(['denied_paths' => $paths ?: null]);
        try {
            $this->agent->call('web.deny.apply', ['domain' => $site->domain, 'paths' => $paths], config('cpx.agent.job_timeout'));
        } catch (AgentException $e) {
            $site->update(['denied_paths' => $before]);
            throw $e;
        }
    }

    public static function message(AgentException $e): string
    {
        return Waf::message($e);
    }
}
