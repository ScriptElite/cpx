<?php

namespace App\Console\Commands;

use App\Services\Files\WebTerminal;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * 由调度器每分钟运行：根据代理提供的已结束会话列表，记录那些页面未报告
 * 结束的 SSH 终端会话（标签页被关闭、电脑休眠等）。
 */
#[Signature('cpx:terminal-sessions')]
#[Description('Log the end of browser terminal sessions')]
class LogTerminalSessions extends Command
{
    public function handle(WebTerminal $terminal): int
    {
        $this->info('Logged '.$terminal->sweep().' ended terminal sessions.');

        return self::SUCCESS;
    }
}
