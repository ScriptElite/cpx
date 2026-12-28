// Package i18n 将代理面向人员的消息（进度日志以及少量原样展示的说明）
// 转换为面板用户的语言。
//
// 英语是源语言：消息在代码中以英语编写，因此英语无需翻译目录。
// 面板会随每个请求发送其用户的语言（"locale"，与 "method" 并列）；
// rpc 将其放入上下文。供面板自身代码使用的错误保持英语。
package i18n

import (
	"context"
	"fmt"
)

type localeKey struct{}

// Default 是请求未指定语言时的消息语言。
const Default = "en"

// WithLocale 返回携带 locale 的 ctx。英语是源语言；
// 中文用于翻译组件进度日志。未知值回退到英语。
// 空的 locale 保持默认值。
func WithLocale(ctx context.Context, locale string) context.Context {
	if locale == "" {
		locale = Default
	} else if _, ok := catalogs[locale]; !ok {
		locale = "en"
	}
	return context.WithValue(ctx, localeKey{}, locale)
}

// Locale 是 ctx 携带的语言。
func Locale(ctx context.Context) string {
	if ctx != nil {
		if l, ok := ctx.Value(localeKey{}).(string); ok {
			return l
		}
	}
	return Default
}

// Translate 返回 ctx 语言下的消息。
func Translate(ctx context.Context, message string) string {
	return In(Locale(ctx), message)
}

// In 返回 locale 语言下的消息；当翻译目录中没有对应译文时，
// 返回消息本身。
func In(locale, message string) string {
	if c, ok := catalogs[locale]; ok && c != nil {
		if t, ok := c[message]; ok {
			return t
		}
	}
	return message
}

// T 以 ctx 的语言格式化英语 fmt 格式串。无参数时只做翻译，
// 因此结果仍可作为格式串使用。
func T(ctx context.Context, format string, a ...any) string {
	if len(a) == 0 {
		return Translate(ctx, format)
	}
	return fmt.Sprintf(Translate(ctx, format), a...)
}

// catalogs 保存各语言的翻译；英语是源语言，
// 无需翻译。
var catalogs = map[string]map[string]string{
	"en": nil,
	"zh": chinese,
}
