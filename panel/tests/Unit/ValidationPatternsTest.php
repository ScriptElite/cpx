<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * 模式无法编译的 `regex:` 规则会让 PHP 在验证器内部抛出异常，
 * 于是管理员得到 500 而不是提示信息。app/ 中以字面量
 * 写出的每个模式都必须能够编译。
 */
class ValidationPatternsTest extends TestCase
{
    public function test_every_literal_regex_rule_compiles(): void
    {
        $app = dirname(__DIR__, 2).'/app';
        $checked = 0;
        $broken = [];
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($app));
        foreach ($files as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $source = (string) file_get_contents($file->getPathname());
            preg_match_all("/'(?:not_)?regex:((?:[^'\\\\]|\\\\.)+)'/", $source, $matches);
            foreach ($matches[1] as $literal) {
                // 还原 PHP 单引号字符串转义。
                $pattern = strtr($literal, ['\\\\' => '\\', "\\'" => "'"]);
                $checked++;
                $error = null;
                set_error_handler(function (int $no, string $message) use (&$error): bool {
                    $error = $message;

                    return true;
                });
                $result = preg_match($pattern, '');
                restore_error_handler();
                if ($result === false || $error !== null) {
                    $broken[] = substr($file->getPathname(), strlen($app) + 1).': '.$pattern.' ('.($error ?? preg_last_error_msg()).')';
                }
            }
        }

        $this->assertGreaterThan(30, $checked);
        $this->assertSame([], $broken);
    }
}
