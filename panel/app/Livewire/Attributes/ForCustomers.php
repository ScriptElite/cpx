<?php

namespace App\Livewire\Attributes;

use Attribute;

/**
 * 标记客户也可使用的 Livewire 组件（仅在其自己的站点上；
 * 组件会限定查询范围）。没有该标记的组件仅限管理员使用。
 *
 * feature：组件所需的套餐功能（Package::FEATURES）。
 * except：仅管理员可调用的方法。
 */
#[Attribute(Attribute::TARGET_CLASS)]
final class ForCustomers
{
    /**
     * @param  list<string>  $except
     */
    public function __construct(
        public ?string $feature = null,
        public array $except = [],
    ) {}
}
