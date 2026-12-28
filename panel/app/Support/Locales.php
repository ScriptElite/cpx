<?php

namespace App\Support;

use App\Models\User;
use Closure;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\HtmlString;

/**
 * 面板的语言：一次请求、一个人或一条消息使用的是哪种语言，
 * 以及带标记的句子。
 *
 * 英语是源语言。视图和代码以英文文本调用 __()；
 * lang/zh.json 保存中文。个人选择优先，其次是服务器默认值。
 * API 则遵循 Accept-Language。
 */
final class Locales
{
    /**
     * code => 该语言自身的名称。
     *
     * @return array<string, string>
     */
    public static function all(): array
    {
        return (array) config('cpx.locales');
    }

    public static function supports(?string $locale): bool
    {
        return $locale !== null && isset(self::all()[$locale]);
    }

    /**
     * 服务器的默认语言（设置 → 常规）。
     */
    public static function serverDefault(): string
    {
        $locale = (string) config('cpx.locale');

        return self::supports($locale) ? $locale : 'en';
    }

    /**
     * AI 提示词中使用的该语言名称。
     */
    public static function name(?string $locale): string
    {
        return match ($locale) {
            'zh' => 'Chinese',
            default => 'English',
        };
    }

    /**
     * 用户阅读面板和邮件时使用的语言。
     */
    public static function forUser(?User $user): string
    {
        return self::supports($user?->locale) ? $user->locale : self::serverDefault();
    }

    /**
     * 根据浏览器的 Accept-Language 选出面板支持的最佳语言；
     * 若都不支持则返回 null。
     */
    public static function fromBrowser(Request $request): ?string
    {
        foreach ($request->getLanguages() as $language) {
            $code = strtolower(substr(str_replace('-', '_', $language), 0, 2));
            if (self::supports($code)) {
                return $code;
            }
        }

        return null;
    }

    /**
     * 将本次请求、任务或命令切换到 $locale，包括日期。
     */
    public static function apply(string $locale): void
    {
        $locale = self::supports($locale) ? $locale : self::serverDefault();
        app()->setLocale($locale);
        Carbon::setLocale($locale);
    }

    /**
     * 在 $locale 下运行 $callback，然后切回原语言：用于为他人撰写的
     * 邮件和其他文本。
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public static function using(?string $locale, Closure $callback): mixed
    {
        $previous = app()->getLocale();
        self::apply($locale ?? self::serverDefault());
        try {
            return $callback();
        } finally {
            self::apply($previous);
        }
    }

    /**
     * 为展示时未用 __() 包裹的固定标签返回读者语言的对应词：
     * Blade 回显（{{ }}）会经过这里，因此常量、徽章以及 agent 列表中的
     * 标签（标签页、角色、服务名）也会以英文输出，占位符值同理
     * （Translator、html()）。只有 lang/<locale>.json 中完全相同的键
     * 会被替换，其余内容原样显示。
     */
    public static function label(mixed $value): mixed
    {
        static $lines = [];
        if (! is_string($value) || $value === '') {
            return $value;
        }
        $locale = app()->getLocale();
        $lines[$locale] ??= app('translator')->getLoader()->load($locale, '*', '*');

        return $lines[$locale][$value] ?? $value;
    }

    /**
     * 将按撰写者语言保存的文本（活动日志）转换为读者语言：面板的固定
     * 句子（“Signed in to the panel.”）会被替换，其他内容按原样显示。
     */
    public static function reword(string $text): string
    {
        return self::label($text);
    }

    /**
     * 供 <x-t> 使用的已翻译句子，占位符中可含标记：句子和普通值会被转义，
     * Htmlable 值（插槽）保持原样。$text 来自 HTML 属性，因此查找前会先
     * 解码其实体（&quot;）。提供 $count 时该行按复数处理（trans_choice）。
     *
     * @param  array<string, mixed>  $values
     */
    public static function html(string $text, array $values = [], ?int $count = null): HtmlString
    {
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5);
        $count ??= str_contains(__($text), '|') ? (Translator::countIn($text, $values) ?? 2) : null;
        $line = e($count === null ? __($text) : trans_choice($text, $count, ['count' => $count]));
        $replace = [];
        foreach ($values as $key => $value) {
            $replace[':'.$key] = $value instanceof Htmlable ? trim($value->toHtml()) : e((string) self::label($value));
        }
        // 较长的名称优先，避免 :site 吞掉 :site_name。
        uksort($replace, fn ($a, $b) => mb_strlen($b) <=> mb_strlen($a));

        return new HtmlString(strtr($line, $replace));
    }
}
