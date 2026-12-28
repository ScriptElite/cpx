<?php

use App\Models\Setting;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /** 面板地址改为英文之前，安装向导各步骤的别名。 */
    private const STEPS = [
        'sunucu' => 'server', 'ad-sunuculari' => 'nameservers', 'bildirimler' => 'notifications',
        'guvenlik' => 'firewall', 'varsayilanlar' => 'defaults', 'yedekler' => 'backups',
    ];

    /**
     * 已完成或跳过的步骤在新别名下保留其状态。
     */
    public function up(): void
    {
        $this->rename(self::STEPS);
    }

    public function down(): void
    {
        $this->rename(array_flip(self::STEPS));
    }

    /**
     * @param  array<string, string>  $names
     */
    private function rename(array $names): void
    {
        $progress = Setting::get('setup.wizard');
        if (! is_array($progress) || ! is_array($progress['steps'] ?? null)) {
            return;
        }
        $steps = [];
        foreach ($progress['steps'] as $step => $state) {
            $steps[$names[$step] ?? $step] = $state;
        }
        $progress['steps'] = $steps;
        Setting::put('setup.wizard', $progress);
    }
};
