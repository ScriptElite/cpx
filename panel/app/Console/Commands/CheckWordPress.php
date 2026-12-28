<?php

namespace App\Console\Commands;

use App\Models\WordPressInstall;
use App\Services\Sites\WordPressSites;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * 由调度器运行：重新读取每个受管理的 WordPress，使站点页面无需有人打开
 * 也能显示待处理的更新。不会执行任何更新。
 */
#[Signature('cpx:wordpress-check')]
#[Description('Check managed WordPress sites for updates')]
class CheckWordPress extends Command
{
    public function handle(WordPressSites $wordpress): int
    {
        $failed = 0;
        WordPressInstall::with('site.systemUser')->where('status', WordPressInstall::ACTIVE)->each(function (WordPressInstall $install) use ($wordpress, &$failed) {
            if ($install->hasRunningOperation()) {
                return;
            }
            $error = $wordpress->refresh($install);
            if ($error !== null) {
                $failed++;
                $this->warn($install->site->domain.': '.$error);
            }
        });

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
