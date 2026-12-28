<?php

namespace App\Support;

use Illuminate\Translation\Translator as BaseTranslator;

/**
 * Laravel 的翻译器，针对面板的多语言做了三处改动：
 *
 * - 固定标签形式的占位符值（角色、时长、来自常量的标签名）会随其所在的
 *   整句一起翻译；
 * - 通过 __() 读取的带复数形式的多行文本（":sites site|:sites sites"）
 *   会按占位符中按 key 出现顺序选取的第一个数字来决定使用哪种形式，
 *   因此 "__(':sites site|:sites sites', [...])" 无需调用 trans_choice()；
 * - :Attribute 会将首字母大写（worker → Worker）。
 */
class Translator extends BaseTranslator
{
    public static function from(BaseTranslator $translator): self
    {
        $self = new self($translator->getLoader(), $translator->getLocale());
        $self->setFallback($translator->getFallback());

        return $self;
    }

    /**
     * @param  string  $key
     * @param  array<string, mixed>  $replace
     * @param  string|null  $locale
     * @param  bool  $fallback
     * @return string|array<mixed>
     */
    public function get($key, array $replace = [], $locale = null, $fallback = true)
    {
        if ($replace === [] || ! is_string($key)) {
            return parent::get($key, $replace, $locale, $fallback);
        }
        $line = parent::get($key, [], $locale, $fallback);
        if (! is_string($line)) {
            return parent::get($key, $replace, $locale, $fallback);
        }
        if (str_contains($line, '|')) {
            // 没有数字时，复数形式读起来最自然（“sites”）。
            $line = $this->getSelector()->choose($line, self::countIn($key, $replace) ?? 2, $locale ?: $this->locale);
        }

        return $this->makeReplacements($line, $replace);
    }

    /**
     * 第一个数值型占位符的值，按其在 key 中出现的顺序选取。
     *
     * @param  array<string, mixed>  $replace
     */
    public static function countIn(string $key, array $replace): ?int
    {
        $best = null;
        foreach ($replace as $name => $value) {
            $at = strpos($key, ':'.$name);
            // 格式化后的数字也算数：“1.234” 表示多个，“1” 表示一个。
            if ($at === false || ! (is_int($value) || is_float($value) || (is_string($value) && preg_match('/^\d[\d.,]*$/', $value)))) {
                continue;
            }
            if ($best === null || $at < $best[0]) {
                $best = [$at, is_string($value) ? (int) preg_replace('/\D/', '', $value) : (int) $value];
            }
        }

        return $best[1] ?? null;
    }

    /**
     * @param  string  $line
     * @param  array<string, mixed>  $replace
     * @return string
     */
    protected function makeReplacements($line, array $replace)
    {
        foreach ($replace as $key => $value) {
            if (is_string($value)) {
                $replace[$key] = Locales::label($value);
            }
        }

        return parent::makeReplacements($line, $replace);
    }
}
