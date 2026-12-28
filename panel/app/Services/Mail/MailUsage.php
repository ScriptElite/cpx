<?php

namespace App\Services\Mail;

use App\Models\MailDomain;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;

/**
 * 向 agent 询问某个域名的每个邮箱占用了多少邮件。
 */
class MailUsage
{
    /** 早于此时长的用量不会再次询问，单位为秒。 */
    public const FRESH_SECONDS = 300;

    public function __construct(private readonly AgentClient $agent) {}

    /**
     * 刷新该域名的邮箱用量；agent 无法应答时为 false。
     */
    public function refresh(MailDomain $domain, bool $onlyStale = false): bool
    {
        $mailboxes = $domain->mailboxes()->get();
        if ($mailboxes->isEmpty()) {
            return true;
        }
        if ($onlyStale && $mailboxes->every(fn ($m) => $m->usage_at?->gt(now()->subSeconds(self::FRESH_SECONDS)))) {
            return true;
        }
        try {
            $result = $this->agent->call('mail.usage', ['domain' => $domain->name]);
        } catch (AgentException) {
            return false;
        }
        foreach ($mailboxes as $mailbox) {
            $mailbox->forceFill([
                'usage_bytes' => (int) ($result['mailboxes'][$mailbox->name] ?? 0),
                'usage_at' => now(),
            ])->saveQuietly();
        }

        return true;
    }
}
