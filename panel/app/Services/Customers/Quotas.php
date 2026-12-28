<?php

namespace App\Services\Customers;

use App\Models\Backup;
use App\Models\CronJob;
use App\Models\Customer;
use App\Models\Database;
use App\Models\FtpAccount;
use App\Models\LaravelApp;
use App\Models\LaravelBackup;
use App\Models\Mailbox;
use App\Models\Package;
use App\Models\Site;
use App\Models\SiteRedirect;
use App\Models\SiteTraffic;
use App\Models\Subdomain;
use App\Support\Bytes;
use App\Support\Num;
use Illuminate\Support\Facades\Cache;

/**
 * 客户相对其套餐的使用情况，以及是否可以再创建一个某项资源。
 *
 * 计数类资源（站点、邮箱、数据库、Laravel 应用、FTP 账号、
 * 计划任务、子域名、附加域名）达到限额时会被拒绝。磁盘（套餐的，
 * 或管理员为客户单独设定的）会被测量：一旦满额就无法创建新内容
 * （站点、邮箱、应用、预览环境、备份），在服务器强制执行磁盘配额
 * （DiskQuotas）的地方，文件也无法写入，来信会等待。流量仅作
 * 报告。预览环境不计入站点；它们每个应用有各自的限额。
 */
class Quotas
{
    /** 磁盘或流量用量达到该比例起，显示为橙色。 */
    public const WARN = 0.85;

    /** 每种创建操作所计入的限额。 */
    private const KINDS = [
        'sites' => 'site limit',
        'mailboxes' => 'mailbox limit',
        'databases' => 'database limit',
        'laravel_apps' => 'Laravel application limit',
        'backups' => 'backup limit',
        'ftp_accounts' => 'FTP account limit',
        'cron_jobs' => 'scheduled task limit',
        'subdomains' => 'subdomain limit',
        'aliases' => 'domain alias limit',
    ];

    /** 不占用磁盘空间的类型，因此磁盘已满不会阻止它们。 */
    private const DISKLESS = ['ftp_accounts', 'cron_jobs', 'aliases'];

    /**
     * 以限额所用的单位表示用量（磁盘和流量为字节）。磁盘包含
     * 主目录、邮件、Laravel 备份和数据库。
     *
     * @return array<string, int|null>
     */
    public function usage(Customer $customer): array
    {
        $accounts = $customer->systemUsers()->pluck('id');
        $sites = Site::whereIn('system_user_id', $accounts)->whereDoesntHave('preview');
        $siteIds = Site::whereIn('system_user_id', $accounts)->pluck('id');
        $mailboxes = Mailbox::whereHas('domain', fn ($d) => $d->whereIn('site_id', $siteIds));
        $apps = LaravelApp::whereIn('site_id', $siteIds);

        $disk = (int) $customer->systemUsers()->sum('disk_bytes')
            + (int) (clone $mailboxes)->sum('usage_bytes')
            + (int) LaravelBackup::whereIn('laravel_app_id', (clone $apps)->select('id'))->sum('size')
            + (int) Database::withTrashed()->whereIn('system_user_id', $accounts)->sum('size_bytes');

        return [
            'sites' => $sites->count(),
            'disk' => $disk,
            'traffic' => (int) SiteTraffic::whereIn('site_id', $siteIds)->where('month', now(config('cpx.timezone'))->startOfMonth()->toDateString())->sum('bytes'),
            'mailboxes' => $mailboxes->count(),
            'databases' => Database::whereIn('system_user_id', $accounts)->count(),
            'laravel_apps' => $apps->whereNull('preview_of_id')->count(),
            // 他们自行创建的备份；计划备份属于服务器。
            'backups' => Backup::where('customer_id', $customer->id)->where('trigger', 'manual')->whereNotIn('status', ['failed', 'deleted'])->count(),
            'ftp_accounts' => FtpAccount::whereIn('system_user_id', $accounts)->count(),
            'cron_jobs' => CronJob::whereIn('site_id', $siteIds)->count(),
            'subdomains' => Subdomain::whereIn('site_id', $siteIds)->count(),
            // 附加名称：除 www.<domain> 之外的别名，以及
            // 被重定向的域名。
            'aliases' => Site::whereIn('id', $siteIds)->get(['domain', 'aliases'])->sum(fn (Site $s) => count($s->extraAliases()))
                + SiteRedirect::whereIn('site_id', $siteIds)->where('kind', SiteRedirect::DOMAIN)->count(),
        ];
    }

    /**
     * 每个限额及其用量和接近程度：级别 ok、warn
     * （磁盘和流量从 85% 起）或 crit（磁盘和流量达到或超过
     * 限额，计数类超过限额）。
     *
     * @return array<string, array{label: string, used: int|null, limit: int|null, ratio: float|null, level: string, text: string}>
     */
    public function report(Customer $customer, ?array $usage = null): array
    {
        $usage ??= $this->usage($customer);
        $package = $customer->package;
        $out = [];
        foreach (Package::LIMITS as $key => [, $label]) {
            $used = $usage[$key];
            $limit = $key === 'disk' ? $customer->diskLimit() : $package->limit($key);
            $ratio = $limit === null || $used === null ? null : ($limit === 0 ? ($used > 0 ? INF : 0.0) : $used / $limit);
            $bytes = in_array($key, ['disk', 'traffic'], true);
            // 计数达到限额即为按购买的套餐用完；只有超过它
            // （降级之后）才需要关注。
            $level = match (true) {
                $ratio === null => 'ok',
                $bytes && $ratio >= 1, ! $bytes && $ratio > 1 => 'crit',
                $bytes && $ratio >= self::WARN && $limit > 0 => 'warn',
                default => 'ok',
            };
            $out[$key] = [
                'label' => $label,
                'used' => $used,
                'limit' => $limit,
                'ratio' => $ratio,
                'level' => $level,
                'text' => $this->text($key, $used, $limit),
            ];
        }

        return $out;
    }

    /**
     * 客户各项限额中最严重的级别。
     *
     * @param  array<string, array{level: string}>  $report
     */
    public static function worst(array $report): string
    {
        $levels = array_column($report, 'level');

        return in_array('crit', $levels, true) ? 'crit' : (in_array('warn', $levels, true) ? 'warn' : 'ok');
    }

    /**
     * 客户不能再创建一个 $kind（sites、mailboxes、
     * laravel_apps，或对仅占空间的内容而言的 disk）的原因，或
     * 允许时为 null。
     */
    public function refusal(?Customer $customer, string $kind): ?string
    {
        if ($customer === null) {
            return null;
        }
        if ($customer->isSuspended()) {
            return __('The account is suspended; nothing new can be created.');
        }
        $report = $this->report($customer);
        if (isset(self::KINDS[$kind])) {
            $limit = $report[$kind]['limit'];
            if ($limit !== null && $report[$kind]['used'] >= $limit) {
                return __('The plan\'s :kinds was reached (:text). Upgrade the plan or delete what is not used.', ['kinds' => self::KINDS[$kind], 'text' => $report[$kind]['text']]);
            }
        }
        if ($report['disk']['level'] === 'crit' && ! in_array($kind, self::DISKLESS, true)) {
            return __('The disk quota is full (:text). Free up space or upgrade the plan.', ['text' => $report['disk']['text']]);
        }

        return null;
    }

    /**
     * "2 / 5"、"18,2 GB / 20 GB"、"3 / Unlimited"。
     */
    public function text(string $key, ?int $used, ?int $limit): string
    {
        $bytes = in_array($key, ['disk', 'traffic'], true);
        $fmt = fn (int $n) => $bytes ? Bytes::format($n) : Num::format($n, 0);

        return ($used === null ? '—' : $fmt($used)).' / '.($limit === null ? __('Unlimited') : $fmt($limit));
    }

    /**
     * 用量需要关注（warn 或 crit）的客户，供菜单和
     * 仪表盘使用。每分钟最多统计一次。
     */
    public function attentionCount(): int
    {
        return Cache::remember('cpx.customers.attention', 60, fn () => Customer::with('package')->get()
            ->filter(fn (Customer $c) => self::worst($this->report($c)) !== 'ok')->count());
    }

    /**
     * 用量或限额变化后清除缓存的计数。
     */
    public static function forget(): void
    {
        Cache::forget('cpx.customers.attention');
    }
}
