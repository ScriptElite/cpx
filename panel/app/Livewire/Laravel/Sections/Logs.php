<?php

namespace App\Livewire\Laravel\Sections;

use App\Services\Laravel\LogParser;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Lazy;

/**
 * 应用自身的日志（storage/logs），最新的条目在前，
 * 支持级别筛选、搜索和实时跟随。
 */
#[Lazy]
class Logs extends Section
{
    /** 读取日志文件末尾的字节数。 */
    public const BYTES = 512 * 1024;

    public string $file = '';

    /** 显示的最低级别；为空表示全部。 */
    public string $level = '';

    public string $search = '';

    public bool $follow = false;

    public function render(): View
    {
        $app = $this->app();
        $logs = $this->agent('laravel.logs', $app->agentApp() + ['file' => $this->file, 'bytes' => self::BYTES], []);
        $this->file = (string) ($logs['file'] ?? $this->file);
        $entries = collect(LogParser::parse((string) ($logs['content'] ?? '')))
            ->when($this->level !== '', fn ($c) => $c->filter(fn ($e) => LogParser::atLeast($e['level'], $this->level)))
            ->when(trim($this->search) !== '', fn ($c) => $c->filter(fn ($e) => mb_stripos($e['message'].' '.$e['detail'], trim($this->search)) !== false))
            ->take(300)
            ->values();

        return view('livewire.laravel.sections.logs', [
            'files' => $logs['files'] ?? [],
            'entries' => $entries,
            'truncated' => (bool) ($logs['truncated'] ?? false),
            'canFixMail' => auth()->user()->canOnApp($app, 'operate'),
        ]);
    }
}
