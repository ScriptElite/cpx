<?php

namespace App\Services\Mail;

use App\Jobs\SyncMailDomain;
use App\Models\SystemUser;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;

/**
 * 每个站点的系统用户可以用哪些域名发送邮件：其站点的名称、
 * 别名、子域名和被重定向的域名，以及它们的邮件域。
 * agent 拒绝这些用户使用 sendmail（PHP 的 mail()），因此站点只能
 * 使用邮箱登录发送，并防止托管域名在没有登录的情况下被用作发件人：
 * 任何客户都不能借本服务器的 SPF 和 DKIM，以另一客户的域名
 * 发送。
 */
class MailSenders
{
    public function __construct(private AgentClient $agent, private MailSettings $settings) {}

    /**
     * 每个系统用户及其域名；没有站点的用户只能以自身名义
     * 发送。
     *
     * @return array<string, list<string>>
     */
    public function logins(): array
    {
        $logins = [];
        SystemUser::with('sites.subdomains', 'sites.redirects', 'sites.mailDomain')->orderBy('name')->each(function (SystemUser $user) use (&$logins) {
            if ($user->name === 'root') {
                return;
            }
            $domains = [];
            foreach ($user->sites as $site) {
                $domains = [...$domains, ...$site->hostnames()];
                if ($site->mailDomain !== null) {
                    $domains[] = $site->mailDomain->name;
                }
            }
            $domains = array_values(array_unique(array_map('strtolower', $domains)));
            sort($domains);
            $logins[$user->name] = $domains;
        });

        return $logins;
    }

    /**
     * 把限制发送给 agent。邮件服务器尚未搭建时为 false：
     * 搭建时会发送它们。
     *
     * @throws AgentException
     */
    public function sync(): bool
    {
        if (! $this->settings->isSetUp()) {
            return false;
        }
        try {
            $this->agent->call('mail.senders.apply', ['logins' => (object) $this->logins()], config('cpx.agent.job_timeout'));
        } catch (AgentException $e) {
            if ($e->getCode() === SyncMailDomain::NOT_SET_UP) {
                return false;
            }
            throw $e;
        }

        return true;
    }
}
