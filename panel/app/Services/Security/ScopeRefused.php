<?php

namespace App\Services\Security;

use App\Services\Monitor\MonitorException;

/**
 * 整个服务器不能成为国家封禁的作用范围：调用方所在的国家被封禁，
 * 调用方自己也会被挡在门外。
 */
class ScopeRefused extends MonitorException {}
