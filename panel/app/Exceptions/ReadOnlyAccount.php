<?php

namespace App\Exceptions;

use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * 只读管理员尝试进行修改。
 */
class ReadOnlyAccount extends HttpException
{
    public const MESSAGE = 'You cannot make changes with a read-only account. A full administrator can change your role.';

    public function __construct()
    {
        parent::__construct(403, __(self::MESSAGE));
    }
}
