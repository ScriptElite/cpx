<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * 面板通知管理员的一个问题：在出现时通知一次，在恢复时再通知一次。
 */
#[Fillable(['kind', 'key', 'title', 'detail', 'texts', 'url', 'state', 'sent', 'error', 'opened_at', 'resolved_at'])]
class NotificationEvent extends Model
{
    /** 种类：key => [名称, 通知管理员的时机]。 */
    public const KINDS = [
        'certificate' => ['SSL certificates', 'When a certificate cannot be issued or renewed, or is about to expire'],
        'backup' => ['Backups', 'When a server backup fails, a scheduled backup does not start, or a destination cannot be reached'],
        'update' => ['Updates', 'When a new Cpx version is out or an update fails'],
        'disk' => ['Disk', 'When the server disk is 90% full or a customer goes over their disk quota'],
        'traffic' => ['Traffic', 'When a customer goes over their plan\'s monthly traffic limit (sites keep running)'],
        'service' => ['Services', 'When a service such as Nginx, PHP-FPM, MySQL or mail stops'],
        'site' => ['Sites', 'When a site does not respond, or returns a 5xx error, on two checks in a row (about 2 minutes); sites in maintenance mode and suspended sites excepted'],
        'deploy' => ['Deployments', 'When a Laravel or Git deployment fails, or is rolled back automatically because of the health check'],
        'cron' => ['Scheduled tasks', 'When a scheduled task, or a task of a Laravel scheduler, fails 3 times in a row'],
        'queue' => ['Queues and processes', 'When a queue worker or process (Horizon, Reverb, Octane) crashes 5 times in 10 minutes, or stops'],
    ];

    protected function casts(): array
    {
        return [
            'sent' => 'array',
            'texts' => 'array',
            'opened_at' => 'datetime',
            'resolved_at' => 'datetime',
        ];
    }

    public function kindName(): string
    {
        return __(self::KINDS[$this->kind][0] ?? $this->kind);
    }

    /**
     * 返回 $locale 下的标题（默认为读者的语言）；title 保存的是
     * 历史遗留文本。
     */
    public function titleIn(?string $locale = null): string
    {
        return $this->texts[$locale ?? app()->getLocale()]['title'] ?? $this->title;
    }

    public function detailIn(?string $locale = null): ?string
    {
        return $this->texts[$locale ?? app()->getLocale()]['detail'] ?? $this->detail;
    }
}
