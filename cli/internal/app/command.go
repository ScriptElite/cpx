package app

import (
	"fmt"
	"sort"
	"strconv"
	"strings"

	. "github.com/ScriptElite/cpx/cli/internal/i18n"
)

// Command 是命令树中的一个词：一个分组（Subs）或可执行项（Run）。
type Command struct {
	Name    string
	Aliases []string
	// Args 是位置参数的概要："<site> <name>"。
	Args string
	// Short 是列表中显示的一行说明，Long 是帮助文本。
	Short, Long string
	// Examples 显示在帮助下方。
	Examples []string
	// Group 将根命令按标题分组。
	Group  string
	Hidden bool
	// MinArgs 和 MaxArgs 限定位置参数的数量（-1：不限）。
	MinArgs, MaxArgs int
	// Passthrough 命令（artisan、composer、npm）从第一个位置参数起，
	// 把其余所有参数原样传给 Run。
	Passthrough bool
	Flags       func(f *Flags)
	Run         func(c *Ctx) error
	// Complete 列出位置参数 n（从 0 开始）的候选值。
	Complete func(c *Ctx, n int) []string
	Subs     []*Command

	parent *Command
	flags  *Flags
}

func (cmd *Command) path() string {
	if cmd.parent == nil {
		return cmd.Name
	}
	return cmd.parent.path() + " " + cmd.Name
}

func (cmd *Command) find(word string) *Command {
	for _, s := range cmd.Subs {
		if s.Name == word {
			return s
		}
		for _, a := range s.Aliases {
			if a == word {
				return s
			}
		}
	}
	return nil
}

func (cmd *Command) link() {
	for _, s := range cmd.Subs {
		s.parent = cmd
		if s.MaxArgs == 0 && s.Args != "" {
			s.MaxArgs = -1
		}
		s.link()
	}
}

// ownFlags 是命令自身定义的参数（不含全局参数）。
func (cmd *Command) ownFlags() *Flags {
	if cmd.flags == nil {
		cmd.flags = newFlags()
		if cmd.Flags != nil {
			cmd.Flags(cmd.flags)
		}
	}
	return cmd.flags
}

// flag 是一个选项：--name、-s。
type flag struct {
	name, short, value, usage string
	isBool, multi             bool
	def                       string
}

// Flags 是命令的选项，解析后也保存其取值。
type Flags struct {
	list   []*flag
	values map[string][]string
}

func newFlags() *Flags { return &Flags{values: map[string][]string{}} }

// Bool 添加不带值的 --name（及 -short）。
func (f *Flags) Bool(name, short, usage string) {
	f.list = append(f.list, &flag{name: name, short: short, usage: usage, isBool: true})
}

// String 添加 --name <value>。
func (f *Flags) String(name, short, value, usage string) {
	f.list = append(f.list, &flag{name: name, short: short, value: value, usage: usage})
}

// Strings 添加可重复给出的 --name <value>。
func (f *Flags) Strings(name, short, value, usage string) {
	f.list = append(f.list, &flag{name: name, short: short, value: value, usage: usage, multi: true})
}

func (f *Flags) lookup(name string, short bool) *flag {
	for _, fl := range f.list {
		if (!short && fl.name == name) || (short && fl.short != "" && fl.short == name) {
			return fl
		}
	}
	return nil
}

// parse 读取 args，将命令参数与全局参数同位置参数混合解析。
// 对于 passthrough 命令，遇到第一个位置参数后即停止解析参数。
func parse(args []string, sets []*Flags, passthrough bool) ([]string, error) {
	var positional []string
	find := func(name string, short bool) (*flag, *Flags) {
		for _, s := range sets {
			if fl := s.lookup(name, short); fl != nil {
				return fl, s
			}
		}
		return nil, nil
	}
	for i := 0; i < len(args); i++ {
		a := args[i]
		if passthrough && len(positional) > 0 {
			positional = append(positional, args[i:]...)
			break
		}
		if a == "--" {
			positional = append(positional, args[i+1:]...)
			break
		}
		if len(a) < 2 || a[0] != '-' || a == "-" {
			positional = append(positional, a)
			continue
		}
		name, value, hasValue := a, "", false
		short := !strings.HasPrefix(a, "--")
		name = strings.TrimLeft(name, "-")
		if k, v, ok := strings.Cut(name, "="); ok {
			name, value, hasValue = k, v, true
		}
		fl, set := find(name, short)
		if fl == nil && !short && strings.HasPrefix(name, "no-") {
			if b, s := find(strings.TrimPrefix(name, "no-"), false); b != nil && b.isBool {
				s.values[b.name] = []string{"false"}
				continue
			}
		}
		if fl == nil {
			return nil, usageErr(T("Unknown option: %s", a))
		}
		if fl.isBool {
			if hasValue {
				if _, err := strconv.ParseBool(value); err != nil {
					return nil, usageErr(T("Write true or false for %s.", a))
				}
			} else {
				value = "true"
			}
			set.values[fl.name] = []string{value}
			continue
		}
		if !hasValue {
			if i+1 >= len(args) {
				return nil, usageErr(T("%s needs a value.", a))
			}
			i++
			value = args[i]
		}
		if fl.multi {
			set.values[fl.name] = append(set.values[fl.name], value)
		} else {
			set.values[fl.name] = []string{value}
		}
	}
	return positional, nil
}

// synopsis 是用法行：cpx sites create <domain> [options]。
func (cmd *Command) synopsis() string {
	synopsis := "cpx"
	if cmd.parent != nil {
		synopsis = "cpx " + strings.TrimPrefix(cmd.path(), "cpx ")
	}
	if len(cmd.Subs) > 0 && cmd.Run == nil {
		synopsis += " " + T("<command>")
	}
	if cmd.Args != "" {
		synopsis += " " + cmd.Args
	}
	if len(cmd.ownFlags().list) > 0 || cmd.parent == nil {
		synopsis += " " + T("[options]")
	}
	return synopsis
}

// help 写出命令的帮助。
func (cmd *Command) help(c *Ctx) string {
	var b strings.Builder
	fmt.Fprintf(&b, "%s %s\n", c.bold(T("Usage:")), cmd.synopsis())
	text := cmd.Long
	if text == "" {
		text = cmd.Short
	}
	if text != "" {
		fmt.Fprintf(&b, "\n%s\n", text)
	}
	if len(cmd.Subs) > 0 {
		groups := map[string][]*Command{}
		var order []string
		for _, s := range cmd.Subs {
			if s.Hidden {
				continue
			}
			if _, ok := groups[s.Group]; !ok {
				order = append(order, s.Group)
			}
			groups[s.Group] = append(groups[s.Group], s)
		}
		width := 0
		for _, s := range cmd.Subs {
			width = max(width, len(s.Name))
		}
		for _, g := range order {
			heading := T("Commands:")
			if g != "" {
				heading = g + ":"
			}
			fmt.Fprintf(&b, "\n%s\n", c.bold(heading))
			for _, s := range groups[g] {
				fmt.Fprintf(&b, "  %-*s  %s\n", width, s.Name, s.Short)
			}
		}
	}
	if own := cmd.ownFlags().list; len(own) > 0 {
		fmt.Fprintf(&b, "\n%s\n", c.bold(T("Options:")))
		writeFlags(&b, own)
	}
	if cmd.parent == nil {
		fmt.Fprintf(&b, "\n%s\n", c.bold(T("Global options:")))
		writeFlags(&b, globalFlags().list)
	}
	if len(cmd.Examples) > 0 {
		fmt.Fprintf(&b, "\n%s\n", c.bold(T("Examples:")))
		for _, e := range cmd.Examples {
			fmt.Fprintf(&b, "  %s\n", e)
		}
	}
	if len(cmd.Subs) > 0 {
		fmt.Fprintf(&b, "\n%s\n", T("For a command's details: %s <command> --help", strings.TrimSpace("cpx "+strings.TrimPrefix(cmd.path(), "cpx"))))
	} else if cmd.parent != nil {
		fmt.Fprintf(&b, "\n%s\n", T("For the global options (--json, --profile, --lang …): cpx --help"))
	}
	return b.String()
}

func writeFlags(b *strings.Builder, list []*flag) {
	type row struct{ left, usage string }
	var rows []row
	width := 0
	for _, fl := range list {
		left := "--" + fl.name
		if fl.short != "" {
			left = "-" + fl.short + ", " + left
		} else {
			left = "    " + left
		}
		if !fl.isBool {
			left += " <" + fl.value + ">"
		}
		rows = append(rows, row{left, fl.usage})
		width = max(width, len(left))
	}
	for _, r := range rows {
		fmt.Fprintf(b, "  %-*s  %s\n", width, r.left, r.usage)
	}
}

// names 列出可见的子命令，供补全使用。
func (cmd *Command) names() []string {
	var out []string
	for _, s := range cmd.Subs {
		if !s.Hidden {
			out = append(out, s.Name)
		}
	}
	sort.Strings(out)
	return out
}
