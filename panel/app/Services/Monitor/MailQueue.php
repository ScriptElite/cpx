<?php

namespace App\Services\Monitor;

use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;

/**
 * Postfix 的队列：按发件域统计等待投递的邮件。
 */
class MailQueue
{
    public function __construct(private readonly AgentClient $agent) {}

    /**
     * @return array<string, mixed>
     *
     * @throws AgentException
     */
    public function get(): array
    {
        return (array) $this->agent->call('mail.queue', [], 10);
    }

    /**
     * 立即重试所有延迟投递的邮件。
     *
     * @throws AgentException
     */
    public function flush(): void
    {
        $this->agent->call('mail.queue.flush', [], 30);
    }

    /**
     * 挂起某个发件域的队列邮件；返回挂起的数量。
     *
     * @throws AgentException
     */
    public function hold(string $domain): int
    {
        return (int) ($this->agent->call('mail.queue.hold', ['domain' => $domain], 30)['messages'] ?? 0);
    }

    /**
     * 释放某个发件域被挂起的邮件；返回释放的数量。
     *
     * @throws AgentException
     */
    public function release(string $domain): int
    {
        return (int) ($this->agent->call('mail.queue.release', ['domain' => $domain], 30)['messages'] ?? 0);
    }
}
