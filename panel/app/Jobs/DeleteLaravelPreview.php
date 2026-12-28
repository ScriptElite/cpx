<?php

namespace App\Jobs;

use App\Models\DnsZone;
use App\Models\LaravelPreview;
use App\Services\Dns\Zones;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * 移除预览环境：其站点随其应用、文件、SQLite 数据库和证书一起
 * 删除，然后删除该应用 DNS 区域中的相关记录。
 */
class DeleteLaravelPreview implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(public LaravelPreview $preview) {}

    public function handle(Zones $zones): void
    {
        $preview = $this->preview->fresh(['app.site', 'site']);
        if ($preview === null) {
            return;
        }
        $domain = $preview->domain();
        if ($preview->site !== null) {
            DeleteSite::dispatchSync($preview->site, removeUser: false);
            if ($preview->site->fresh() !== null) {
                $preview->update(['status' => 'failed', 'error' => __('The preview site could not be deleted: :last_error', ['last_error' => $preview->site->fresh()->last_error])]);

                return;
            }
        }
        $parent = $zones->parentZone($domain);
        if ($parent instanceof DnsZone) {
            $label = substr($domain, 0, -strlen('.'.$parent->name));
            if ($parent->records()->whereIn('name', [$label, 'www.'.$label])->exists()) {
                $zones->change($parent, fn (DnsZone $zone) => $zone->records()->whereIn('name', [$label, 'www.'.$label])->whereIn('type', ['A', 'AAAA', 'CNAME'])->delete());
            }
        }
        $preview->delete();
    }
}
