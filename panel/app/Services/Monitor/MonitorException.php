<?php

namespace App\Services\Monitor;

use RuntimeException;

/**
 * 无法按请求执行的监控操作；消息面向提出请求的人（或 AI）。
 */
class MonitorException extends RuntimeException {}
