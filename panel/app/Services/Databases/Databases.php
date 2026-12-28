<?php

namespace App\Services\Databases;

use App\Jobs\PurgeDatabase;
use App\Jobs\PurgeDatabaseUser;
use App\Models\Database;
use App\Models\DatabaseUser;
use App\Models\Site;
use App\Models\SystemUser;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Services\Customers\Quotas;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * 客户的数据库及其用户。面板决定谁拥有什么以及哪个用户可以做什么；
 * agent 让服务器与之保持一致。
 *
 * 名称带有所属账号的前缀（cPanel 风格）：账号
 * "coffee" 会生成 coffee_shop 和 coffee_app。密码从不存储：
 * 面板只展示一次新密码并将其传给服务器。
 *
 * 删除数据库或用户会立即收回其访问权限，并在服务器真正删除前等待
 * UNDO_SECONDS（如要求，数据库会在备份之后），以便撤销能将其恢复到
 * 原样。
 */
class Databases
{
    public const UNDO_SECONDS = 600;

    /** 从账号名中截取的最长前缀。 */
    public const PREFIX_LENGTH = 16;

    /** agent 的名称长度限制（MySQL 用户为 32）。 */
    public const MAX_DATABASE = 54;

    public const MAX_USER = 32;

    /** 前缀之后的名称：小写字母、数字和 _。 */
    public const NAME_PATTERN = '/^[a-z0-9_]+$/';

    public function __construct(private readonly AgentClient $agent, private readonly DatabaseServers $servers) {}

    /**
     * 账号 coffee 对应的 "coffee_"；连字符会变为下划线。
     */
    public static function prefix(SystemUser $account): string
    {
        return Str::limit(str_replace('-', '_', $account->name), self::PREFIX_LENGTH, '').'_';
    }

    /**
     * 便于抄录的强密码：24 个字母和数字。
     */
    public static function password(): string
    {
        return Str::password(24, symbols: false);
    }

    /**
     * 拥有 $account 的客户不能再创建数据库的原因，
     * 允许时为 null。
     */
    public function refusal(SystemUser $account): ?string
    {
        return app(Quotas::class)->refusal($account->customer, 'databases');
    }

    /**
     * 为站点创建数据库；提供 $userName 时创建一个对其拥有 $access 权限
     * 的新用户，或为现有用户授予访问权限。服务器拒绝时抛出
     * AgentException；此时不会保留任何内容。
     *
     * @param  array<int, string>  $existing  database_user id => access
     */
    public function create(Site $site, string $server, string $name, ?string $userName = null, ?string $password = null, string $access = 'all', array $existing = []): Database
    {
        $account = $site->systemUser;
        $this->agent->call('db.database.create', ['server' => $server, 'name' => $name, 'site' => $site->domain], config('cpx.agent.job_timeout'));
        $database = Database::create(['server' => $server, 'name' => $name, 'system_user_id' => $account->id, 'site_id' => $site->id]);
        Quotas::forget();

        try {
            if ($userName !== null) {
                $this->createUser($account, $server, $userName, (string) $password, [], [$database->id => $access]);
            }
            foreach (DatabaseUser::whereIn('id', array_keys($existing))->where('server', $server)->get() as $user) {
                $this->grant($database, $user, $existing[$user->id]);
            }
        } catch (AgentException $e) {
            // 没有用户的数据库并非所需。
            $this->agent->call('db.database.delete', ['server' => $server, 'name' => $name, 'backup' => false], config('cpx.agent.job_timeout'));
            $database->forceDelete();
            throw $e;
        }

        return $database;
    }

    /**
     * 在服务器上创建一个用户，并授予对 $grants（数据库 id =>
     * 访问权限）的访问权。
     *
     * @param  list<string>  $hosts
     * @param  array<int, string>  $grants
     */
    public function createUser(SystemUser $account, string $server, string $name, string $password, array $hosts = [], array $grants = []): DatabaseUser
    {
        return DB::transaction(function () use ($account, $server, $name, $password, $hosts, $grants) {
            $user = DatabaseUser::create(['server' => $server, 'name' => $name, 'system_user_id' => $account->id, 'hosts' => $hosts]);
            $user->databases()->sync(collect($grants)->map(fn ($access) => ['access' => $access])->all());
            $this->apply($user, $password);

            return $user;
        });
    }

    /**
     * 使服务器上的用户与面板一致：主机以及未被删除的
     * 数据库上的授权。$password 会更改密码。正在被删除的用户，
     * 或已暂停客户的用户，保留其密码，但不能使用任何内容。
     */
    public function apply(DatabaseUser $user, ?string $password = null): void
    {
        $closed = $user->trashed() || (bool) $user->systemUser?->customer?->isSuspended();
        $grants = $closed ? [] : $user->databases()->get()->map(fn (Database $d) => ['database' => $d->name, 'access' => $d->pivot->access])->values()->all();
        $this->agent->call('db.user.apply', [
            'server' => $user->server,
            'name' => $user->name,
            'password' => (string) $password,
            'hosts' => $closed ? [] : array_values($user->hosts ?? []),
            'grants' => $grants,
        ], config('cpx.agent.job_timeout'));
    }

    /**
     * 在某客户的账号被暂停、恢复或删除后，重新应用该账号的
     * 每个用户。
     */
    public function applyAccount(SystemUser $account): void
    {
        foreach (DatabaseUser::where('system_user_id', $account->id)->get() as $user) {
            $this->applyQuietly($user);
        }
    }

    /**
     * 授予（或更改）用户对某个数据库的访问权。
     */
    public function grant(Database $database, DatabaseUser $user, string $access): void
    {
        $before = $user->databases()->whereKey($database->id)->first()?->pivot->access;
        $user->databases()->syncWithoutDetaching([$database->id => ['access' => $access]]);
        $this->applyOrUndo($user, fn () => $before === null
            ? $user->databases()->detach($database->id)
            : $user->databases()->updateExistingPivot($database->id, ['access' => $before]));
    }

    /**
     * 收回用户对某个数据库的访问权；用户本身保留。
     */
    public function revoke(Database $database, DatabaseUser $user): void
    {
        $before = $user->databases()->whereKey($database->id)->first()?->pivot->access;
        if ($before === null) {
            return;
        }
        $user->databases()->detach($database->id);
        $this->applyOrUndo($user, fn () => $user->databases()->attach($database->id, ['access' => $before]));
    }

    /**
     * 更改用户可以从哪些位置连接。
     *
     * @param  list<string>  $hosts
     */
    public function setHosts(DatabaseUser $user, array $hosts): void
    {
        $before = $user->hosts;
        $user->update(['hosts' => array_values(array_unique($hosts))]);
        $this->applyOrUndo($user, fn () => $user->update(['hosts' => $before]));
    }

    public function changePassword(DatabaseUser $user, string $password): void
    {
        $this->apply($user, $password);
    }

    /**
     * 开始删除数据库：其用户立即失去访问权，撤销到期后
     * 服务器将其删除（如要求则先备份）。
     */
    public function delete(Database $database, bool $backup = true): void
    {
        $users = $database->users()->get();
        $database->update(['backup_on_delete' => $backup]);
        $database->delete();
        Quotas::forget();
        // Laravel 应用会继续运行直到数据消失；其与数据库的
        // 关联也随之消失。
        foreach ($users as $user) {
            $this->applyQuietly($user);
        }
        PurgeDatabase::dispatch($database->id)->delay(now()->addSeconds(self::UNDO_SECONDS));
    }

    public function restore(Database $database): void
    {
        $database->restore();
        $database->update(['backup_on_delete' => null]);
        Quotas::forget();
        foreach ($database->users()->get() as $user) {
            $this->applyQuietly($user);
        }
    }

    /**
     * 从服务器上彻底删除已删除的数据库。若做过备份，
     * 返回该备份的路径。
     */
    public function purge(Database $database): ?string
    {
        $result = $this->agent->call('db.database.delete', [
            'server' => $database->server,
            'name' => $database->name,
            'backup' => (bool) $database->backup_on_delete,
        ], config('cpx.agent.backup_timeout'));
        $database->forceDelete();
        Quotas::forget();

        return $result['backup'] ?? null;
    }

    /**
     * 开始删除用户：它立即失去所有访问权和远程主机，
     * 撤销到期后被移除。
     */
    public function deleteUser(DatabaseUser $user): void
    {
        $user->delete();
        $this->applyQuietly($user);
        PurgeDatabaseUser::dispatch($user->id)->delay(now()->addSeconds(self::UNDO_SECONDS));
    }

    public function restoreUser(DatabaseUser $user): void
    {
        $user->restore();
        $this->apply($user);
    }

    public function purgeUser(DatabaseUser $user): void
    {
        $this->agent->call('db.user.delete', ['server' => $user->server, 'name' => $user->name], config('cpx.agent.job_timeout'));
        $user->forceDelete();
    }

    /**
     * 立即删除某个站点的所有数据库（先备份），用于站点被
     * 移除的情况。仅服务于这些数据库的用户也会被删除。
     */
    public function deleteForSite(Site $site): void
    {
        foreach (Database::withTrashed()->where('site_id', $site->id)->get() as $database) {
            $users = $database->users()->get();
            $database->backup_on_delete = true;
            $this->purge($database);
            foreach ($users as $user) {
                if ($user->databases()->doesntExist()) {
                    $this->purgeUser($user);
                } else {
                    $this->applyQuietly($user);
                }
            }
        }
    }

    /**
     * Cpx 提供的 PostgreSQL 扩展：名称 => [标签, 用途]。
     * 只有超级用户才能创建它们，因此当数据库的所有者开启某个扩展时
     * 由 agent 执行。
     *
     * @return array<string, array{0: string, 1: string}>
     */
    public static function extensionInfo(): array
    {
        return [
            'vector' => ['pgvector', __('Vector columns and similarity search: AI embeddings, semantic search, Laravel\'s vector columns.')],
        ];
    }

    /**
     * 所提供的扩展在某个 PostgreSQL 数据库中的状态。
     *
     * @return list<array{name: string, enabled: bool, version?: string, available?: string}>
     */
    public function extensions(Database $database): array
    {
        return $this->agent->call('db.extension.list', ['server' => $database->server, 'database' => $database->name]) ?? [];
    }

    /**
     * 在某个 PostgreSQL 数据库中开启或关闭所提供的扩展。开启某个
     * 扩展前可能先安装其软件包。服务器拒绝时（例如仍有列在使用它）
     * 抛出 AgentException。
     *
     * @return array{name: string, enabled: bool, version?: string, available?: string}
     */
    public function setExtension(Database $database, string $name, bool $enabled): array
    {
        return $this->agent->call('db.extension.set', [
            'server' => $database->server,
            'database' => $database->name,
            'name' => $name,
            'enabled' => $enabled,
        ], config('cpx.agent.job_timeout'));
    }

    /**
     * 一个一次性地址，用于在 phpMyAdmin 或 Adminer 中打开数据库。
     * $host 是访问面板所用的地址。
     */
    public function managerUrl(Database $database, string $host): string
    {
        $login = $this->agent->call('db.manager.login', ['server' => $database->server, 'database' => $database->name], config('cpx.agent.job_timeout'));
        $host = str_contains($host, ':') && ! str_starts_with($host, '[') ? '['.$host.']' : $host;

        return 'https://'.$host.':'.(int) $login['port'].$login['path'];
    }

    /**
     * 存储服务器报告的大小。返回测量的数据库数量。
     */
    public function measure(): int
    {
        $count = 0;
        foreach ($this->servers->installed() as $server) {
            $listing = $this->agent->call('db.list', ['server' => $server], config('cpx.agent.job_timeout'));
            $found = collect($listing['databases'] ?? [])->keyBy('name');
            Database::withTrashed()->where('server', $server)->each(function (Database $database) use ($found, &$count) {
                if ($info = $found->get($database->name)) {
                    $database->update([
                        'size_bytes' => (int) $info['size'],
                        'tables' => $info['tables'] >= 0 ? (int) $info['tables'] : null,
                        'measured_at' => now(),
                    ]);
                    $count++;
                }
            });
        }
        Quotas::forget();

        return $count;
    }

    /**
     * 用户的账号可以授予的数据库：该账号自己的、位于
     * 用户所在服务器上的数据库。
     *
     * @return Collection<int, Database>
     */
    public function grantable(DatabaseUser $user): Collection
    {
        return Database::where('server', $user->server)->where('system_user_id', $user->system_user_id)->orderBy('name')->get();
    }

    /**
     * 在服务器上生成数据库的 .sql.gz 转储。
     *
     * @return array{file: string, name: string, size: int}
     */
    public function export(Database $database): array
    {
        return (array) $this->agent->call('db.database.export', [
            'server' => $database->server,
            'name' => $database->name,
        ], config('cpx.agent.backup_timeout'));
    }

    /**
     * 从 $offset 起最多 4 MB 的该转储，data 中为 base64。
     *
     * @return array{data: string, offset: int, size: int}
     */
    public function exportChunk(string $file, int $offset): array
    {
        return (array) $this->agent->call('db.database.export.read', ['file' => $file, 'offset' => $offset], 120);
    }

    /**
     * 用上传的转储（纯 SQL 或 .sql.gz）替换数据库。
     */
    public function import(Database $database, string $upload): void
    {
        $this->agent->call('db.database.import', [
            'server' => $database->server,
            'name' => $database->name,
            'site' => (string) ($database->site?->domain ?? ''),
            'upload' => $upload,
        ], config('cpx.agent.backup_timeout'));
    }

    /**
     * 应用该用户；服务器拒绝时用 $undo 恢复面板状态。
     */
    private function applyOrUndo(DatabaseUser $user, callable $undo): void
    {
        try {
            $this->apply($user);
        } catch (AgentException $e) {
            $undo();
            throw $e;
        }
    }

    /**
     * 应用该用户；失败会报告，但不会阻止删除或撤销
     * （下一次更改会再次应用该用户）。
     */
    private function applyQuietly(DatabaseUser $user): void
    {
        try {
            $this->apply($user);
        } catch (AgentException $e) {
            report($e);
        }
    }
}
