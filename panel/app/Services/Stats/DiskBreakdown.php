<?php

namespace App\Services\Stats;

use App\Models\BackupItem;
use App\Models\Customer;
use App\Models\Database;
use App\Models\LaravelBackup;
use App\Models\Mailbox;
use App\Models\Site;
use Illuminate\Support\Carbon;

/**
 * 站点或客户的磁盘空间由什么组成：Web 文件、邮件、数据库和应用备份，
 * 即磁盘配额所统计的部分（Quotas::usage）。服务器自身备份中的副本单独显示；
 * 它们属于托管服务商，不计入配额。
 */
class DiskBreakdown
{
    /** 各部分：key => [标签, 提示]。 */
    public const PARTS = [
        'web' => ['Web files', 'The site\'s folder: everything except public_html, subdomains and logs'],
        'mail' => ['Email', 'Messages in the mailboxes'],
        'databases' => ['Databases', 'Tables of the databases linked to the site'],
        'backups' => ['App backups', 'The Laravel application\'s own backups'],
    ];

    /**
     * 站点各部分占用的字节数（从未测量时为 null），以及其在服务器备份中
     * 副本的大小。
     *
     * @return array{parts: array<string, ?int>, total: int, server_backups: int, measured_at: ?Carbon}
     */
    public function site(Site $site): array
    {
        $site->loadMissing('systemUser', 'mailDomain', 'laravelApp');
        $mail = $site->mailDomain ? (int) Mailbox::where('mail_domain_id', $site->mailDomain->id)->sum('usage_bytes') : 0;
        $parts = [
            'web' => $site->disk_bytes === null ? null : (int) $site->disk_bytes,
            'mail' => $mail,
            'databases' => (int) Database::where('site_id', $site->id)->sum('size_bytes'),
            'backups' => $site->laravelApp ? (int) LaravelBackup::where('laravel_app_id', $site->laravelApp->id)->sum('size') : 0,
        ];

        return [
            'parts' => $parts,
            'total' => array_sum(array_map('intval', $parts)),
            'server_backups' => (int) BackupItem::where('site_id', $site->id)->where('status', 'succeeded')->whereHas('backup', fn ($q) => $q->usable())->sum('size'),
            'measured_at' => $site->systemUser?->disk_measured_at,
        ];
    }

    /**
     * 客户的各部分占用（合计即磁盘配额的用量），以及其每个站点的相同部分。
     *
     * @return array{parts: array<string, int>, total: int, other: int, sites: list<array{site: Site, parts: array<string, ?int>, total: int}>}
     */
    public function customer(Customer $customer): array
    {
        $accounts = $customer->systemUsers()->pluck('id');
        $sites = Site::whereIn('system_user_id', $accounts)->whereDoesntHave('preview')->with('systemUser', 'mailDomain', 'laravelApp')->orderBy('domain')->get();
        $siteIds = Site::whereIn('system_user_id', $accounts)->pluck('id');
        $parts = [
            'web' => (int) $customer->systemUsers()->sum('disk_bytes'),
            'mail' => (int) Mailbox::whereHas('domain', fn ($d) => $d->whereIn('site_id', $siteIds))->sum('usage_bytes'),
            'databases' => (int) Database::withTrashed()->whereIn('system_user_id', $accounts)->sum('size_bytes'),
            'backups' => (int) LaravelBackup::whereHas('app', fn ($a) => $a->whereIn('site_id', $siteIds))->sum('size'),
        ];
        $rows = $sites->map(function (Site $site) {
            $s = $this->site($site);

            return ['site' => $site, 'parts' => $s['parts'], 'total' => $s['total']];
        })->all();

        return [
            'parts' => $parts,
            'total' => array_sum($parts),
            // 主目录中位于各站点文件夹之外的文件。
            'other' => max(0, $parts['web'] - (int) $sites->sum('disk_bytes')),
            'sites' => $rows,
        ];
    }
}
