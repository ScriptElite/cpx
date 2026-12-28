<?php

namespace App\Support;

use Illuminate\View\Compilers\BladeCompiler;

/**
 * 检查面板的翻译（cpx:lang-check，在 CI 中运行）：
 *
 * - 英语是源语言：视图和代码保存英文文本，因此 PHP、编译后的 Blade 以及
 *   agent 的标签中不得残留旧语言字母（下方允许清单除外）；
 * - 代码中用到的每个键（__()、trans_choice()、<x-t text>）在 lang/zh.json
 *   中都有对应中文；
 * - lang/zh.json 中没有无人使用的键（agent 发送的标签会保留：面板显示
 *   它们时会翻译），并且每行中文都保留键中的 :placeholders；"|" 用于
 *   分隔复数形式，英文键和中文中皆是如此。
 *
 * 英语是源语言：仅见于旧语言的字母表示某段文字尚未迁移为英文。
 * 下方的允许清单列出有意保留的例外。
 */
final class LangCheck
{
    /** 旧语言字母：表示文本尚未迁移为英文。 */
    private const TURKISH = '/[\x{00e7}\x{011f}\x{0131}\x{00f6}\x{015f}\x{00fc}\x{00c7}\x{011e}\x{0130}\x{00d6}\x{015e}\x{00dc}]/u';

    /**
     * 不属于面板文本的旧语言字面量，按所在位置列出。
     *
     * @var array<string, string>
     */
    private const IGNORE = [
        'app/Support/LangCheck.php' => 'this check',
        // 面板用于匹配的 agent 消息的旧语言原文（如有）。
        'app/Services/Agent/AgentException.php' => 'agent message matching',
    ];

    /**
     * 无论出现在哪里都刻意保留为旧语言的字面量。
     *
     * @var list<string>
     */
    private const IGNORE_TEXT = [];

    /**
     * agent 发送、面板通过 Locales::label() 显示的标签：它们不是本代码中的
     * 字面量，但显示时会使用其中文。
     *
     * @var list<string>
     */
    private const AGENT_LABELS = [
        'ClamAV (virus scanner)',
        'ClamAV signature updater',
        'Cron (scheduled tasks)',
        'Dovecot (IMAP and POP3)',
        'Panel backup queue',
        'Panel job queue',
        'Panel scheduler',
        'Panel web server (Nginx)',
        'Postfix (sending and receiving mail)',
        'PowerDNS (DNS server)',
        'Redis (mail)',
        'Rspamd (spam filter)',
    ];

    /**
     * 运行时拼接出的键，即便没有字面量写出它们也会保留。
     *
     * @var list<string>
     */
    private const DYNAMIC = [
        // agent 按版本命名面板的 PostgreSQL 服务。
        '/^Panel database \(PostgreSQL \d+\)$/u',
        // 现成套餐的名称，由迁移写入。
        '/^(Starter|Professional|Business)$/u',
    ];

    /** @var array<string, list<string>> 键 => 使用它的位置 */
    private array $asked = [];

    /** @var array<string, list<string>> 旧语言字面量 => 所在位置 */
    private array $leftovers = [];

    /** @var array<string, true> 代码中的每个字面量 */
    private array $literals = [];

    /** @var list<string> 直接写进视图的旧语言文本 */
    private array $hardCoded = [];

    public function __construct(private readonly string $panel, private readonly ?string $agent = null) {}

    /**
     * @return array{missing: array<string, list<string>>, unused: list<string>, placeholders: list<string>, hard_coded: list<string>}
     */
    public function run(): array
    {
        foreach ($this->phpFiles() as $file) {
            $this->scanPhp((string) file_get_contents($file), $this->relative($file));
        }
        $compiler = app('blade.compiler');
        foreach ($this->files($this->panel.'/resources/views', '.blade.php') as $file) {
            $this->scanView($compiler, (string) file_get_contents($file), $this->relative($file));
        }
        if ($this->agent !== null && is_dir($this->agent)) {
            $this->scanGo();
        }

        $chinese = $this->chinese();
        $missing = [];
        foreach ($this->asked as $key => $where) {
            if (! isset($chinese[$key])) {
                $missing[$key] = $where;
            }
        }
        ksort($missing);

        $unused = [];
        $placeholders = [];
        foreach ($chinese as $key => $line) {
            if (! isset($this->asked[$key]) && ! isset($this->literals[$key]) && ! $this->dynamic($key) && ! in_array($key, self::AGENT_LABELS, true)) {
                $unused[] = $key;
            }
            if ($problem = $this->placeholderProblem($key, $line)) {
                $placeholders[] = $problem;
            }
        }

        // 仍带有旧语言字母的内容就是遗留未改的文本。
        foreach ($this->leftovers as $key => $where) {
            $this->hardCoded[] = implode(', ', $where).': '.mb_strimwidth($key, 0, 160, '…');
        }

        return ['missing' => $missing, 'unused' => $unused, 'placeholders' => $placeholders, 'hard_coded' => $this->hardCoded];
    }

    /**
     * 源语言是英语，因此无需查找。
     *
     * @return array<string, string>
     */
    public function english(): array
    {
        return [];
    }

    /**
     * @return array<string, string>
     */
    private function chinese(): array
    {
        $file = $this->panel.'/lang/zh.json';

        return is_file($file) ? (array) json_decode((string) file_get_contents($file), true, flags: JSON_THROW_ON_ERROR) : [];
    }

    /**
     * 代码中用到的全部键，用于生成 lang/zh.json。
     *
     * @return list<string>
     */
    public function wanted(): array
    {
        $this->run();
        $keys = array_keys($this->asked);
        sort($keys);

        return $keys;
    }

    private function scanPhp(string $source, string $where, bool $view = false): void
    {
        $tokens = token_get_all($source);
        $count = count($tokens);
        $significant = function (int $i, int $step) use ($tokens, $count): int {
            for ($j = $i + $step; $j >= 0 && $j < $count; $j += $step) {
                if (! is_array($tokens[$j]) || ! in_array($tokens[$j][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                    return $j;
                }
            }

            return -1;
        };
        foreach ($tokens as $i => $token) {
            if (is_array($token) && $token[0] === T_INLINE_HTML) {
                $this->checkHtml($token[1], $where, $token[2]);

                continue;
            }
            if (! is_array($token) || $token[0] !== T_CONSTANT_ENCAPSED_STRING) {
                continue;
            }
            $value = self::literal($token[1]);
            if ($value === null || $value === '') {
                continue;
            }
            $this->literals[$value] = true;
            // 视图中的字面量属性（<x-t :text="... ? '...' : '...'">）会保留
            // 其实体；Locales::html() 查找前会先解码。
            if ($view && str_contains($value, '&')) {
                $value = html_entity_decode($value, ENT_QUOTES | ENT_HTML5);
                $this->literals[$value] = true;
            }
            $before = $significant($i, -1);
            $function = $before >= 0 ? $significant($before, -1) : -1;
            $after = $significant($i, 1);
            $asked = $before >= 0 && $tokens[$before] === '(' && $function >= 0 && is_array($tokens[$function])
                && in_array($tokens[$function][1], ['__', 'trans_choice', 'trans'], true)
                && $after >= 0 && in_array($tokens[$after], [',', ')'], true);
            if ($asked) {
                $this->asked[$value][] = $where.':'.$token[2];
            } elseif (preg_match(self::TURKISH, $value) && ! $this->ignored($where)) {
                $this->leftovers[$value][] = $where.':'.$token[2];
            }
        }
    }

    private function scanView(BladeCompiler $compiler, string $source, string $where): void
    {
        // <x-t text="..."> 句子，查找前会先解码其实体。
        if (preg_match_all('/<x-t\b[^>]*?(?<![:\w-])text="([^"]*)"/s', $source, $m, PREG_OFFSET_CAPTURE)) {
            foreach ($m[1] as [$text, $offset]) {
                $key = html_entity_decode($text, ENT_QUOTES | ENT_HTML5);
                $this->asked[$key][] = $where.':'.(substr_count($source, "\n", 0, $offset) + 1);
                $this->literals[$text] = true;
            }
        }
        // 属性值是 HTML：组件的字面量属性以实体形式到达 PHP，
        // 因此两种写法都算作已使用。
        $compiled = $compiler->compileString($source);
        $this->scanPhp($compiled, $where, true);
    }

    /**
     * 标记编译后视图 HTML 中标签之间的旧语言文本（包括属性：
     * title="" 或 placeholder="" 同样是文本）。
     */
    private function checkHtml(string $html, string $where, int $line): void
    {
        if (! preg_match(self::TURKISH, $html) || $this->ignored($where)) {
            return;
        }
        foreach (preg_split('/\R/', $html) as $n => $text) {
            if (preg_match(self::TURKISH, $text) && ! $this->allowedHtml($text)) {
                $this->hardCoded[] = $where.' (compiled line '.($line + $n).'): '.trim(mb_strimwidth($text, 0, 160, '…'));
            }
        }
    }

    private function allowedHtml(string $text): bool
    {
        foreach (self::IGNORE_TEXT as $allowed) {
            $text = str_replace($allowed, '', $text);
        }

        return ! preg_match(self::TURKISH, $text);
    }

    private function scanGo(): void
    {
        foreach ($this->files($this->agent, '.go') as $file) {
            if (str_ends_with($file, '_test.go')) {
                continue;
            }
            if (preg_match_all('/"((?:[^"\\\\\n]|\\\\.)*)"|`([^`]*)`/', (string) file_get_contents($file), $m)) {
                foreach ($m[0] as $i => $_) {
                    $value = $m[1][$i] !== '' ? stripcslashes($m[1][$i]) : $m[2][$i];
                    if ($value !== '' && preg_match(self::TURKISH, $value)) {
                        $this->leftovers[$value][] = 'agent:'.basename($file);
                    }
                }
            }
        }
    }

    private function placeholderProblem(string $key, string $line): ?string
    {
        $names = fn (string $s) => array_values(array_unique(preg_match_all('/:([a-z_][a-z0-9_]*)/iu', $s, $m) ? array_map('strtolower', $m[1]) : []));
        $want = $names($key);
        sort($want);
        $forms = str_contains($line, '|') ? explode('|', $line) : [$line];
        foreach ($forms as $form) {
            $form = preg_replace('/^\s*(\{\d+\}|\[[\d*]+,[\d*]+\])\s*/', '', $form);
            $have = $names((string) $form);
            sort($have);
            // 单行中文可以省略数字（如 “one site”）。
            if (array_diff($have, $want) !== [] || (count($forms) === 1 && ! str_contains($key, '|') && $have !== $want)) {
                return "\"{$key}\" → \"{$line}\": placeholders differ";
            }
        }

        return null;
    }

    private function dynamic(string $key): bool
    {
        foreach (self::DYNAMIC as $pattern) {
            if (preg_match($pattern, $key)) {
                return true;
            }
        }

        return false;
    }

    private function ignored(string $where): bool
    {
        return isset(self::IGNORE[$where]);
    }

    /**
     * @return list<string>
     */
    private function phpFiles(): array
    {
        $files = $this->files($this->panel.'/app', '.php');
        foreach (['routes', 'config'] as $dir) {
            $files = [...$files, ...$this->files($this->panel.'/'.$dir, '.php')];
        }

        return $files;
    }

    /**
     * @return list<string>
     */
    private function files(string $dir, string $suffix): array
    {
        $files = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if (str_ends_with((string) $file, $suffix) && ! ($suffix === '.php' && str_ends_with((string) $file, '.blade.php'))) {
                $files[] = (string) $file;
            }
        }
        sort($files);

        return $files;
    }

    private function relative(string $file): string
    {
        return ltrim(substr($file, strlen($this->panel)), '/');
    }

    /**
     * 无插值的单引号或双引号 PHP 字面量的值，或 null。
     */
    private static function literal(string $source): ?string
    {
        if ($source[0] === "'") {
            return strtr(substr($source, 1, -1), ['\\\\' => '\\', "\\'" => "'"]);
        }
        if ($source[0] === '"' && ! str_contains($source, '$')) {
            return stripcslashes(substr($source, 1, -1));
        }

        return null;
    }
}
