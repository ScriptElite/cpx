<?php

namespace App\Http\Controllers;

use App\Models\Setting;
use App\Models\Site;
use App\Services\Agent\AgentException;
use App\Services\Customers\Quotas;
use App\Services\Dns\DnsSettings;
use App\Services\Mail\MailSettings;
use App\Services\Monitor\LiveStats;
use App\Support\Load;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * 概览：管理员的视图显示服务器状态，客户的视图显示套餐及其用量。
 */
class DashboardController extends Controller
{
    public function __invoke(Request $request, Quotas $quotas, DnsSettings $dns, LiveStats $live): View
    {
        $user = $request->user();
        if ($user->is_admin) {
            return view('dashboard');
        }
        $customer = $user->customer()->with('package')->firstOrFail();
        $report = $quotas->report($customer);

        // 客户自己的站点，并带上列表中显示的证书。
        $sites = Site::query()
            ->whereIn('system_user_id', $customer->systemUsers()->pluck('id'))
            ->whereDoesntHave('preview')
            ->with('certificate')
            ->orderBy('domain')
            ->get();

        // 服务器的实时数据；agent 不可达时留空，页面相应显示“未安装/不可用”。
        $snap = null;
        try {
            $snap = $live->snapshot(60);
        } catch (AgentException) {
            $snap = null;
        }

        // 共享服务与面板服务，最多 12 个，面板自己的服务排在后面。
        // 在线判定：采样窗口内有内存或进程即视为在线。
        $services = [];
        $phpVersions = [];
        foreach ($snap['services'] ?? [] as $s) {
            $group = (string) ($s['group'] ?? '');
            if (! in_array($group, ['shared', 'cpx'], true)) {
                continue;
            }
            $name = (string) ($s['name'] ?? '');
            $memory = (int) ($s['memory'] ?? 0);
            $processes = (int) ($s['processes'] ?? 0);
            $services[] = ['name' => $name, 'memory' => $memory, 'group' => $group, 'online' => $memory > 0 || $processes > 0];
            // 服务器上安装的各版本 PHP-FPM（不含面板自身的 “Panel PHP”）。
            if (str_starts_with($name, 'PHP ')) {
                $phpVersions[] = ['name' => $name, 'memory' => $memory];
            }
        }
        usort($services, fn (array $a, array $b) => [$a['group'] === 'cpx', mb_strtolower($a['name'])] <=> [$b['group'] === 'cpx', mb_strtolower($b['name'])]);
        $services = array_slice($services, 0, 12);
        usort($phpVersions, fn (array $a, array $b) => strcmp($a['name'], $b['name']));

        $hostname = (string) (Setting::get('server.hostname') ?: gethostname() ?: '');
        $ip = (string) ($dns->ipv4() ?? '');

        return view('customers.dashboard', [
            'customer' => $customer,
            'report' => $report,
            'sites' => $sites,
            'services' => $services,
            'phpVersions' => $phpVersions,
            'greeting' => $this->greeting(),
            'server' => [
                'hostname' => $hostname,
                'os' => $this->os(),
                'cpus' => $snap['server']['cpus'] ?? null,
                'memory' => $snap['server']['memory_total'] ?? null,
                'uptime' => $snap['server']['uptime'] ?? null,
                'uptime_text' => isset($snap['server']['uptime']) ? Load::uptime((int) $snap['server']['uptime']) : null,
                'ip' => $ip,
                'nameservers' => $dns->nameservers(),
                'php' => PHP_VERSION,
                'php_sites' => $sites->pluck('php_version')->filter()->unique()->sort()->values()->all(),
                'mail_host' => app(MailSettings::class)->hostname(),
                // 客户从自己的电脑连接数据库/DNS 时使用服务器的公网地址。
                'db_host' => $ip !== '' ? $ip : $hostname,
            ],
        ]);
    }

    /**
     * 按时段问候。
     */
    private function greeting(): string
    {
        $hour = (int) now()->hour;

        return match (true) {
            $hour < 5 => __('Still up late'),
            $hour < 11 => __('Good morning'),
            $hour < 18 => __('Good afternoon'),
            default => __('Good evening'),
        };
    }

    /**
     * 服务器发行版名称，读取 /etc/os-release。
     */
    private function os(): ?string
    {
        $release = @file_get_contents('/etc/os-release');
        if ($release !== false && preg_match('/^PRETTY_NAME="?([^"\n]+)"?$/m', $release, $m)) {
            return $m[1];
        }

        return null;
    }
}
