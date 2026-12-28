<?php

namespace App\Console\Commands;

use App\Services\Agent\AgentException;
use App\Services\Audit\AuditLog;
use App\Services\Monitor\MonitorException;
use App\Services\Security\CountryBlocks;
use App\Support\Countries;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Route;

/**
 * 从服务器控制台解除所有国家/地区封锁：`sudo cpx
 * firewall countries off`，供身处被封国家/地区、无法访问面板的管理员使用。
 * 封锁范围会保留以供下次封锁；逐个封锁的地址不受影响。
 */
#[Signature('cpx:countries-off {--json : Print the result as JSON (cpx firewall countries off)}')]
#[Description('Lift the block on every blocked country')]
class CountriesOff extends Command
{
    public function handle(CountryBlocks $countries): int
    {
        try {
            $lifted = $countries->off();
        } catch (AgentException|MonitorException $e) {
            $message = __('The country blocks could not be lifted: :reason', ['reason' => $e instanceof AgentException ? $e->forPeople() : $e->getMessage()]);
            if ($this->option('json')) {
                $this->line((string) json_encode(['error' => $message], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
            } else {
                $this->components->error($message);
            }

            return self::FAILURE;
        }
        $names = array_map(Countries::name(...), $lifted);
        if ($lifted !== []) {
            AuditLog::record(trans_choice('The block on :count country was lifted from the server console: :countries.|The blocks on :count countries were lifted from the server console: :countries.', count($lifted), ['count' => count($lifted), 'countries' => implode(', ', $names)]), null, 'system',
                ['actor' => __('Server console'), 'section' => __('Security'), 'url' => Route::has('security.blocks') ? route('security.blocks', ['tab' => 'countries'], false) : null]);
        }

        if ($this->option('json')) {
            $this->line((string) json_encode(['lifted' => $lifted, 'names' => $names], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

            return self::SUCCESS;
        }
        if ($lifted === []) {
            $this->components->info(__('No country is blocked.'));

            return self::SUCCESS;
        }
        $this->components->info(trans_choice(':count country was unblocked.|:count countries were unblocked.', count($lifted), ['count' => count($lifted)]));
        $this->line('  '.implode(', ', $names));

        return self::SUCCESS;
    }
}
