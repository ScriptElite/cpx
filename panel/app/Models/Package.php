<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * 一个主机套餐：客户可以使用（limits）和可以执行（features）的内容。
 * 客户实时读取其套餐，因此更改会立即对所有客户生效。
 */
#[Fillable(['name', 'is_default', 'max_sites', 'max_disk_mb', 'max_traffic_gb', 'max_mailboxes', 'max_databases', 'max_laravel_apps', 'max_backups', 'max_ftp_accounts', 'max_cron_jobs', 'max_subdomains', 'max_aliases',
    'php_versions', 'allow_laravel', 'allow_shell', 'allow_mail', 'allow_dns', 'allow_backups', 'allow_security', 'allow_php_settings', 'allow_ssh', 'max_php_memory_mb'])]
class Package extends Model
{
    use HasFactory;

    /** 限额：key => [字段, 标签, 数字后显示的单位]。 */
    public const LIMITS = [
        'sites' => ['max_sites', 'Site', ''],
        'disk' => ['max_disk_mb', 'Disk', 'GB'],
        'traffic' => ['max_traffic_gb', 'Traffic', 'GB/month'],
        'mailboxes' => ['max_mailboxes', 'Mailbox', ''],
        'databases' => ['max_databases', 'Database', ''],
        'laravel_apps' => ['max_laravel_apps', 'Laravel application', ''],
        'backups' => ['max_backups', 'Manual backup', ''],
        'ftp_accounts' => ['max_ftp_accounts', 'FTP account', ''],
        'cron_jobs' => ['max_cron_jobs', 'Scheduled task', ''],
        'subdomains' => ['max_subdomains', 'Subdomain', ''],
        'aliases' => ['max_aliases', 'Domain alias and redirect', ''],
    ];

    /** 功能：key => [字段, 标签, 说明]。 */
    public const FEATURES = [
        'laravel' => ['allow_laravel', 'Laravel toolkit', 'Installing Laravel applications, deployments, queues and processes'],
        'shell' => ['allow_shell', 'Command and Tinker access', 'Artisan, Composer and npm commands, Tinker in the browser'],
        'mail' => ['allow_mail', 'Email', 'Mailboxes, forwarders and webmail'],
        'dns' => ['allow_dns', 'DNS editing', 'Viewing and changing the DNS records of domains'],
        'backups' => ['allow_backups', 'Backups', 'Including sites in scheduled backups, taking, restoring and downloading backups'],
        'security' => ['allow_security', 'Site security', 'WAF mode and rule exceptions, security scan and fixes, password-protected folders'],
        'php' => ['allow_php_settings', 'PHP settings', 'The sites\' php.ini values, custom directives and PHP-FPM pool (the memory limit cannot exceed the plan\'s cap)'],
        'ssh' => ['allow_ssh', 'SSH access', 'SFTP as the site\'s user with an SSH key or a password, locked in its home folder (only an administrator turns on shell access)'],
    ];

    protected $attributes = [
        'is_default' => false,
        'allow_laravel' => true,
        'allow_shell' => false,
        'allow_mail' => true,
        'allow_dns' => true,
        'allow_backups' => true,
        'allow_security' => true,
        'allow_php_settings' => true,
        'allow_ssh' => true,
    ];

    protected function casts(): array
    {
        return [
            'is_default' => 'boolean',
            'php_versions' => 'array',
            'allow_laravel' => 'boolean',
            'allow_shell' => 'boolean',
            'allow_mail' => 'boolean',
            'allow_dns' => 'boolean',
            'allow_backups' => 'boolean',
            'allow_security' => 'boolean',
            'allow_php_settings' => 'boolean',
            'allow_ssh' => 'boolean',
            'max_php_memory_mb' => 'integer',
        ];
    }

    /**
     * @return HasMany<Customer, $this>
     */
    public function customers(): HasMany
    {
        return $this->hasMany(Customer::class);
    }

    public static function default(): ?self
    {
        return static::where('is_default', true)->first() ?? static::orderBy('id')->first();
    }

    /**
     * 以用量计量单位表示的限额（磁盘和流量以字节计）；null 表示不限。
     */
    public function limit(string $key): ?int
    {
        $value = $this->{self::LIMITS[$key][0]};
        if ($value === null) {
            return null;
        }

        return match ($key) {
            'disk' => (int) $value * 1024 * 1024,
            'traffic' => (int) $value * 1024 ** 3,
            default => (int) $value,
        };
    }

    public function allows(string $feature): bool
    {
        return (bool) $this->{self::FEATURES[$feature][0]};
    }

    /**
     * 已安装的 PHP 版本中，该套餐的站点可以使用的版本。
     *
     * @param  list<string>  $installed
     * @return list<string>
     */
    public function phpVersionsFrom(array $installed): array
    {
        if ($this->php_versions === null) {
            return array_values($installed);
        }

        return array_values(array_intersect($installed, $this->php_versions));
    }
}
