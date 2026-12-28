<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * 管理员连接的 Cloudflare API 令牌。DNS 位于 Cloudflare 的区域会用它
 * 写入 Cloudflare；令牌加密存储，且不再显示。
 */
#[Hidden(['token'])]
#[Fillable(['name', 'token', 'account_id', 'account_name', 'zones_count', 'checks', 'status', 'last_error', 'checked_at'])]
class CloudflareAccount extends Model
{
    public const OK = 'ok';

    public const INVALID = 'invalid';

    /** 检查所关注的项目及其名称。 */
    public const CHECKS = [
        'dns' => 'DNS',
        'ssl' => 'SSL mode',
        'create' => 'Adding domains',
    ];

    protected function casts(): array
    {
        return [
            'token' => 'encrypted',
            'zones_count' => 'integer',
            'checks' => 'array',
            'checked_at' => 'datetime',
        ];
    }

    /**
     * @return HasMany<DnsZone, $this>
     */
    public function zones(): HasMany
    {
        return $this->hasMany(DnsZone::class);
    }

    /**
     * 此处给定的名称；当与 Cloudflare 的账户名不同时，附带 Cloudflare
     * 的账户名。
     */
    public function label(): string
    {
        return $this->account_name !== null && $this->account_name !== $this->name ? $this->name.' ('.$this->account_name.')' : $this->name;
    }

    /**
     * 检测到的该令牌可执行操作的名称。
     *
     * @return list<string>
     */
    public function abilities(): array
    {
        return array_values(array_map(fn ($k) => __(self::CHECKS[$k]), array_keys(array_filter($this->checks ?? []))));
    }
}
