<?php

namespace App\Jobs;

use App\Models\Database;
use App\Services\Databases\Databases;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * 在“撤销”过期后从服务器删除已删除的数据库，若要求备份则先备份。
 */
class PurgeDatabase implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $backoff = 60;

    /** 大型数据库需要一段时间才能导出。 */
    public int $timeout = 7300;

    public function __construct(public int $databaseId) {}

    public function handle(Databases $databases): void
    {
        $database = Database::onlyTrashed()->find($this->databaseId);
        if ($database !== null) {
            $databases->purge($database);
        }
    }
}
