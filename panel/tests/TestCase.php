<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // 测试默认以英语读取面板（phpunit.xml 将服务器默认语言设为 en），
        // 除非测试另行指定语言。API 遵循 Accept-Language，测试客户端声明中文。
        $this->withHeader('Accept-Language', 'zh-CN,zh;q=0.9');
    }
}
