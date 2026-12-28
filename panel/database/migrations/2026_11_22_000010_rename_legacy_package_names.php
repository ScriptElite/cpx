<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * 面板改用中文和英文之前，预制套餐是以旧语言（历史遗留文本）名称写入的。
 * 将这些行重命名为面板翻译后的名称，并保留其限制及使用它们的客户。
 *
 * 注意：下方用于匹配旧数据的键名属于历史数据，必须保留原有取值。
 */
return new class extends Migration
{
    /** @var array<string, string> 旧名称 => 面板现在使用的名称 */
    private const RENAMES = [
        "Ba\u{015F}lang\u{0131}\u{00E7}" => 'Starter',
        'Profesyonel' => 'Professional',
        'Kurumsal' => 'Business',
    ];

    public function up(): void
    {
        foreach (self::RENAMES as $old => $new) {
            // 已使用新名称的套餐优先；保留旧行，而不是破坏
            // 唯一索引。
            if (DB::table('packages')->where('name', $new)->exists()) {
                continue;
            }
            DB::table('packages')->where('name', $old)->update(['name' => $new, 'updated_at' => now()]);
        }
    }

    public function down(): void
    {
        // 单向迁移：此后管理员可能已重命名过这些套餐。
    }
};
