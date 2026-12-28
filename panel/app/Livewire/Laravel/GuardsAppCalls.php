<?php

namespace App\Livewire\Laravel;

/**
 * Laravel 应用页面上的组件。对其的每次调用都会根据调用者
 * 在该应用上的角色进行校验：view、operate 或
 * manage（见 User::canOnApp）。
 *
 * 各模型类在 VIEW_METHODS 中列出任何能看到该应用的人都可以调用的方法，
 * 在 MANAGE_METHODS 中列出仅所有者可以调用的方法；
 * 其余所有方法都需要 operate。
 */
trait GuardsAppCalls
{
    public function ability(string $method): string
    {
        // Livewire 自身的调用：$refresh、$set、__dispatch 等。
        if (str_starts_with($method, '$') || str_starts_with($method, '__') || $method === 'readRun') {
            return 'view';
        }
        if (in_array($method, static::VIEW_METHODS, true)) {
            return 'view';
        }

        return in_array($method, static::MANAGE_METHODS, true) ? 'manage' : 'operate';
    }
}
