<?php

namespace App\Services\Laravel;

use InvalidArgumentException;

/**
 * 将面板中键入的命令拆分为参数，引号和反斜杠的处理与 shell 相同，
 * 但不启动 shell：管道、重定向和变量都会作为普通文本原样传递。
 */
final class CommandLine
{
    /** 命令可以使用的工具，按 agent 中的命名。 */
    public const TOOLS = ['artisan', 'composer', 'npm', 'pnpm', 'yarn', 'bun'];

    /**
     * @return list<string>
     *
     * @throws InvalidArgumentException 引号未闭合时抛出
     */
    public static function split(string $line): array
    {
        $args = [];
        $current = '';
        $inArg = false;
        $quote = null;
        $length = strlen($line);
        for ($i = 0; $i < $length; $i++) {
            $c = $line[$i];
            if ($quote === "'") {
                if ($c === "'") {
                    $quote = null;
                } else {
                    $current .= $c;
                }

                continue;
            }
            if ($c === '\\' && $i + 1 < $length && ($quote === null || in_array($line[$i + 1], ['"', '\\', '$', '`'], true))) {
                $current .= $line[++$i];
                $inArg = true;

                continue;
            }
            if ($quote === '"') {
                if ($c === '"') {
                    $quote = null;
                } else {
                    $current .= $c;
                }

                continue;
            }
            if ($c === "'" || $c === '"') {
                $quote = $c;
                $inArg = true;

                continue;
            }
            if (ctype_space($c)) {
                if ($inArg) {
                    $args[] = $current;
                    $current = '';
                    $inArg = false;
                }

                continue;
            }
            $current .= $c;
            $inArg = true;
        }
        if ($quote !== null) {
            throw new InvalidArgumentException(__('There is an unclosed quote.'));
        }
        if ($inArg) {
            $args[] = $current;
        }

        return $args;
    }

    /**
     * 工具在参数之前的书写方式，与面板中显示的一致。
     */
    public static function prefix(string $tool): string
    {
        return $tool === 'artisan' ? 'php artisan' : $tool;
    }
}
