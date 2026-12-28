<?php

namespace App\Models;

use App\Models\Concerns\OwnedThroughAccount;
use App\Services\Databases\DatabaseServers;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * MySQL/MariaDB（server 为 mysql）或 PostgreSQL 上的客户数据库。已
 * 移入回收站的数据库在撤销时限内等待：其用户已失去访问权限，数据
 * 仍然保留。
 */
#[Fillable(['server', 'name', 'system_user_id', 'site_id', 'size_bytes', 'tables', 'measured_at', 'backup_on_delete', 'copy_of_id'])]
class Database extends Model
{
    use HasFactory, OwnedThroughAccount, SoftDeletes;

    protected function casts(): array
    {
        return [
            'measured_at' => 'datetime',
            'backup_on_delete' => 'boolean',
        ];
    }

    /**
     * @return BelongsTo<SystemUser, $this>
     */
    public function systemUser(): BelongsTo
    {
        return $this->belongsTo(SystemUser::class);
    }

    /**
     * @return BelongsTo<Site, $this>
     */
    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    /**
     * 有访问权限的用户，其访问级别在 pivot->access 中。
     *
     * @return BelongsToMany<DatabaseUser, $this>
     */
    public function users(): BelongsToMany
    {
        return $this->belongsToMany(DatabaseUser::class, 'database_grants')->withPivot('access')->withTimestamps()->orderBy('name');
    }

    /**
     * 通过其账户拥有该数据库的客户。
     */
    public function customer(): ?Customer
    {
        return $this->systemUser?->customer;
    }

    /**
     * "MySQL"、"MariaDB" 或 "PostgreSQL"。
     */
    public function serverLabel(): string
    {
        return app(DatabaseServers::class)->label($this->server);
    }

    /**
     * 使用某用户时 Laravel 针对该数据库的连接设置：driver、host、
     * port、database、username、password。
     *
     * @return array{driver: string, host: string, port: string, database: string, username: string, password: string}
     */
    public function connection(string $username, string $password): array
    {
        return [
            // MariaDB 也是如此：mysql 驱动适用于所有 Laravel 版本。
            'driver' => $this->server === DatabaseServers::POSTGRESQL ? 'pgsql' : 'mysql',
            'host' => '127.0.0.1',
            'port' => $this->server === DatabaseServers::POSTGRESQL ? '5432' : '3306',
            'database' => $this->name,
            'username' => $username,
            'password' => $password,
        ];
    }

    /**
     * 在浏览器中打开该数据库的工具。
     */
    public function managerLabel(): string
    {
        return $this->server === DatabaseServers::POSTGRESQL ? 'Adminer' : 'phpMyAdmin';
    }
}
