<?php

namespace App\Models\Concerns;

use App\Jobs\SyncMailSenders as SyncJob;
use App\Services\Mail\MailSettings;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * 更改会改变站点可发信域名的模型会排队执行 SyncMailSenders；只有对
 * SENDER_FIELDS 的更改才算数，且仅在邮件服务器已配置好之后（配置过程
 * 会发送它们）。该任务唯一，因此会在更改提交后派发：对于被回滚的更改，
 * 不会获取其锁。
 */
trait SyncsMailSenders
{
    protected static function bootSyncsMailSenders(): void
    {
        $sync = function () {
            if (app(MailSettings::class)->isSetUp()) {
                DB::afterCommit(fn () => SyncJob::dispatch());
            }
        };
        static::created($sync);
        static::updated(function (Model $model) use ($sync) {
            if ($model->wasChanged(static::SENDER_FIELDS)) {
                $sync();
            }
        });
        static::deleted($sync);
    }
}
