<?php

namespace App\Models;

use App\Support\DnsRecords;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['dns_zone_id', 'name', 'type', 'content', 'priority', 'ttl', 'proxied', 'cloudflare_id', 'cloudflare_hash', 'cloudflare_modified_at'])]
class DnsRecord extends Model
{
    protected function casts(): array
    {
        return ['priority' => 'integer', 'ttl' => 'integer', 'proxied' => 'boolean', 'cloudflare_modified_at' => 'datetime'];
    }

    /**
     * @return BelongsTo<DnsZone, $this>
     */
    public function zone(): BelongsTo
    {
        return $this->belongsTo(DnsZone::class, 'dns_zone_id');
    }

    /**
     * 按 agent 所期望的格式表示的内容：MX 和 SRV 会带上其优先级。
     */
    public function agentContent(): string
    {
        return in_array($this->type, DnsRecords::WITH_PRIORITY, true)
            ? ($this->priority ?? 0).' '.$this->content
            : $this->content;
    }

    /**
     * Cloudflare 代理可以承载的记录类型。
     */
    public const PROXIABLE = ['A', 'AAAA', 'CNAME'];

    public function canBeProxied(): bool
    {
        return in_array($this->type, self::PROXIABLE, true);
    }

    /**
     * 组成该记录的字段，用于快照和比较。
     *
     * @return array{name: string, type: string, content: string, priority: ?int, ttl: int}
     */
    public function toRecord(): array
    {
        return [
            'name' => $this->name,
            'type' => $this->type,
            'content' => $this->content,
            'priority' => $this->priority,
            'ttl' => $this->ttl,
        ];
    }
}
