<?php

namespace App\Console\Commands;

use App\Services\Sites\Uptime;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('cpx:uptime {--prune : Forget checks and outages older than 90 days}')]
#[Description('Open every site as a visitor would and tell the administrators when one stops answering')]
class CheckUptime extends Command
{
    public function handle(Uptime $uptime): int
    {
        if ($this->option('prune')) {
            $this->info(__(':count records deleted.', ['count' => $uptime->prune()]));

            return self::SUCCESS;
        }
        $r = $uptime->check();
        $this->info(__(':checked sites checked, :down went down, :up came back.', $r));

        return self::SUCCESS;
    }
}
