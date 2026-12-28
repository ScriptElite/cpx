// Package hostname 按代理各部分的预期校验 DNS 主机名：
// 小写 ASCII（国际化名称使用 punycode）、至少两个标签，
// 以及真实的顶级域名。
package hostname

import (
	"fmt"
	"regexp"
	"strings"
)

var (
	labelRe = regexp.MustCompile(`^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?$`)
	tldRe   = regexp.MustCompile(`^([a-z]{2,63}|xn--[a-z0-9-]{1,59})$`)
)

// Validate 校验形如 coffeeworkshop.example 的主机名。
func Validate(d string) error {
	if d == "" {
		return fmt.Errorf("domain is required")
	}
	if len(d) > 253 {
		return fmt.Errorf("domain %q is too long", d)
	}
	labels := strings.Split(d, ".")
	if len(labels) < 2 {
		return fmt.Errorf("domain %q needs at least two labels", d)
	}
	for _, l := range labels {
		if !labelRe.MatchString(l) {
			return fmt.Errorf("domain %q is not a valid host name", d)
		}
	}
	if !tldRe.MatchString(labels[len(labels)-1]) {
		return fmt.Errorf("domain %q has an invalid top-level domain", d)
	}
	return nil
}
