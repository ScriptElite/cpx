<?php

namespace App\Console\Commands;

use App\Services\Sites\CronJobs;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('cpx:cron-history')]
#[Description("Read each scheduled task's last run from the server")]
class CronHistory extends Command
{
    public function handle(CronJobs $jobs): int
    {
        $this->info(__(':refresh_history task updated.|:refresh_history tasks updated.', ['refresh_history' => $jobs->refreshHistory()]));

        return self::SUCCESS;
    }
}
