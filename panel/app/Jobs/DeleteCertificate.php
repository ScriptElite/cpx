<?php

namespace App\Jobs;

use App\Models\Certificate;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * 将已无站点使用的证书从服务器和面板中删除。在替换后延迟入队，
 * 以便“撤销”能把它恢复回来。
 */
class DeleteCertificate implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $backoff = 60;

    public function __construct(public Certificate $certificate) {}

    public function handle(AgentClient $agent): void
    {
        $certificate = Certificate::find($this->certificate->id);
        if ($certificate === null || $certificate->users()->exists()) {
            return;
        }
        try {
            $agent->call('ssl.delete', ['name' => $certificate->name], config('cpx.agent.job_timeout'));
        } catch (AgentException $e) {
            if ($e->getCode() === AgentException::INVALID_PARAMS) {
                // 服务器上仍有 vhost 在使用它；保持不动。
                return;
            }
            throw $e;
        }
        $certificate->delete();
    }
}
