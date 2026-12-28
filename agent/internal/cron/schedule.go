package cron

import (
	"strconv"
	"strings"
)

// field 是 cron 调度五个字段之一。
type field struct {
	name     string
	min, max int
	// names 是该字段接受的三字母名称，从 min 开始。
	names []string
}

var fields = []field{
	{name: "minute", min: 0, max: 59},
	{name: "hour", min: 0, max: 23},
	{name: "day of month", min: 1, max: 31},
	{name: "month", min: 1, max: 12, names: []string{"jan", "feb", "mar", "apr", "may", "jun", "jul", "aug", "sep", "oct", "nov", "dec"}},
	// 0 和 7 都表示星期日。
	{name: "day of week", min: 0, max: 7, names: []string{"sun", "mon", "tue", "wed", "thu", "fri", "sat"}},
}

// NormalizeSchedule 检查五字段 cron 调度（"*/5 * * * *"、
// "30 3 * * mon-fri"）并返回使用单空格和小写
// 名称的形式。每个字段是以逗号分隔的 *、数字或名称、
// 范围 a-b，或步长 */n 或 a-b/n 的列表。
func NormalizeSchedule(s string) (string, error) {
	parts := strings.Fields(strings.ToLower(s))
	if len(parts) != len(fields) {
		return "", invalid("schedule %q must have 5 fields: minute, hour, day of month, month and day of week", s)
	}
	for i, p := range parts {
		if err := fields[i].check(p); err != nil {
			return "", invalid("schedule %q: %s", s, err.Error())
		}
	}
	return strings.Join(parts, " "), nil
}

func (f field) check(s string) error {
	if s == "" || len(s) > 100 {
		return invalid("the %s field is not valid", f.name)
	}
	for _, item := range strings.Split(s, ",") {
		if err := f.item(item); err != nil {
			return err
		}
	}
	return nil
}

func (f field) item(s string) error {
	rng, step, hasStep := strings.Cut(s, "/")
	if hasStep {
		n, _ := strconv.Atoi(step)
		if !digits(step, 2) || n < 1 || n > f.max {
			return invalid("the step %q of the %s field must be a number from 1 to %d", step, f.name, f.max)
		}
	}
	if rng == "*" {
		return nil
	}
	lo, hi, isRange := strings.Cut(rng, "-")
	if hasStep && !isRange {
		return invalid("in the %s field a step needs * or a range before it (*/n or a-b/n), not %q", f.name, s)
	}
	a, err := f.value(lo)
	if err != nil {
		return err
	}
	if !isRange {
		return nil
	}
	b, err := f.value(hi)
	if err != nil {
		return err
	}
	if a > b {
		return invalid("the range %q of the %s field runs backwards", rng, f.name)
	}
	return nil
}

func (f field) value(s string) (int, error) {
	for i, n := range f.names {
		if s == n {
			return f.min + i, nil
		}
	}
	if !digits(s, 2) {
		return 0, invalid("%q is not a valid %s", s, f.name)
	}
	n, _ := strconv.Atoi(s)
	if n < f.min || n > f.max {
		return 0, invalid("the %s must be from %d to %d, not %s", f.name, f.min, f.max, s)
	}
	return n, nil
}

// digits 报告 s 是否为 1 到 n 个十进制数字。
func digits(s string, n int) bool {
	return s != "" && len(s) <= n && strings.Trim(s, "0123456789") == ""
}
