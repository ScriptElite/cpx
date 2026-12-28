<?php

namespace App\Livewire\Mail;

use App\Jobs\SetupMailServer;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Services\Agent\AgentUnavailableException;
use App\Services\Mail\MailSettings;

/**
 * 邮件服务器在电子邮件页面中的状态，以及它的设置按钮。
 */
trait ChecksMailServer
{
    /**
     * 状态为 ready、nohostname、missing、stopped、installing、
     * failed 或 offline 之一。
     *
     * @var array{state: string, error?: ?string, services?: array<string, bool>}
     */
    public array $server = ['state' => 'ready'];

    /**
     * 在邮件服务器安装期间轮询。
     */
    public function refreshServer(AgentClient $agent, MailSettings $settings): void
    {
        $setup = $settings->server();
        if (($setup['state'] ?? null) === 'installing') {
            $this->server = ['state' => 'installing'];

            return;
        }
        if ($settings->hostname() === null) {
            $this->server = ['state' => 'nohostname'];

            return;
        }
        try {
            $status = $agent->call('mail.status');
        } catch (AgentException $e) {
            $this->server = ['state' => 'offline', 'error' => $e instanceof AgentUnavailableException ? null : $e->reason];

            return;
        }
        $services = $status['services'] ?? [];
        $this->server = match (true) {
            ($setup['state'] ?? null) === 'failed' => ['state' => 'failed', 'error' => $setup['error'] ?? null],
            (bool) ($status['running'] ?? false) => ['state' => 'ready', 'services' => $services],
            (bool) ($status['configured'] ?? false) => ['state' => 'stopped', 'error' => $status['error'] ?? null, 'services' => $services],
            default => ['state' => 'missing'],
        };
    }

    /**
     * 在后台安装（或修复）邮件服务器。
     */
    public function setupServer(MailSettings $settings): void
    {
        if ($settings->hostname() === null) {
            $this->redirectRoute('mail.settings', navigate: true);

            return;
        }
        $settings->saveServer(['state' => 'installing', 'error' => null]);
        $this->server = ['state' => 'installing'];
        SetupMailServer::dispatch();
    }
}
