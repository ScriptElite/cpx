<?php

namespace App\Console\Commands;

use App\Enums\SiteStatus;
use App\Models\Site;
use App\Services\Agent\AgentException;
use App\Services\Files\FileManager;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * 由调度器运行：清空每个站点回收站中存放时间超过
 * FileManager::TRASH_DAYS 的条目，包括无人访问的站点。
 */
#[Signature('cpx:files-trash')]
#[Description('Remove old entries from the file manager trash of every site')]
class PurgeFileTrash extends Command
{
    public function handle(FileManager $files): int
    {
        $removed = 0;
        $failed = 0;
        foreach (Site::with('systemUser')->where('status', SiteStatus::Active)->lazyById() as $site) {
            try {
                $removed += (int) ($files->call($site, 'trash.purge', ['days' => FileManager::TRASH_DAYS])['deleted'] ?? 0);
            } catch (AgentException $e) {
                $failed++;
                $this->warn($site->domain.': '.$e->getMessage());
            }
        }
        $this->info(__(':removed item deleted from the trash.|:removed items deleted from the trash.', ['removed' => $removed]));

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
