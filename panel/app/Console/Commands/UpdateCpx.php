<?php

namespace App\Console\Commands;

use App\Models\PanelUpdate;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Services\Updates\Updates;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * 从 SSH 更新：检查是否有更新的版本，像页面那样更新到该版本（或回退到
 * 上一个版本），并跟踪步骤直到运行结束。面板的队列 worker 负责创建备份
 * 并启动运行，因此它必须处于运行状态。
 */
#[Signature('cpx:update
    {--check : Only look for newer releases}
    {--rollback : Return to the previous release}
    {--target= : Install this version instead of the newest}
    {--yes : Do not ask to confirm}')]
#[Description('Update Cpx to its newest release, or return to the previous one')]
class UpdateCpx extends Command
{
    /** 跟踪运行结果的最长秒数。 */
    private const FOLLOW = 7200;

    public function handle(Updates $updates, AgentClient $agent): int
    {
        $status = $updates->check();
        if (is_string($status)) {
            $this->error($status);

            return self::FAILURE;
        }
        $this->line(($status['previous'] ?? '') !== '' ? __('Installed: Cpx :version (previous: :previous)', ['version' => $status['version'], 'previous' => $status['previous']]) : __('Installed: Cpx :version', ['version' => $status['version']]));
        $release = $updates->available($status);
        if ($this->option('check')) {
            $this->info($release ? __('Cpx :version is ready.', ['version' => $release['version']]) : __('Cpx is up to date.'));

            return self::SUCCESS;
        }

        $rollback = (bool) $this->option('rollback');
        $question = $rollback
            ? __('Return to Cpx :version?', ['version' => $status['previous'] ?? '?'])
            : __('Install Cpx :version?', ['version' => $this->option('target') ?: ($release['version'] ?? '?')]);
        if (! $this->option('yes') && ! $this->confirm($question, true)) {
            return self::FAILURE;
        }
        $result = $rollback ? $updates->rollback(null) : $updates->start(null, $this->option('target') ?: null);
        if (is_string($result)) {
            $this->error($result);

            return self::FAILURE;
        }

        return $this->follow($result, $updates, $agent);
    }

    private function follow(PanelUpdate $update, Updates $updates, AgentClient $agent): int
    {
        $this->line(__('Backing up the panel…'));
        $offset = 0;
        $deadline = time() + self::FOLLOW;
        while (time() < $deadline) {
            $update->refresh();
            if (in_array($update->status, ['queued', 'backing_up'], true)) {
                sleep(1);

                continue;
            }
            try {
                $chunk = (array) $agent->call('update.run.read', ['run' => $update->run, 'offset' => $offset]);
            } catch (AgentException) {
                // 代理会在更新期间重启。
                sleep(2);

                continue;
            }
            if (($chunk['data'] ?? '') !== '') {
                $this->output->write((string) $chunk['data']);
            }
            $offset = (int) ($chunk['offset'] ?? $offset);
            $more = $offset < (int) ($chunk['size'] ?? 0);
            if (! $update->isRunning() || (($chunk['done'] ?? false) && ! $more)) {
                $updates->reconcile();
                $update->refresh();
                if (! $update->isRunning()) {
                    break;
                }
            }
            if (! $more) {
                sleep(1);
            }
        }

        return match ($update->status) {
            'succeeded' => $this->done(__('Cpx :to_version is running.', ['to_version' => $update->to_version])),
            'rolled_back' => $this->failed(__('Cpx :to_version could not be installed; returned to :from_version: :error', ['to_version' => $update->to_version, 'from_version' => $update->from_version, 'error' => $update->error]), 2),
            default => $this->failed($update->isRunning() ? __('The update has not finished; follow it on the Updates page.') : __('Failed: :error', ['error' => $update->error]), 1),
        };
    }

    private function done(string $message): int
    {
        $this->info($message);

        return self::SUCCESS;
    }

    private function failed(string $message, int $code): int
    {
        $this->error($message);

        return $code;
    }
}
