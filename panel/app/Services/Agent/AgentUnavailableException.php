<?php

namespace App\Services\Agent;

/**
 * 完全无法连接到 agent（未运行、socket 错误、无权限），
 * 区别于 agent 返回错误的情形。
 */
class AgentUnavailableException extends AgentException {}
