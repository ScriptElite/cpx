<?php

namespace App\Models;

use App\Services\Tuning\Labels;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * 根据优化建议更改（或将要更改、或已忽略）的设置。from_values 和
 * to_values 是存在差异的设置（参见 Targets），因此可以精确撤销该更改。
 * 没有关联用户的更改由自动级别完成。标签以与语言无关的形式存储
 * （"mb:4096"），并按读者的语言读取。
 */
#[Fillable(['unit', 'key', 'title', 'from_values', 'to_values', 'from_label', 'to_label', 'status', 'scheduled_for', 'applied_at',
    'watch_until', 'finished_at', 'baseline', 'note', 'user_id'])]
class TuningChange extends Model
{
    /** 生效中的更改的状态。 */
    public const IN_FORCE = ['watching', 'applied'];

    protected function casts(): array
    {
        return [
            'from_values' => 'array',
            'to_values' => 'array',
            'baseline' => 'array',
            'scheduled_for' => 'datetime',
            'applied_at' => 'datetime',
            'watch_until' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    /**
     * 标题，以历史遗留文本存储，按读者的语言显示。
     *
     * @return Attribute<string, never>
     */
    protected function title(): Attribute
    {
        return Attribute::get(fn (?string $value) => $value === null ? '' : __($value));
    }

    /**
     * @return Attribute<string, never>
     */
    protected function fromLabel(): Attribute
    {
        return Attribute::get(fn (?string $value) => Labels::read($value));
    }

    /**
     * @return Attribute<string, never>
     */
    protected function toLabel(): Attribute
    {
        return Attribute::get(fn (?string $value) => Labels::read($value));
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
