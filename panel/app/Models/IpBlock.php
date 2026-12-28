<?php

namespace App\Models;

use App\Services\Monitor\IpBlocks;
use App\Services\Security\Fail2ban;
use App\Support\Locales;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * 服务器丢弃其全部流量的地址。定时封禁由 agent 自行结束；若有人
 * 提前解除，则设置 removed_at，其中 "ended" 说明解除方式（见迁移
 * 文件），removed_by 说明由谁解除。
 */
#[Fillable(['address', 'country', 'reason', 'site_id', 'kind', 'source', 'user_id', 'expires_at', 'removed_at', 'ended', 'removed_by'])]
class IpBlock extends Model
{
    /** 封禁结束后 History 保留记录的时间长度。 */
    public const KEEP_DAYS = 90;

    protected function casts(): array
    {
        return [
            'expires_at' => 'datetime',
            'removed_at' => 'datetime',
        ];
    }

    /**
     * 当前生效的封禁。
     *
     * @param  Builder<IpBlock>  $query
     */
    public function scopeActive(Builder $query): void
    {
        $query->whereNull('removed_at')->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()));
    }

    /**
     * 已结束的封禁：已解除或已到期（History）。
     *
     * @param  Builder<IpBlock>  $query
     */
    public function scopeEnded(Builder $query): void
    {
        $query->where(fn ($q) => $q->whereNotNull('removed_at')->orWhere('expires_at', '<=', now()));
    }

    public function isActive(): bool
    {
        return $this->removed_at === null && ($this->expires_at === null || $this->expires_at->isFuture());
    }

    /**
     * @return BelongsTo<Site, $this>
     */
    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function remover(): BelongsTo
    {
        return $this->belongsTo(User::class, 'removed_by');
    }

    /**
     * 封禁失效的时间；仍在生效时为 null。
     */
    public function endedAt(): ?Carbon
    {
        return $this->removed_at ?? ($this->expires_at?->isPast() ? $this->expires_at : null);
    }

    /**
     * 封禁的结束方式，用于 History。
     */
    public function endedLabel(): string
    {
        if ($this->removed_at === null) {
            return __('Expired');
        }

        return match ($this->ended) {
            'allowed' => __('Moved to the allowed list'),
            'replaced' => __('Duration changed'),
            'sync' => __('Lifted by Fail2ban'),
            'console' => __('Lifted from the server console'),
            default => $this->remover !== null ? __('Lifted by :name', ['name' => $this->remover->name]) : __('Lifted'),
        };
    }

    /**
     * 封禁设置的时长（分钟）；没有结束时间的封禁为 null。"Block again"
     * 会再次按此时长封禁。
     */
    public function minutes(): ?int
    {
        return $this->expires_at === null ? null : max(1, (int) round($this->created_at->diffInSeconds($this->expires_at) / 60));
    }

    /**
     * 封禁设置的时长，若为时长选项之一则用其文字表示："24 hours"、
     * "7 days"、"46 min"、"Permanent"。
     */
    public function durationLabel(): string
    {
        $min = $this->minutes();

        return match (true) {
            $min === null => __('Permanent'),
            isset(IpBlocks::DURATIONS[$min]) => Locales::label(IpBlocks::DURATIONS[$min]),
            $min < 60 => __(':m min', ['m' => $min]),
            $min < 1440 && $min % 60 > 0 => __(':h h :m min', ['h' => intdiv($min, 60), 'm' => $min % 60]),
            $min < 1440 => __(':h h', ['h' => intdiv($min, 60)]),
            $min % 1440 >= 60 => __(':d d :h h', ['d' => intdiv($min, 1440), 'h' => intdiv($min % 1440, 60)]),
            default => __(':d day|:d days', ['d' => intdiv($min, 1440)]),
        };
    }

    /**
     * 封禁所封闭的范围，用于列表：整个服务器（有对应站点时显示为该
     * 站点），或 Fail2ban 封禁所涵盖的单个服务。
     */
    public function reach(): string
    {
        if ($this->source === 'fail2ban') {
            return match ($this->kind) {
                'sshd' => __('SSH port only'),
                'cpx-panel' => __('Panel port only'),
                'dovecot', 'postfix-sasl' => __('Mail ports only'),
                'cpx-webmail' => __('Web ports only'),
                default => __('Whole server'),
            };
        }

        return $this->site->domain ?? __('Whole server');
    }

    /**
     * 显示封禁原因。Fail2ban 的原因按当前语言重新生成，
     * 避免早期同步时保存的英文或其他语言一直留在列表中。
     */
    public function reasonLabel(): string
    {
        if ($this->source === 'fail2ban') {
            return __('Fail2ban: too many failed attempts for :name', ['name' => Fail2ban::jailLabel($this->kind)]);
        }

        return (string) $this->reason;
    }

    /**
     * 封禁者，用于列表。
     */
    public function byLabel(): string
    {
        return match ($this->source) {
            'ai' => 'AI',
            'api' => 'API',
            'fail2ban' => 'Fail2ban',
            default => $this->user->name ?? 'Panel',
        };
    }
}
