<?php

namespace App\Livewire\Attributes;

use Attribute;

/**
 * 标记每个已登录账户都可使用的 Livewire 组件：
 * 它仅作用于账户本身（账户安全）。
 */
#[Attribute(Attribute::TARGET_CLASS)]
final class ForEveryAccount {}
