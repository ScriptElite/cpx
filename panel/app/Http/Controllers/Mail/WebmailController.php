<?php

namespace App\Http\Controllers\Mail;

use App\Enums\MailDomainStatus;
use App\Http\Controllers\Controller;
use App\Models\Mailbox;
use App\Models\MailDomain;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Services\Mail\MailSettings;
use Illuminate\Http\RedirectResponse;

/**
 * 无需密码即可在 webmail 中打开邮箱：agent 发放一个有效期为
 * 一次性登录链接（一分钟内有效）。
 */
class WebmailController extends Controller
{
    public function __invoke(Mailbox $mailbox, AgentClient $agent, MailSettings $settings): RedirectResponse
    {
        $user = auth()->user();
        $domain = MailDomain::visibleTo($user)->find($mailbox->mail_domain_id);
        abort_if($domain === null || ! $user->allows('mail'), 404);
        if ($domain->site?->isSuspended()) {
            return $this->fail($mailbox, __('The account is suspended; webmail cannot be opened.'));
        }
        if ($settings->webmailUrl() === null || $domain->status === MailDomainStatus::Deleting) {
            return $this->fail($mailbox, __('Webmail is off. You can turn it on in Email settings.'));
        }

        try {
            $login = $agent->call('mail.webmail.login', ['address' => $mailbox->address()], config('cpx.agent.job_timeout'));
        } catch (AgentException $e) {
            return $this->fail($mailbox, __('Could not sign in to webmail: :reason', ['reason' => $e->reason]));
        }

        return redirect()->away($login['url']);
    }

    private function fail(Mailbox $mailbox, string $message): RedirectResponse
    {
        return redirect()->route('mail.show', $mailbox->mail_domain_id)->with('toast', $message);
    }
}
