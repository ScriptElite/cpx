<?php

namespace App\Livewire\Setup;

use App\Jobs\SetupDnsServer;
use App\Models\Certificate;
use App\Models\DnsZone;
use App\Models\Setting;
use App\Models\Site;
use App\Models\SystemUser;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Services\Backups\BackupSettings;
use App\Services\Components\Components;
use App\Services\Dns\DnsSettings;
use App\Services\Dns\NameserverIps;
use App\Services\Dns\Zones;
use App\Services\Monitor\MonitorException;
use App\Services\Php\PhpVersions;
use App\Services\Security\Firewall;
use App\Services\Security\Ssh;
use App\Services\Settings\Notifications;
use App\Services\Settings\OutgoingMail;
use App\Services\Settings\PanelSettings;
use App\Services\Setup\FirstRun;
use App\Services\Sites\SiteCreator;
use App\Services\Sites\SiteDomains;
use App\Services\Ssl\Certificates;
use App\Services\Updates\Updates;
use App\Support\DnsRecords;
use App\Support\Hostnames;
use App\Support\Locales;
use Illuminate\Contracts\View\View;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * 安装向导：新的主机服务器在第一个站点之前需要什么，
 * 一步一步来。每一步都通过与它对应的设置页面（设置、DNS、安全、备份）
 * 相同的服务来保存，也可以跳过；摘要会列出剩余项，
 * “概览”在向导完成之前也会如此。
 */
#[Layout('components.layouts.setup')]
#[Title('Setup wizard · Cpx')]
class SetupWizard extends Component
{
    #[Url(as: 'step', except: 'server')]
    public string $step = 'server';

    // 服务器
    public string $hostname = '';

    public string $ipv4 = '';

    public string $ipv6 = '';

    public string $timezone = '';

    public string $locale = '';

    // 名称服务器
    public string $domain = '';

    public string $ns1 = '';

    public string $ns2 = '';

    // 留空表示服务器的 IPv4 地址。
    public string $ns1Ip = '';

    public string $ns2Ip = '';

    public bool $installDns = true;

    public bool $createZone = true;

    // 将该域名作为独立的站点（站点），归管理员所有。
    public bool $createSite = true;

    // 面板地址：服务器名称、独立名称，或仅 IP
    // 地址和端口。
    public string $panelMode = 'hostname';

    public string $panelHostname = '';

    public bool $issueCertificate = true;

    // 通知
    public string $emails = '';

    // 默认值
    public string $webStack = Site::NGINX;

    public string $phpVersion = '';

    public string $channel = 'stable';

    // 备份
    public bool $backups = true;

    public string $backupTime = '03:00';

    /** @var array{ipv4: list<string>, ipv6: list<string>} */
    public array $detected = ['ipv4' => [], 'ipv6' => []];

    public function mount(FirstRun $firstRun, PanelSettings $settings, DnsSettings $dns): void
    {
        if (! array_key_exists($this->step, FirstRun::STEPS) && $this->step !== 'summary') {
            $this->step = 'server';
        }
        $firstRun->start();

        try {
            $server = $settings->server();
            $this->hostname = (string) ($server['hostname'] ?? '');
            $found = (array) app(AgentClient::class)->call('system.addresses');
            $this->detected = ['ipv4' => array_values($found['ipv4'] ?? []), 'ipv6' => array_values($found['ipv6'] ?? [])];
        } catch (AgentException) {
            // 字段仍然可用；该步骤会提示 agent 离线。
        }
        $this->hostname = (string) (Setting::get('server.hostname') ?: $this->hostname);
        $this->ipv4 = (string) ($dns->ipv4() ?? ($this->detected['ipv4'][0] ?? ''));
        $this->ipv6 = (string) ($dns->ipv6() ?? ($this->detected['ipv6'][0] ?? ''));
        $this->timezone = $settings->timezone();
        $this->locale = $settings->locale();

        $this->domain = (string) Setting::get('setup.domain', $this->guessDomain());
        $nameservers = $dns->nameservers();
        $this->ns1 = $nameservers[0] ?? ($this->domain !== '' ? 'ns1.'.$this->domain : '');
        $this->ns2 = $nameservers[1] ?? ($this->domain !== '' ? 'ns2.'.$this->domain : '');
        $ips = $dns->nameserverIps();
        $this->ns1Ip = (string) ($ips[$this->ns1] ?? '');
        $this->ns2Ip = (string) ($ips[$this->ns2] ?? '');
        $dnsState = Setting::get('dns.server', [])['state'] ?? null;
        $this->installDns = $dnsState !== 'ready';
        $this->createZone = $this->domain === '' || ! DnsZone::where('name', $this->domain)->exists();
        $this->createSite = $this->siteWanted();

        $saved = (string) Setting::get('panel.hostname', '');
        // 面板步骤保存后没有名称，表示仅使用 IP 地址和端口。
        $ipOnly = $saved === '' && ($firstRun->progress()['steps']['panel'] ?? null) === 'done';
        $this->panelMode = $ipOnly ? 'ip' : ($saved === '' || $saved === $this->hostname ? 'hostname' : 'custom');
        $this->panelHostname = $this->panelMode === 'custom' ? $saved : '';

        $saved = app(Notifications::class)->settings()['emails'];
        $this->emails = implode(', ', $saved !== [] ? $saved : [auth()->user()->email]);

        $this->webStack = app(Components::class)->defaultStack();
        $this->phpVersion = (string) app(PhpVersions::class)->default();
        $this->channel = app(Updates::class)->channel();

        $schedule = app(BackupSettings::class)->schedule();
        $this->backups = (bool) $schedule['enabled'];
        $this->backupTime = (string) $schedule['time'];
    }

    public function go(string $step): void
    {
        if (array_key_exists($step, FirstRun::STEPS) || $step === 'summary') {
            $this->resetValidation();
            $this->step = $step;
        }
    }

    public function back(): void
    {
        $slugs = [...array_keys(FirstRun::STEPS), 'summary'];
        $at = array_search($this->step, $slugs, true);
        $this->go($slugs[max(0, (int) $at - 1)]);
    }

    /**
     * 跳过该步骤；在摘要中它仍显示为未完成。
     */
    public function skip(FirstRun $firstRun): void
    {
        $firstRun->mark($this->step, 'skipped');
        $this->next();
    }

    public function save(FirstRun $firstRun): void
    {
        $saved = match ($this->step) {
            'server' => $this->saveServer(),
            'nameservers' => $this->saveNameservers(),
            'panel' => $this->savePanel(),
            'notifications' => $this->saveNotifications(),
            'firewall' => $this->saveFirewall(),
            'defaults' => $this->saveDefaults(),
            'backups' => $this->saveBackups(),
            default => false,
        };
        if (! $saved) {
            return;
        }
        $firstRun->mark($this->step, 'done');
        $this->next();
    }

    public function finish(FirstRun $firstRun): void
    {
        $firstRun->complete();
        session()->flash('toast', __('Setup is finished. You can open the wizard again under Settings → Setup wizard.'));
        $this->redirect(route('dashboard'));
    }

    private function saveServer(): bool
    {
        $settings = app(PanelSettings::class);
        $this->hostname = strtolower(trim($this->hostname));
        $this->ipv4 = trim($this->ipv4);
        $this->ipv6 = trim($this->ipv6);
        $this->validate([
            'hostname' => ['required', 'max:253', 'regex:/^(?=.{1,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)(\.[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)+$/'],
            'ipv4' => ['required', 'ipv4'],
            'ipv6' => ['nullable', 'ipv6'],
            'timezone' => ['required', 'string', 'max:64', fn ($attr, $value, $fail) => in_array($value, timezone_identifiers_list(), true) ? null : $fail(__('Choose a time zone from the list.'))],
            'locale' => ['required', Rule::in(array_keys(Locales::all()))],
        ], [
            'hostname.regex' => __('Enter a full server name, for example srv1.example.com. Mail and the reverse DNS (PTR) record need a full name with dots.'),
        ], ['hostname' => __('server name'), 'ipv4' => __('IPv4 address'), 'ipv6' => __('IPv6 address'), 'timezone' => __('time zone'), 'locale' => __('language')]);

        try {
            if ($this->hostname !== (string) ($settings->server()['hostname'] ?? '')) {
                $settings->setHostname($this->hostname);
            } else {
                Setting::put('server.hostname', $this->hostname);
            }
            if ($this->timezone !== $settings->timezone()) {
                $settings->setTimezone($this->timezone);
            }
        } catch (AgentException $e) {
            $this->addError('hostname', __('The server setting could not be applied: :reason', ['reason' => $e->reason]));

            return false;
        }
        app(DnsSettings::class)->save(['ipv4' => $this->ipv4, 'ipv6' => $this->ipv6 ?: null]);
        if ($this->locale !== $settings->locale()) {
            $settings->setLocale($this->locale);
            Locales::apply(Locales::forUser(auth()->user()));
        }
        // 在名称服务器步骤保存之前，其建议会跟随
        // 服务器名称。
        $guess = $this->guessDomain();
        if (Setting::get('setup.domain') === null && $guess !== '' && $guess !== $this->domain) {
            $old = $this->domain;
            $follows = fn (string $value, string $label) => $value === '' || ($old !== '' && $value === $label.'.'.$old);
            $this->ns1 = $follows($this->ns1, 'ns1') ? 'ns1.'.$guess : $this->ns1;
            $this->ns2 = $follows($this->ns2, 'ns2') ? 'ns2.'.$guess : $this->ns2;
            $this->domain = $guess;
            $this->createZone = ! DnsZone::where('name', $guess)->exists();
            $this->createSite = $this->siteWanted();
        }

        return true;
    }

    private function saveNameservers(): bool
    {
        $this->domain = Hostnames::normalize($this->domain);
        $this->ns1 = rtrim(mb_strtolower(trim($this->ns1)), '.');
        $this->ns2 = rtrim(mb_strtolower(trim($this->ns2)), '.');
        $this->ns1Ip = trim($this->ns1Ip);
        $this->ns2Ip = trim($this->ns2Ip);
        $this->validate([
            'domain' => ['required', fn ($attr, $value, $fail) => Hostnames::isValidDomain($value) ? null : $fail(__('Enter a valid domain, for example example.com.'))],
            'ns1' => ['required', 'different:ns2', fn ($attr, $value, $fail) => $this->validNameserver($value) ? null : $fail(__('Enter the full name, for example ns1.example.com.'))],
            'ns2' => ['required', fn ($attr, $value, $fail) => $this->validNameserver($value) ? null : $fail(__('Enter the full name, for example ns2.example.com.'))],
            'ns1Ip' => ['nullable', 'ipv4'],
            'ns2Ip' => ['nullable', 'ipv4'],
        ], ['ns1.different' => __('The two name servers must have different names.')], ['domain' => __('domain'), 'ns1' => __('1st name server'), 'ns2' => __('2nd name server'), 'ns1Ip' => __('1st name server\'s IP address'), 'ns2Ip' => __('2nd name server\'s IP address')]);
        $site = $this->createSite ? $this->siteProblem() : null;
        if ($site !== null) {
            $this->addError('createSite', $site);

            return false;
        }

        $dns = app(DnsSettings::class);
        $dns->save(['nameservers' => [$this->ns1, $this->ns2]]);
        Setting::put('setup.domain', $this->domain);
        // 同时移动先前创建的区域中名称服务器的 A 记录。
        app(NameserverIps::class)->save([$this->ns1 => $this->ns1Ip, $this->ns2 => $this->ns2Ip]);

        $state = Setting::get('dns.server', [])['state'] ?? null;
        if ($this->installDns && ! in_array($state, ['ready', 'installing'], true)) {
            Setting::put('dns.server', ['state' => 'installing', 'at' => now()->toIso8601String()]);
            SetupDnsServer::dispatch();
        }
        if ($this->createZone && ! DnsZone::where('name', $this->domain)->exists()) {
            app(Zones::class)->create($this->domain);
        }
        if (($zone = DnsZone::where('name', $this->domain)->first()) !== null) {
            $this->addAddress($zone, $this->hostname);
        }
        if ($this->createSite && ! Site::where('domain', $this->domain)->exists()) {
            // 类似带建议的“添加站点”；上面创建的
            // 区域会成为该站点的区域。
            $php = (string) app(PhpVersions::class)->default();
            app(SiteCreator::class)->create($this->domain, Hostnames::suggestUser($this->domain), $php, true, null, null);
        }

        return true;
    }

    /**
     * 该步骤是否建议将域名作为站点：站点已存在时不建议，
     * 域名是服务器自己的名称（面板可能会使用）时
     * 也不建议。
     */
    private function siteWanted(): bool
    {
        return $this->domain === '' || (! Site::where('domain', $this->domain)->exists() && $this->domain !== strtolower($this->hostname));
    }

    /**
     * 域名当前不能成为站点的原因，或 null。
     */
    private function siteProblem(): ?string
    {
        if (Site::where('domain', $this->domain)->exists()) {
            return null;
        }
        if (app(SiteDomains::class)->siteFor($this->domain) !== null) {
            return __('This domain is used by another site; turn off creating the site.');
        }
        if ($this->domain === Setting::get('panel.hostname') || $this->domain === Setting::get('mail.hostname')) {
            return __('This is the name of the panel or the mail server; turn off creating the site.');
        }
        $account = SystemUser::where('name', Hostnames::suggestUser($this->domain))->first();
        if ($account?->customer_id !== null) {
            return __('The system user for this domain belongs to a customer; add the site from Sites.');
        }
        if ((app(PhpVersions::class)->installed() ?? []) === []) {
            return __('PHP is not installed on the server; turn off creating the site, or first install a version from Services → PHP versions.');
        }

        return null;
    }

    private function savePanel(): bool
    {
        $this->validate(['panelMode' => ['required', Rule::in(['hostname', 'custom', 'ip'])]]);
        if ($this->panelMode === 'ip') {
            // https://<IP>:<port> 仍可正常工作；没有名称，就没有 Let's Encrypt。
            Setting::put('panel.hostname', null);

            return true;
        }
        $name = $this->panelMode === 'hostname' ? $this->serverName() : Hostnames::normalize($this->panelHostname);
        if ($this->panelMode === 'custom') {
            $this->panelHostname = $name;
        }
        $problem = match (true) {
            $this->panelMode === 'custom' && $name === '' => __('Enter a name for the panel, for example admin.example.com.'),
            $this->panelMode === 'hostname' && ! Hostnames::isValidDomain($name) => __('The server\'s name is not a full dotted name. Enter the full name in the Server step, or choose another option.'),
            ! Hostnames::isValidDomain($name) => __('Enter a valid name, for example panel.example.com.'),
            app(SiteDomains::class)->siteFor($name) !== null => __('This name is used by a site; choose a separate name for the panel, for example panel.:value.', ['value' => $name]),
            $name === Setting::get('mail.hostname') => __('This name is the mail server\'s name; choose a separate name for the panel.'),
            default => null,
        };
        if ($problem !== null) {
            $this->addError('panelHostname', $problem);

            return false;
        }

        $previous = (string) Setting::get('panel.hostname', '');
        Setting::put('panel.hostname', $name);
        $zone = $this->zoneFor($name);
        if ($zone !== null) {
            $this->addAddress($zone, $name);
        }
        if ($this->issueCertificate && ($name !== $previous || ! $this->panelCertificateInstalled())) {
            app(Certificates::class)->issuePanel($name);
        }

        return true;
    }

    private function saveNotifications(): bool
    {
        $list = array_values(array_unique(array_filter(array_map(
            fn ($e) => mb_strtolower(trim($e)),
            preg_split('/[\s,;]+/', $this->emails) ?: [],
        ))));
        if ($list === []) {
            $this->addError('emails', __('Enter at least one email address.'));

            return false;
        }
        foreach ($list as $email) {
            if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $this->addError('emails', __(':email is not a valid e-mail address.', ['email' => $email]));

                return false;
            }
        }
        if (count($list) > 10) {
            $this->addError('emails', __('Enter 10 addresses at most.'));

            return false;
        }
        app(Notifications::class)->save(['emails' => $list]);
        $this->emails = implode(', ', $list);

        return true;
    }

    private function saveFirewall(): bool
    {
        $firewall = app(Firewall::class);
        try {
            // 按当前状态获取 SSH 端口，使规则保持这些端口开放。
            app(Ssh::class)->status();
        } catch (AgentException) {
            // 保留上次读取的端口（默认 22）。
        }
        try {
            $firewall->save([...$firewall->settings(), 'enabled' => true], request()->ip());
        } catch (MonitorException $e) {
            $this->addError('firewall', $e->getMessage());

            return false;
        } catch (AgentException $e) {
            $this->addError('firewall', Firewall::message($e));

            return false;
        }

        return true;
    }

    private function saveDefaults(): bool
    {
        $phpVersions = app(PhpVersions::class)->installed() ?? [];
        $this->validate([
            'webStack' => ['required', Rule::in([Site::NGINX, Site::APACHE])],
            'phpVersion' => $phpVersions === [] ? ['nullable'] : ['required', Rule::in($phpVersions)],
            'channel' => ['required', Rule::in(array_keys(Updates::CHANNELS))],
        ], [], ['webStack' => __('web server'), 'phpVersion' => __('PHP version'), 'channel' => __('update channel')]);
        if ($this->webStack === Site::APACHE && ! app(Components::class)->isInstalled('apache')) {
            $this->addError('webStack', __('Apache is not installed on this server. Install it from Software, then choose it.'));

            return false;
        }
        Setting::put('web.default_stack', $this->webStack);
        if ($this->phpVersion !== '') {
            Setting::put('php.default_version', $this->phpVersion);
        }
        app(Updates::class)->setChannel($this->channel);

        return true;
    }

    private function saveBackups(): bool
    {
        $this->validate([
            'backupTime' => ['required', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/'],
        ], ['backupTime.regex' => __('Enter the time as HH:MM, for example 03:00.')], ['backupTime' => __('backup time')]);
        app(BackupSettings::class)->save(['enabled' => $this->backups, 'time' => $this->backupTime]);

        return true;
    }

    private function next(): void
    {
        $slugs = [...array_keys(FirstRun::STEPS), 'summary'];
        $at = array_search($this->step, $slugs, true);
        $this->go($slugs[min(count($slugs) - 1, (int) $at + 1)]);
    }

    /**
     * 服务器名称所属的域名：srv1.example.com 会得到
     * example.com。
     */
    private function guessDomain(): string
    {
        $parts = explode('.', strtolower($this->hostname));
        if (count($parts) < 3) {
            return count($parts) === 2 ? strtolower($this->hostname) : '';
        }
        // 像 com.cn 或 co.uk 这样的两段式公共后缀会保留三段。
        $keep = in_array($parts[count($parts) - 2], ['com', 'net', 'org', 'gen', 'web', 'biz', 'info', 'av', 'bel', 'edu', 'k12', 'gov', 'co', 'ac'], true) && strlen(end($parts)) === 2 ? 3 : 2;

        return implode('.', array_slice($parts, -$keep));
    }

    private function validNameserver(string $host): bool
    {
        return str_contains($host, '.') && DnsRecords::hostname($host, 'invalid') !== null;
    }

    /**
     * $hostname 属于的此服务器上的区域（如果有）。
     */
    private function zoneFor(string $hostname): ?DnsZone
    {
        $parts = explode('.', $hostname);
        while (count($parts) >= 2) {
            $zone = DnsZone::where('name', implode('.', $parts))->first();
            if ($zone !== null) {
                return $zone;
            }
            array_shift($parts);
        }

        return null;
    }

    /**
     * 当 $zone 中没有 $hostname 的记录时，为其添加 A（和 AAAA）记录。
     */
    private function addAddress(DnsZone $zone, string $hostname): void
    {
        if ($hostname !== $zone->name && ! str_ends_with($hostname, '.'.$zone->name)) {
            return;
        }
        $name = $hostname === $zone->name ? '@' : substr($hostname, 0, -strlen('.'.$zone->name));
        if ($zone->records()->where('name', $name)->whereIn('type', ['A', 'AAAA', 'CNAME'])->exists()) {
            return;
        }
        $dns = app(DnsSettings::class);
        app(Zones::class)->change($zone, function (DnsZone $zone) use ($name, $dns) {
            foreach (['A' => $dns->ipv4(), 'AAAA' => $dns->ipv6()] as $type => $ip) {
                if ($ip) {
                    $zone->records()->create(['name' => $name, 'type' => $type, 'content' => $ip, 'ttl' => $zone->default_ttl]);
                }
            }
        });
    }

    /**
     * 服务器自己的名称，取自保存的值（服务器步骤）或从服务器读取的值。
     */
    private function serverName(): string
    {
        return strtolower((string) (Setting::get('server.hostname') ?: $this->hostname));
    }

    private function panelCertificateInstalled(): bool
    {
        return Certificate::where('kind', 'panel')->whereNotNull('not_after')->exists();
    }

    public function render(FirstRun $firstRun, PanelSettings $settings): View
    {
        $dns = app(DnsSettings::class);
        $firewall = app(Firewall::class);

        return view('livewire.setup.wizard', [
            'steps' => FirstRun::STEPS,
            'checklist' => collect($firstRun->checklist())->keyBy('step'),
            'timezones' => $this->timezoneOptions($settings),
            'dnsServer' => Setting::get('dns.server', []),
            'siteExists' => $this->step === 'nameservers' && $this->domain !== '' && Site::where('domain', $this->domain)->exists(),
            'glue' => [[$this->ns1, $this->ns1Ip ?: ($dns->ipv4() ?: $this->ipv4)], [$this->ns2, $this->ns2Ip ?: ($dns->ipv4() ?: $this->ipv4)]],
            'port' => $settings->port(),
            'serverName' => $this->step === 'panel' ? $this->serverName() : '',
            'panelIp' => $dns->ipv4() ?: $this->ipv4,
            'mailProblem' => $this->step === 'notifications' ? app(OutgoingMail::class)->problem() : null,
            'firewallOn' => $firewall->enabled(),
            'firewallServices' => $this->step === 'firewall' ? array_filter($firewall->services(), fn ($s) => $s['enabled']) : [],
            'apacheInstalled' => app(Components::class)->isInstalled('apache'),
            'phpVersions' => $this->step === 'defaults' ? (app(PhpVersions::class)->installed() ?? []) : [],
            'backupTarget' => app(BackupSettings::class)->target(),
        ]);
    }

    /**
     * @return list<string>
     */
    private function timezoneOptions(PanelSettings $settings): array
    {
        if ($this->step !== 'server') {
            return [];
        }
        $zones = array_values(array_intersect($settings->timezones(), timezone_identifiers_list()));
        if (! in_array($this->timezone, $zones, true)) {
            array_unshift($zones, $this->timezone);
        }

        return $zones;
    }
}
