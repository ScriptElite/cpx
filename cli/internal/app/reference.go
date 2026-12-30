package app

import (
	"fmt"
	"strings"

	. "github.com/ScriptElite/cpx/cli/internal/i18n"
)

// Reference 以 Markdown 写出整棵命令树：docs/cli.md 就是此输出，
// 由 TestReferenceIsCurrent 保持最新。
func Reference() string {
	SetLocale("zh")
	root := tree()
	root.link()
	var b strings.Builder
	fmt.Fprintf(&b, "<!-- %s -->\n\n", T("This file is generated: cd cli && go test ./internal/app -run TestReferenceIsCurrent -update"))
	fmt.Fprintf(&b, "# %s\n\n", T("Command line reference"))
	fmt.Fprintf(&b, "%s\n\n", paragraphs(root.Long))
	fmt.Fprintf(&b, "%s\n\n", T("Every command also shows its own help with `--help`: `cpx sites create --help`."))

	fmt.Fprintf(&b, "## %s\n\n", T("Global options"))
	fmt.Fprintf(&b, "%s\n\n", T("These options work with every command."))
	writeFlagTable(&b, globalFlags().list)

	var order []string
	groups := map[string][]*Command{}
	for _, s := range root.Subs {
		if s.Hidden {
			continue
		}
		if _, ok := groups[s.Group]; !ok {
			order = append(order, s.Group)
		}
		groups[s.Group] = append(groups[s.Group], s)
	}
	for _, g := range order {
		fmt.Fprintf(&b, "## %s\n\n", g)
		for _, s := range groups[g] {
			writeReference(&b, s)
		}
	}
	return strings.TrimRight(b.String(), "\n") + "\n"
}

func writeReference(b *strings.Builder, cmd *Command) {
	fmt.Fprintf(b, "### %s\n\n", cmd.path())
	fmt.Fprintf(b, "```\n%s\n```\n\n", cmd.synopsis())
	text := cmd.Long
	if text == "" {
		text = cmd.Short
	}
	if text != "" {
		fmt.Fprintf(b, "%s\n\n", paragraphs(text))
	}
	if len(cmd.Aliases) > 0 {
		fmt.Fprintf(b, "%s `%s`\n\n", T("Also called:"), strings.Join(cmd.Aliases, "`, `"))
	}
	if subs := visible(cmd.Subs); len(subs) > 0 {
		fmt.Fprintf(b, "| %s | |\n| --- | --- |\n", T("Command"))
		for _, s := range subs {
			fmt.Fprintf(b, "| [`%s`](#%s) | %s |\n", s.Name, anchor(s.path()), cell(s.Short))
		}
		b.WriteString("\n")
	}
	if own := cmd.ownFlags().list; len(own) > 0 {
		writeFlagTable(b, own)
	}
	if len(cmd.Examples) > 0 {
		fmt.Fprintf(b, "%s\n\n```sh\n%s\n```\n\n", T("Examples:"), strings.Join(cmd.Examples, "\n"))
	}
	for _, s := range visible(cmd.Subs) {
		writeReference(b, s)
	}
}

func writeFlagTable(b *strings.Builder, list []*flag) {
	fmt.Fprintf(b, "| %s | |\n| --- | --- |\n", T("Option"))
	for _, fl := range list {
		left := "--" + fl.name
		if fl.short != "" {
			left = "-" + fl.short + ", " + left
		}
		if !fl.isBool {
			left += " <" + fl.value + ">"
		}
		fmt.Fprintf(b, "| `%s` | %s |\n", cell(left), cell(fl.usage))
	}
	b.WriteString("\n")
}

func visible(list []*Command) []*Command {
	var out []*Command
	for _, s := range list {
		if !s.Hidden {
			out = append(out, s)
		}
	}
	return out
}

// paragraphs 将帮助文本（每行一句）转换为 Markdown 段落。
func paragraphs(s string) string {
	var out []string
	for _, line := range strings.Split(s, "\n") {
		if line = strings.TrimSpace(line); line != "" {
			out = append(out, line)
		}
	}
	return strings.Join(out, "\n\n")
}

// cell 为 Markdown 表格单元格转义文本。
func cell(s string) string {
	return strings.ReplaceAll(strings.ReplaceAll(s, "|", `\|`), "\n", " ")
}

// anchor 是 GitHub 为 "cpx sites list" 生成的标题锚点。
func anchor(heading string) string {
	return strings.ReplaceAll(strings.ToLower(heading), " ", "-")
}
