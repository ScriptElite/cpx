<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * 排队任务在其工作进程运行期间被停止（参见 RunningJobs）。
 */
class JobInterrupted extends RuntimeException
{
    public function __construct()
    {
        parent::__construct(__('The panel\'s job queue was stopped while this job ran (a panel update or a restart).'));
    }
}
