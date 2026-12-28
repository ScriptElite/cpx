<?php

namespace App\Services\Queue;

use App\Exceptions\JobInterrupted;
use App\Support\Locales;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Queue\DatabaseQueue;
use Illuminate\Queue\Jobs\DatabaseJob;
use Illuminate\Queue\Jobs\DatabaseJobRecord;
use Illuminate\Support\Facades\DB;
use stdClass;
use Throwable;

/**
 * 区分正在运行的队列任务与工作进程已消失的任务。
 *
 * 工作进程执行任务期间会持有一个以任务命名的 PostgreSQL 咨询锁，
 * 而 PostgreSQL 会在工作进程连接关闭时释放该锁。若某任务仍被标记为已领取
 * 但其锁已空闲，说明它被中途停止的工作进程遗弃了：例如面板更新、队列重启
 * 或崩溃。此类任务会立即置为失败，以便其 failed() 记录下发生的情况
 * （删除站点时会显示“删除已中断”并可以重新开始），而不是让队列等待
 * retry_after（备份队列为 12 小时）超时，同时站点卡在“正在删除”状态。
 */
class RunningJobs
{
    /** 锁键的高位部分（“SFJB”），以便与其他锁区分。 */
    private const LOCK = 0x53464A42;

    /** 最近领取的任务可能尚未持有其锁。 */
    private const GRACE_SECONDS = 60;

    /**
     * 在工作进程开始执行任务时调用。
     */
    public function started(Job $job): void
    {
        if ($job instanceof DatabaseJob) {
            DB::select('select pg_advisory_lock(?)', [self::key($job->getJobId())]);
        }
    }

    /**
     * 在工作进程结束某个任务时调用，无论其如何结束。
     */
    public function finished(Job $job): void
    {
        if (! $job instanceof DatabaseJob) {
            return;
        }
        try {
            DB::select('select pg_advisory_unlock(?)', [self::key($job->getJobId())]);
        } catch (Throwable) {
            // 任务留下的一条不可用连接：锁会随之消失，
            // 且该任务的 id 不会再被使用。
        }
    }

    /**
     * 当某个工作进程正在执行 $queue 的任务时为 true。
     */
    public function busy(string $queue): bool
    {
        $taken = DB::table($this->table())->where('queue', $queue)->whereNotNull('reserved_at')->get(['id', 'reserved_at']);
        foreach ($taken as $row) {
            if ($row->reserved_at >= now()->getTimestamp() - self::GRACE_SECONDS || $this->held((int) $row->id)) {
                return true;
            }
        }

        return false;
    }

    /**
     * 将执行中途因工作进程停止而遗留的任务置为失败；返回数量。
     */
    public function recover(): int
    {
        $count = 0;
        $taken = DB::table($this->table())->whereNotNull('reserved_at')
            ->where('reserved_at', '<', now()->getTimestamp() - self::GRACE_SECONDS)->get();
        foreach ($taken as $row) {
            $key = self::key((int) $row->id);
            if (! DB::selectOne('select pg_try_advisory_lock(?) as ok', [$key])->ok) {
                continue;
            }
            try {
                // 仍是同一次领取：工作进程可能在 retry_after 到期后
                // 再次领取了该任务。
                $fresh = DB::table($this->table())->where('id', $row->id)->first();
                if ($fresh !== null && $fresh->reserved_at === $row->reserved_at) {
                    $this->fail($fresh);
                    $count++;
                }
            } finally {
                DB::select('select pg_advisory_unlock(?)', [$key]);
            }
        }

        return $count;
    }

    /**
     * 按工作进程的方式将任务置为失败：执行其 failed()，并将其列入失败
     * 任务（php artisan queue:failed）。
     */
    private function fail(stdClass $row): void
    {
        $connection = $this->connectionFor($row->queue);
        // 使用启动该任务的人的语言，与它运行时一致。
        Locales::apply(json_decode($row->payload, true)['locale'] ?? Locales::serverDefault());
        $e = new JobInterrupted;
        $queue = new DatabaseQueue(DB::connection(), $this->table(), $row->queue);
        $queue->setContainer(app());
        $queue->setConnectionName($connection);
        try {
            (new DatabaseJob(app(), $queue, new DatabaseJobRecord($row), $connection, $row->queue))->fail($e);
        } catch (ModelNotFoundException) {
            // 任务处理的对象已不存在（例如删除进行到一半）；没有可标记的内容。
        } catch (Throwable $t) {
            // 任务的 failed() 出错；但该任务仍会从队列中移除。
            report($t);
        }
        app('queue.failer')->log($connection, $row->queue, $row->payload, $e);
    }

    /**
     * 是否有某个连接持有任务 $id 的锁。
     */
    private function held(int $id): bool
    {
        $key = self::key($id);

        return DB::table('pg_locks')->where('locktype', 'advisory')->where('granted', true)->where('objsubid', 1)
            ->whereRaw('classid::bigint = ? and objid::bigint = ?', [$key >> 32, $key & 0xFFFFFFFF])->exists();
    }

    /**
     * 工作进程执行任务 $id 期间持有的咨询锁。
     */
    public static function key(int|string $id): int
    {
        return (self::LOCK << 32) | ((int) $id & 0xFFFFFFFF);
    }

    /**
     * 其工作进程负责领取 $queue 任务的队列连接。
     */
    private function connectionFor(string $queue): string
    {
        foreach ((array) config('queue.connections') as $name => $c) {
            if (($c['driver'] ?? null) === 'database' && ($c['queue'] ?? null) === $queue) {
                return $name;
            }
        }

        return 'database';
    }

    private function table(): string
    {
        return (string) config('queue.connections.database.table', 'jobs');
    }
}
