<?php

namespace App\Services\Ai;

use RuntimeException;

/**
 * 一次对 Claude 的失败请求，带有面向面板的消息。
 */
class ClaudeException extends RuntimeException {}
