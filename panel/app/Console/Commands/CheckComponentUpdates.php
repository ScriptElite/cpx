<?php

namespace App\Console\Commands;

use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Services\Components\Components;
use App\Services\Mail\MailSettings;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * 由调度器运行：刷新软件包列表，使“软件管理”页面显示哪些组件有可用更新。
 * 不会安装任何内容。
 */
#[Signature('cpx:components-check')]
#[Description('Check installed software for available updates')]
class CheckComponentUpdates extends Command
{
    public function handle(AgentClient $agent, Components $components, MailSettings $mail): int
    {
        try {
            $agent->call('component.check', [], 300);
            $mail->checkWebmailUpdate($agent);
        } catch (AgentException $e) {
            $this->warn('Agent: '.$e->getMessage());

            return self::FAILURE;
        }
        $updates = collect($components->statuses() ?? [])->filter(fn ($c) => ($c['latest'] ?? null) !== null)->keys();
        $this->info($updates->isEmpty() ? __('No updates.') : __('Updates available: :implode', ['implode' => $updates->implode(', ')]));

        return self::SUCCESS;
    }
}
