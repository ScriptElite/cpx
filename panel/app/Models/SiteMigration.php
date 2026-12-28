<?php

namespace App\Models;

use App\Support\Hostnames;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * 从其他面板迁移过来的账户：cPanel 归档，或通过 SSH 从旧服务器复制的
 * Plesk 订阅（在副本到达之前状态为 "pulling"）。它保留归档的读取内容
 * （read）、其中包含的内容（plan）、管理员选择的内容（options），以及
 * 每个站点的迁移结果（result）。在此过程中生成的密码（存储的密码本
 * 服务器无法使用的数据库用户、使用旧哈希的邮箱、新客户的邀请）以加密
 * 形式保存在 secrets 中，供报告使用。
 */
#[Fillable(['user_id', 'source', 'file', 'upload', 'name', 'size', 'status', 'plan', 'options', 'result', 'secrets', 'run', 'backup_key', 'customer_id', 'error', 'started_at', 'finished_at'])]
class SiteMigration extends Model
{
    /** 已读取，等待管理员做出选择。 */
    public const READY = 'ready';

    public const RUNNING = ['pulling', 'queued', 'converting', 'restoring'];

    protected $attributes = [
        'source' => 'cpanel',
        'status' => self::READY,
    ];

    protected $hidden = ['secrets'];

    protected function casts(): array
    {
        return [
            'plan' => 'array',
            'options' => 'array',
            'result' => 'array',
            'secrets' => 'encrypted:array',
            'size' => 'integer',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Customer, $this>
     */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * 站点在此归入的系统用户：管理员的选择；否则使用 cPanel 账户自身
     * 的名称，对于 Plesk 订阅则使用其主域名生成的简短名称（Plesk 生成
     * 的名称很长："shop.example_c2mbyoz2syf"）。
     */
    public function account(): string
    {
        if (($chosen = $this->options['account'] ?? null) !== null) {
            return (string) $chosen;
        }
        if (isset($this->options['sites'])) {
            // 在选择名称之前就已启动：使用归档中的名称。
            return (string) ($this->plan['user'] ?? '');
        }

        return $this->source === 'plesk'
            ? Hostnames::suggestUser((string) ($this->plan['main_domain'] ?? ''))
            : (string) ($this->plan['user'] ?? '');
    }

    public function isRunning(): bool
    {
        return in_array($this->status, self::RUNNING, true);
    }

    public function isFinished(): bool
    {
        return in_array($this->status, ['succeeded', 'partial', 'failed'], true);
    }

    /**
     * agent 所知的归档表示形式。
     *
     * @return array{file?: string, source?: string}
     */
    public function agentSource(): array
    {
        return $this->upload !== null ? ['source' => $this->upload] : ['file' => (string) $this->file];
    }
}
