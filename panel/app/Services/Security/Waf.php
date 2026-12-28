<?php

namespace App\Services\Security;

use App\Models\Site;
use App\Models\User;
use App\Models\WafExclusion;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Services\Agent\AgentUnavailableException;
use App\Services\Components\Components;
use Illuminate\Support\Collection;

/**
 * Web 应用防火墙：ModSecurity 与 OWASP Core Rule Set 部署在每个站点之前，
 * 无论站点使用哪种 web 服务器组合（Nginx 最先看到每个请求）。服务器有一个
 * 模式（Software 会将其与组件一起保留）；站点可以跟随服务器，也可以拥有自己的
 * 模式，并可关闭那些误拦其正常请求的单个规则。
 */
class Waf
{
    /** 站点自己的模式；为 null 时跟随服务器。 */
    public const MODES = [
        'off' => 'Off',
        'detect' => 'Monitor only',
        'block' => 'Block',
    ];

    /** agent 在未安装 ModSecurity 时的应答。 */
    public const NOT_INSTALLED = -32009;

    /** agent 接受的 URL 路径。 */
    public const PATH_PATTERN = '#^/[A-Za-z0-9._~/%@+-]{0,200}$#';

    public const MAX_EXCLUSIONS = 100;

    public function __construct(
        private readonly AgentClient $agent,
        private readonly Components $components,
    ) {}

    public function installed(): bool
    {
        return $this->components->isInstalled('modsecurity');
    }

    /**
     * 服务器的模式（detect 或 block）以及偏执等级（1-4）。
     *
     * @return array{mode: string, paranoia: int}
     */
    public function server(): array
    {
        $settings = $this->components->statuses()['modsecurity']['settings'] ?? [];

        return ['mode' => ($settings['mode'] ?? 'detect') === 'block' ? 'block' : 'detect', 'paranoia' => (int) ($settings['paranoia'] ?? 1)];
    }

    /**
     * 修改服务器的模式和偏执等级。
     *
     * @throws AgentException
     */
    public function configureServer(string $mode, int $paranoia): void
    {
        $this->agent->call('component.configure', ['id' => 'modsecurity', 'settings' => ['modsecurity_mode' => $mode, 'modsecurity_paranoia' => $paranoia]], config('cpx.agent.job_timeout'));
    }

    /**
     * 站点请求当前实际遇到的模式。
     */
    public function effectiveMode(Site $site, ?string $server = null): string
    {
        return $site->waf_mode ?? $server ?? $this->server()['mode'];
    }

    /**
     * 站点页面如何称呼站点的这一设置："Server setting (Monitor only)"。
     */
    public function modeLabel(Site $site, ?string $server = null): string
    {
        if (! $this->installed()) {
            return __('Not installed');
        }
        if ($site->waf_mode === null) {
            return __('Server setting (:mode)', ['mode' => __(self::MODES[$server ?? $this->server()['mode']])]);
        }

        return self::MODES[$site->waf_mode];
    }

    /**
     * 将站点的模式和排除项发送到服务器。
     *
     * @throws AgentException
     */
    public function apply(Site $site): void
    {
        $this->agent->call('waf.site.apply', [
            'domain' => $site->domain,
            'mode' => $site->waf_mode ?? '',
            'exclusions' => WafExclusion::where('site_id', $site->id)->orderBy('id')->get()
                ->map(fn (WafExclusion $e) => ['rule_id' => $e->rule_id, 'path' => $e->path])->values()->all(),
        ], config('cpx.agent.job_timeout'));
    }

    /**
     * 为站点设置自己的模式，或（null）使其跟随服务器。
     * 服务器拒绝时不作任何修改。
     *
     * @throws AgentException
     */
    public function setMode(Site $site, ?string $mode): void
    {
        $before = $site->waf_mode;
        $site->update(['waf_mode' => $mode]);
        try {
            $this->apply($site);
        } catch (AgentException $e) {
            $site->update(['waf_mode' => $before]);
            throw $e;
        }
    }

    /**
     * 校验一项排除设置；按字段返回错误。
     *
     * @return array<string, string>
     */
    public function problems(Site $site, int $ruleId, string $path): array
    {
        $out = [];
        if ($ruleId < 1 || $ruleId > 99999999) {
            $out['rule'] = __('The rule number must be between 1 and 99999999 (for example 942100).');
        }
        if ($path !== '' && (! preg_match(self::PATH_PATTERN, $path) || str_contains($path, '//') || str_contains($path, '/../'))) {
            $out['path'] = __('The path must start with /; it may contain letters, digits and ._~/%@+-.');
        }
        if ($out === [] && WafExclusion::where('site_id', $site->id)->where('rule_id', $ruleId)->where('path', $path)->exists()) {
            $out['rule'] = __('This rule is already off on this path.');
        }
        if ($out === [] && WafExclusion::where('site_id', $site->id)->count() >= self::MAX_EXCLUSIONS) {
            $out['rule'] = __('A site can have :max_exclusions exceptions at most.', ['max_exclusions' => self::MAX_EXCLUSIONS]);
        }

        return $out;
    }

    /**
     * 为站点关闭某条规则（仅限 $path 下，或全局）。
     *
     * @throws AgentException
     */
    public function exclude(Site $site, int $ruleId, string $path, ?string $note, ?User $by): WafExclusion
    {
        $exclusion = WafExclusion::create(['site_id' => $site->id, 'rule_id' => $ruleId, 'path' => $path, 'note' => $note, 'user_id' => $by?->id]);
        try {
            $this->apply($site);
        } catch (AgentException $e) {
            $exclusion->forceDelete();
            throw $e;
        }

        return $exclusion;
    }

    /**
     * 重新启用该规则；撤销操作会恢复排除设置。
     *
     * @throws AgentException
     */
    public function removeExclusion(WafExclusion $exclusion): void
    {
        $exclusion->delete();
        try {
            $this->apply($exclusion->site);
        } catch (AgentException $e) {
            $exclusion->restore();
            throw $e;
        }
    }

    /**
     * @throws AgentException
     */
    public function restoreExclusion(WafExclusion $exclusion): void
    {
        $exclusion->restore();
        try {
            $this->apply($exclusion->site);
        } catch (AgentException $e) {
            $exclusion->delete();
            throw $e;
        }
    }

    /**
     * 防火墙标记的请求，最新的在前，每个都附带其所属站点（主机不属于任何站点时为 null）。
     * $sites 将结果限定为这些站点的主机名。
     *
     * @param  Collection<int, Site>|null  $sites
     * @return array{installed: bool, events: list<array<string, mixed>>}
     *
     * @throws AgentException
     */
    public function events(?Collection $sites = null, ?string $ip = null, int $limit = 100, ?\DateTimeInterface $since = null): array
    {
        $all = $sites ?? Site::with('systemUser')->get();
        $byHost = [];
        foreach ($all as $site) {
            foreach ($site->hostnames() as $host) {
                $byHost[strtolower($host)] = $site;
            }
        }
        $params = ['limit' => $limit];
        if ($sites !== null) {
            if ($byHost === []) {
                return ['installed' => $this->installed(), 'events' => []];
            }
            $params['hosts'] = array_keys($byHost);
        }
        if ($ip !== null && $ip !== '') {
            $params['ip'] = $ip;
        }
        if ($since !== null) {
            $params['since'] = $since->format(DATE_RFC3339);
        }
        $result = (array) $this->agent->call('waf.events', $params, 30);
        $events = [];
        foreach ($result['events'] ?? [] as $e) {
            $host = strtolower(preg_replace('/:\d+$/', '', (string) ($e['host'] ?? '')));
            $events[] = $e + ['site' => $byHost[$host] ?? null];
        }

        return ['installed' => (bool) ($result['installed'] ?? false), 'events' => $events];
    }

    /**
     * 在 ModSecurity 安装完成后重新写入每个站点自己的设置
     * （卸载它会在服务器上删除这些设置）。
     */
    public function syncAll(): void
    {
        $sites = Site::whereNotNull('waf_mode')->orWhereHas('wafExclusions')->get();
        foreach ($sites as $site) {
            try {
                $this->apply($site);
            } catch (AgentException) {
                // 站点页面会显示模式；下次变更时会再次发送。
            }
        }
    }

    /**
     * 面向用户的消息。
     */
    public static function message(AgentException $e): string
    {
        return match (true) {
            $e instanceof AgentUnavailableException => __('The server agent cannot be reached.'),
            $e->getCode() === self::NOT_INSTALLED => __('ModSecurity is not installed. You can install it on the Software → Other components page.'),
            str_contains($e->reason, 'nginx rejected') => __('Nginx did not accept the new setting; the previous setting was kept.'),
            default => __('The server could not apply the setting: :reason', ['reason' => $e->reason]),
        };
    }
}
