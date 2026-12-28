<?php

namespace App\Livewire;

use App\Livewire\Attributes\ForEveryAccount;
use App\Models\Customer;
use App\Models\Database;
use App\Models\DnsZone;
use App\Models\LaravelApp;
use App\Models\Mailbox;
use App\Models\MailDomain;
use App\Models\Site;
use App\Models\SiteRedirect;
use App\Models\Subdomain;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Component;

/**
 * Ctrl+K：一个搜索框，可查找站点（按其任意可响应的名称）、DNS 区域、
 * 客户、邮箱、数据库、Laravel 应用和面板页面。
 * 每个账户只能看到自己有权打开的内容。
 */
#[ForEveryAccount]
class QuickSearch extends Component
{
    /** 每组的结果数量。 */
    public const PER_GROUP = 5;

    public string $q = '';

    /**
     * 面板页面：[标签, 路由, 路由参数, 图标, 额外关键词, 权限对象]。
     * 权限对象：admin（任意管理员）、full（完整管理员）、write
     * （可以修改内容的管理员）、客户也可用的套餐功能，
     * 或 "all" 表示所有托管账户。
     *
     * @return list<array{0: string, 1: string, 2: array<string, mixed>, 3: string, 4: string, 5: string}>
     */
    private static function pages(): array
    {
        return [
            [__('Overview'), 'dashboard', [], 'layout-dashboard', __('dashboard summary home'), 'all'],
            [__('Live Monitor'), 'monitor.index', [], 'activity', __('monitor attack resource cpu memory mail queue'), 'admin'],
            ['AI', 'ai.index', [], 'sparkles', 'artificial intelligence assistant claude', 'write'],
            [__('Sites'), 'sites.index', [], 'globe', __('add site web'), 'all'],
            ['Laravel', 'laravel.index', [], 'layers', __('application deploy deployment queue'), 'laravel'],
            [__('Domains & DNS'), 'dns.index', [], 'network', __('dns zone record'), 'dns'],
            [__('DNS settings'), 'dns.settings', [], 'network', __('name server nameserver template'), 'admin'],
            [__('Email'), 'mail.index', [], 'mail', __('mailbox webmail'), 'mail'],
            [__('Email settings'), 'mail.settings', [], 'mail', __('mail server dkim spam'), 'admin'],
            [__('Databases'), 'databases.index', [], 'database', 'mysql postgresql mariadb phpmyadmin', 'all'],
            [__('Database servers'), 'databases.settings', [], 'database', __('mysql mariadb postgresql install'), 'admin'],
            [__('SSL Certificates'), 'ssl.index', [], 'shield-check', __('https lets encrypt certificate'), 'all'],
            [__('SSL settings'), 'ssl.settings', [], 'shield-check', __('automatic ssl renewal'), 'admin'],
            [__('Customers & Plans'), 'customers.index', [], 'users', __('customer plan quota'), 'admin'],
            [__('Security'), 'security.index', [], 'shield-alert', __('firewall waf scan fail2ban ssh 2fa'), 'admin'],
            [__('IP blocks'), 'security.blocks', [], 'ban', __('ip block ban blocklist allowed address whitelist blacklist'), 'admin'],
            [__('Backups'), 'backups.index', [], 'archive', __('backup restore s3 sftp'), 'backups'],
            [__('Services'), 'services.index', [], 'server-cog', __('service nginx mysql postfix restart'), 'admin'],
            [__('PHP versions'), 'services.index', ['tab' => 'php'], 'code', __('php ini extension'), 'admin'],
            [__('Software'), 'components.index', [], 'package-plus', __('component apache redis node composer install'), 'admin'],
            [__('Settings'), 'settings.general', [], 'settings', __('general settings panel address port time zone'), 'full'],
            [__('Server settings'), 'settings.server', [], 'settings', __('server name hostname ip'), 'full'],
            [__('Notifications'), 'settings.notifications', [], 'bell', __('email webhook alert'), 'full'],
            [__('Administrators'), 'settings.admins', [], 'users', __('administrator role invite'), 'full'],
            [__('API keys'), 'settings.api', [], 'key-round', __('api token key'), 'full'],
            [__('Activity log'), 'settings.audit', [], 'file-text', __('record audit log history'), 'full'],
            [__('Updates'), 'settings.updates', [], 'refresh-cw', __('version update upgrade'), 'full'],
            [__('AI settings'), 'ai.settings', [], 'sparkles', __('api key model budget'), 'full'],
            [__('Account details'), 'account.profile', [], 'user', __('profile name e-mail address phone language'), 'everyone'],
            [__('Account security'), 'account.security', [], 'lock', __('password two-step 2fa session'), 'everyone'],
        ];
    }

    /**
     * 转为小写，以便 "activity" 能找到 "Activity log"。
     */
    public static function fold(string $text): string
    {
        return mb_strtolower($text);
    }

    private static function mayOpen(User $user, string $who): bool
    {
        return match ($who) {
            'everyone' => true,
            'all' => $user->is_admin || $user->isCustomer(),
            'admin' => $user->is_admin,
            'write' => $user->is_admin && ! $user->isReadOnly(),
            'full' => $user->is_admin && $user->isFullAdmin(),
            'laravel' => $user->is_admin || ($user->isCustomer() && $user->allows('laravel')) || $user->laravelMemberships()->exists(),
            default => $user->is_admin || ($user->isCustomer() && $user->allows($who)),
        };
    }

    /**
     * @return list<array{group: string, items: list<array{label: string, detail: ?string, url: string, icon: string}>}>
     */
    public function results(): array
    {
        $user = auth()->user();
        $q = trim($this->q);
        if ($user === null || $q === '') {
            return [];
        }
        $groups = [];
        $add = function (string $group, iterable $items) use (&$groups) {
            $list = [];
            foreach ($items as $item) {
                $list[] = $item;
            }
            if ($list !== []) {
                $groups[] = ['group' => $group, 'items' => array_slice($list, 0, self::PER_GROUP)];
            }
        };

        $folded = self::fold($q);
        $add(__('Pages'), collect(self::pages())
            ->filter(fn ($p) => self::mayOpen($user, $p[5]) && str_contains(self::fold($p[0].' '.$p[4]), $folded))
            ->map(fn ($p) => ['label' => $p[0], 'detail' => null, 'url' => route($p[1], $p[2]), 'icon' => $p[3]]));

        if (mb_strlen($q) < 2) {
            return $groups;
        }
        $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], mb_strtolower($q)).'%';
        $hosting = $user->is_admin || $user->isCustomer();

        if ($hosting) {
            $sites = Site::visibleTo($user)
                ->where(fn (Builder $w) => $w->where('domain', 'ilike', $like)->orWhereRaw('aliases::text ilike ?', [$like]))
                ->orderByRaw('length(domain)')->limit(self::PER_GROUP)->get();
            $subdomains = Subdomain::with('site')->whereHas('site', fn ($s) => $s->visibleTo($user))
                ->where('name', 'ilike', $like)->orderBy('name')->limit(self::PER_GROUP)->get();
            $redirects = SiteRedirect::with('site')->whereHas('site', fn ($s) => $s->visibleTo($user))
                ->where('kind', SiteRedirect::DOMAIN)->where('source', 'ilike', $like)->limit(self::PER_GROUP)->get();
            $add(__('Sites and domains'), [
                ...$sites->map(function (Site $s) use ($q) {
                    $alias = collect($s->aliases ?? [])->first(fn ($a) => str_contains($a, mb_strtolower($q)));
                    $detail = $alias && ! str_contains($s->domain, mb_strtolower($q)) ? __('Domain alias: :alias', ['alias' => $alias]) : __('Site · PHP :php_version', ['php_version' => $s->php_version]);

                    return ['label' => $s->domain, 'detail' => $detail, 'url' => route('sites.show', $s), 'icon' => 'globe', 'mono' => true];
                }),
                ...$subdomains->map(fn (Subdomain $s) => ['label' => $s->name, 'detail' => __('Subdomain · :domain', ['domain' => $s->site->domain]), 'url' => route('sites.domains', $s->site), 'icon' => 'globe', 'mono' => true]),
                ...$redirects->map(fn (SiteRedirect $r) => ['label' => $r->source, 'detail' => __('Redirect · :domain', ['domain' => $r->site->domain]), 'url' => route('sites.domains', ['site' => $r->site, 'tab' => 'redirects']), 'icon' => 'corner-up-right', 'mono' => true]),
            ]);

            if ($user->allows('dns')) {
                $add(__('DNS zones'), DnsZone::visibleTo($user)->where('name', 'ilike', $like)->orderByRaw('length(name)')->limit(self::PER_GROUP)->get()
                    ->map(fn (DnsZone $z) => ['label' => $z->name, 'detail' => __('DNS zone'), 'url' => route('dns.show', $z), 'icon' => 'network', 'mono' => true]));
            }
            if ($user->is_admin) {
                $add(__('Customers'), Customer::query()
                    ->where(fn (Builder $w) => $w->where('name', 'ilike', $like)->orWhere('company', 'ilike', $like)->orWhere('email', 'ilike', $like)->orWhere('username', 'ilike', $like))
                    ->orderBy('name')->limit(self::PER_GROUP)->get()
                    ->map(fn (Customer $c) => ['label' => $c->displayName(), 'detail' => $c->email, 'url' => route('customers.show', $c), 'icon' => 'user']));
            }
            if ($user->allows('mail')) {
                $domains = MailDomain::visibleTo($user)->select('id');
                $add(__('Mailboxes'), Mailbox::with('domain')->whereIn('mail_domain_id', $domains)
                    ->whereRaw("(mailboxes.name || '@' || (select name from mail_domains where mail_domains.id = mailboxes.mail_domain_id)) ilike ?", [$like])
                    ->orderBy('name')->limit(self::PER_GROUP)->get()
                    ->map(fn (Mailbox $m) => ['label' => $m->address(), 'detail' => __('Mailbox'), 'url' => route('mail.show', $m->domain), 'icon' => 'mail', 'mono' => true]));
            }
            $add(__('Databases'), Database::visibleTo($user)->with('site')->where('name', 'ilike', $like)->orderBy('name')->limit(self::PER_GROUP)->get()
                ->map(fn (Database $d) => ['label' => $d->name, 'detail' => __('Database').($d->site ? ' · '.$d->site->domain : ''), 'url' => route('databases.show', $d), 'icon' => 'database', 'mono' => true]));
        }

        if (self::mayOpen($user, 'laravel')) {
            $add(__('Laravel applications'), LaravelApp::with('site')->whereNull('preview_of_id')
                ->when(! $user->is_admin, fn ($w) => $w->where(fn ($w) => $w
                    ->whereIn('id', $user->laravelMemberships()->select('laravel_app_id'))
                    ->when($user->isCustomer(), fn ($w) => $w->orWhereHas('site', fn ($s) => $s->visibleTo($user)))))
                ->whereHas('site', fn ($s) => $s->where('domain', 'ilike', $like))
                ->limit(self::PER_GROUP)->get()
                ->map(fn (LaravelApp $a) => ['label' => $a->site->domain, 'detail' => __('Laravel application'), 'url' => route('laravel.show', $a), 'icon' => 'layers', 'mono' => true]));
        }

        return $groups;
    }

    public function render(): View
    {
        return view('livewire.quick-search', ['groups' => $this->results()]);
    }
}
