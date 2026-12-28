<?php

namespace App\Models;

use App\Enums\CertificateStatus;
use App\Models\Concerns\OwnedThroughSite;
use App\Support\CertificateState;
use Database\Factories\CertificateFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['site_id', 'kind', 'name', 'source', 'domains', 'challenge', 'issuer', 'serial', 'fingerprint', 'not_before', 'not_after', 'auto_renew', 'status', 'last_error', 'renew_error', 'attempted_at', 'retry_at', 'issued_at'])]
class Certificate extends Model
{
    /** @use HasFactory<CertificateFactory> */
    use HasFactory;

    use OwnedThroughSite;

    public const LETS_ENCRYPT = 'letsencrypt';

    public const CUSTOM = 'custom';

    /** 证书显示为即将过期所提前的天数。 */
    public const WARN_DAYS = 14;

    protected $attributes = [
        'kind' => 'site',
        'domains' => '[]',
        'status' => 'issuing',
        'auto_renew' => true,
    ];

    protected function casts(): array
    {
        return [
            'domains' => 'array',
            'status' => CertificateStatus::class,
            'auto_renew' => 'boolean',
            'not_before' => 'datetime',
            'not_after' => 'datetime',
            'attempted_at' => 'datetime',
            'retry_at' => 'datetime',
            'issued_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Site, $this>
     */
    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    /**
     * 使用该证书的站点。
     *
     * @return HasMany<Site, $this>
     */
    public function users(): HasMany
    {
        return $this->hasMany(Site::class);
    }

    /**
     * 需要人工查看的证书：失败或等待 DNS 的申请、续期失败，以及即将
     * 过期或已过期的证书。
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function needsAttention(Builder $query): void
    {
        $query->where(fn (Builder $q) => $q
            ->whereIn('status', [CertificateStatus::Failed, CertificateStatus::WaitingDns])
            ->orWhereNotNull('renew_error')
            ->orWhere('not_after', '<=', now()->addDays(self::WARN_DAYS)));
    }

    /**
     * 正在使用（或申请中）且需要关注的证书数量；显示在菜单中
     * "SSL Certificates" 旁边。传入 $for 时，只统计该账户可见的证书。
     */
    public static function attentionCount(?User $for = null): int
    {
        return self::query()->needsAttention()
            ->when($for !== null, fn (Builder $q) => $q->visibleTo($for))
            ->where(fn (Builder $q) => $q->whereIn('kind', ['panel', 'mail'])->orWhereHas('users')->orWhereNull('not_after'))
            ->count();
    }

    public function isLetsEncrypt(): bool
    {
        return $this->source === self::LETS_ENCRYPT;
    }

    public function isWildcard(): bool
    {
        return collect($this->domains)->contains(fn ($d) => str_starts_with($d, '*.'));
    }

    /**
     * 文件已在服务器上后为 true（续期期间它们会保留）。
     */
    public function isInstalled(): bool
    {
        return $this->not_after !== null;
    }

    public function isExpired(): bool
    {
        return $this->not_after !== null && $this->not_after->isPast();
    }

    /**
     * 距过期的整天数，过期后为负数。
     */
    public function daysLeft(): ?int
    {
        return $this->not_after === null ? null : (int) floor(now()->diffInDays($this->not_after, false));
    }

    public function issuerLabel(): string
    {
        if ($this->issuer === null) {
            return $this->isLetsEncrypt() ? "Let's Encrypt" : __('Your own certificate');
        }

        return $this->isLetsEncrypt() && str_contains($this->issuer, "Let's Encrypt") ? "Let's Encrypt" : $this->issuer;
    }

    public function state(): CertificateState
    {
        return match (true) {
            $this->status === CertificateStatus::Issuing => new CertificateState($this->isInstalled() ? __('Renewing') : __('Getting'), 'info', busy: true),
            $this->isExpired() => new CertificateState(__('Expired'), 'crit'),
            $this->status === CertificateStatus::WaitingDns => new CertificateState(__('Waiting for DNS'), 'warn'),
            $this->status === CertificateStatus::Failed => new CertificateState(__('Could not get'), 'crit'),
            $this->renew_error !== null => new CertificateState(__('Could not renew'), 'warn'),
            $this->daysLeft() <= self::WARN_DAYS => new CertificateState(__(':days_left day left|:days_left days left', ['days_left' => $this->daysLeft()]), 'warn'),
            default => new CertificateState(__('Valid'), 'ok'),
        };
    }

    /**
     * 填入 agent 报告的已安装证书信息。
     *
     * @param  array<string, mixed>  $info
     */
    public function recordInstalled(array $info): void
    {
        $this->update([
            'issuer' => $info['issuer'] ?? null,
            'serial' => $info['serial'] ?? null,
            'fingerprint' => $info['fingerprint'] ?? null,
            'not_before' => $info['not_before'] ?? null,
            'not_after' => $info['not_after'] ?? null,
            'domains' => $info['names'] ?? $this->domains,
            'status' => CertificateStatus::Active,
            'last_error' => null,
            'renew_error' => null,
            'attempted_at' => now(),
            'issued_at' => now(),
        ]);
    }
}
