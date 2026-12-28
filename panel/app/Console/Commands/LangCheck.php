<?php

namespace App\Console\Commands;

use App\Support\LangCheck as Checker;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * 当 lang/zh.json 缺少面板使用的键、保留了无人使用的键、改动了某个键的
 * 占位符，或某个视图的 HTML 中写入了旧语言/历史遗留文本时，检查失败。
 * 在 CI 中与 Pint 一同运行。
 */
#[Signature('cpx:lang-check {--agent= : The agent\'s source folder, for labels the agent sends (default ../agent)} {--wanted : Only print the keys lang/en.json should have, as JSON}')]
#[Description('Check the panel\'s translations')]
class LangCheck extends Command
{
    public function handle(): int
    {
        $checker = new Checker(base_path(), $this->option('agent') ?? base_path('../agent'));
        if ($this->option('wanted')) {
            $this->line((string) json_encode($checker->wanted(), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        }

        $result = $checker->run();
        $failed = false;
        foreach ($result['missing'] as $key => $where) {
            $this->line("missing  {$key}  (".implode(', ', array_slice($where, 0, 2)).')');
            $failed = true;
        }
        foreach ($result['unused'] as $key) {
            $this->line("unused   {$key}");
            $failed = true;
        }
        foreach ($result['placeholders'] as $problem) {
            $this->line("mismatch {$problem}");
            $failed = true;
        }
        foreach ($result['hard_coded'] as $text) {
            $this->line("text     {$text}");
            $failed = true;
        }
        if ($failed) {
            $this->error(sprintf('Translations: %d missing, %d unused, %d placeholder mismatches, %d leftover texts in views.',
                count($result['missing']), count($result['unused']), count($result['placeholders']), count($result['hard_coded'])));

            return self::FAILURE;
        }
        $this->info('Translations are complete.');

        return self::SUCCESS;
    }
}
