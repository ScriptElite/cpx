<?php

namespace App\Services\Tuning;

use App\Models\LaravelApp;
use App\Models\Site;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Services\Sites\SiteRedis;
use App\Services\Php\PhpVersions;
use App\Services\System\SystemServices;

/**
 * 优化变更写入何处，取决于服务类别：
 *
 * - database、nginx、postgresql、memcached：服务的设置（与
 *   服务 → 设置 的保存方式相同），其余设置保持不变；
 * - redis：{app, max_memory_mb} 某个 Laravel 应用 Redis 的内存上限，
 *   设置在运行中的实例上；
 * - php：{ini: {...}} 写入该版本的 php.ini 默认值（与 服务
 *   → PHP 版本 的保存方式相同），{site, pm | max_children} 写入某个站点的
 *   PHP 设置（与 PHP 和 Web 服务器 的保存方式相同）。
 *
 * current() 读取变更将要替换的值，以便精确撤销；
 * set() 写入值，无法写入时以字符串返回原因。
 */
class Targets
{
    public function __construct(
        private readonly SystemServices $services,
        private readonly AgentClient $agent,
        private readonly PhpVersions $php,
    ) {}

    /**
     * @param  array<string, mixed>  $values  该变更的新值
     * @return array<string, mixed>|string
     */
    public function current(string $unit, array $values): array|string
    {
        if (Optimization::kind($unit) === 'php') {
            if (isset($values['ini'])) {
                $info = $this->info($unit);
                if (is_string($info)) {
                    return $info;
                }

                return ['ini' => array_map(fn ($k) => (string) ($info['values'][$k] ?? ''), array_combine(array_keys($values['ini']), array_keys($values['ini'])))];
            }
            $site = Site::find($values['site'] ?? 0);
            if ($site === null) {
                return __('Site not found.');
            }
            $settings = $site->php_settings ?? [];
            $out = ['site' => $site->id];
            foreach (array_diff(array_keys($values), ['site']) as $key) {
                $out[$key] = $settings[$key] ?? null;
            }

            return $out;
        }
        if (Optimization::kind($unit) === 'redis') {
            $app = LaravelApp::find($values['app'] ?? 0);

            return $app === null ? __('Application not found.') : ['app' => $app->id, 'max_memory_mb' => (int) ($app->redis_memory_mb ?? self::REDIS_DEFAULT)];
        }
        $current = $this->services->settings($unit, self::section($unit));

        return is_string($current) ? $current : array_intersect_key($current, $values);
    }

    /**
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>|string
     */
    public function set(string $unit, array $values): array|string
    {
        if (Optimization::kind($unit) === 'php') {
            return isset($values['ini']) ? $this->setIni($unit, (array) $values['ini']) : $this->setSite($values);
        }
        if (Optimization::kind($unit) === 'redis') {
            return $this->setRedis($values);
        }
        $section = self::section($unit);
        $current = $this->services->settings($unit, $section);
        if (is_string($current)) {
            return $current;
        }

        return $this->services->applySettings($unit, $section, array_merge($current, $values));
    }

    /** 当 Cpx 未设置时 Redis 的内存上限（MB）。 */
    public const REDIS_DEFAULT = 128;

    /** 某个单元在 agent 中的设置分区。 */
    public static function section(string $unit): string
    {
        return Optimization::kind($unit) ?? 'database';
    }

    /**
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>|string
     */
    private function setRedis(array $values): array|string
    {
        $app = LaravelApp::with('site.systemUser')->find($values['app'] ?? 0);
        $site = $app?->site;
        if ($app === null || $site === null || $site->redis_port === null) {
            return __('This application has no Redis.');
        }
        // 内存上限现在是站点级概念，但 laravel_apps 里的 redis_memory_mb
        // 字段还在（可能被其他地方读取），保留它做向下兼容的元数据。
        $before = $app->redis_memory_mb;
        $mb = (int) ($values['max_memory_mb'] ?? 0);
        $app->redis_memory_mb = $mb === self::REDIS_DEFAULT ? null : $mb;
        // 应用新内存上限：直接重新 apply 站点实例。
        try {
            app(SiteRedis::class)->restart($site);
        } catch (AgentException $e) {
            $app->update(['redis_memory_mb' => $before]);

            return SystemServices::message($e);
        }
        $app->save();

        return ['app' => $app->id, 'max_memory_mb' => $mb];
    }

    /**
     * @param  array<string, string>  $ini
     * @return array<string, mixed>|string
     */
    private function setIni(string $unit, array $ini): array|string
    {
        $info = $this->info($unit);
        if (is_string($info)) {
            return $info;
        }
        $values = [];
        foreach (PhpVersions::INI as $key => $_) {
            $values[$key] = (string) ($info['values'][$key] ?? ($info['defaults'][$key] ?? ''));
        }
        $values = array_filter(array_merge($values, array_map('strval', $ini)), fn ($v) => $v !== '');
        try {
            $info = (array) $this->agent->call('php.settings.apply', ['version' => self::version($unit), 'values' => $values], 120);
        } catch (AgentException $e) {
            return SystemServices::message($e);
        }
        $this->php->remember($info);

        return $info;
    }

    /**
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>|string
     */
    private function setSite(array $values): array|string
    {
        $site = Site::find($values['site'] ?? 0);
        if ($site === null) {
            return __('Site not found.');
        }
        if ($site->status->isBusy()) {
            return __('The site is busy right now; try again shortly.');
        }
        $before = $site->php_settings;
        $settings = $before ?? [];
        foreach (['pm', 'max_children'] as $key) {
            if (array_key_exists($key, $values)) {
                $settings[$key] = $values[$key];
            }
        }
        // 站点自己的设置中，ondemand 和默认值均保持为 null。
        if (($settings['pm'] ?? null) === 'ondemand') {
            $settings['pm'] = null;
        }
        $settings = array_filter($settings, fn ($v) => $v !== null);
        $site->php_settings = $settings === [] ? null : $settings;
        try {
            $this->agent->call('site.apply', $site->agentSpec(), config('cpx.agent.job_timeout'));
        } catch (AgentException $e) {
            $site->php_settings = $before;

            return SystemServices::message($e);
        }
        $site->save();

        return ['site' => $site->id];
    }

    /**
     * @return array<string, mixed>|string
     */
    private function info(string $unit): array|string
    {
        try {
            return (array) $this->php->info(self::version($unit));
        } catch (AgentException $e) {
            return SystemServices::message($e);
        }
    }

    public static function version(string $unit): string
    {
        return preg_match('/^php(\d\.\d)-fpm$/', $unit, $m) ? $m[1] : '';
    }
}
