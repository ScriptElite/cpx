package app

import (
	"strings"
	"time"

	. "github.com/ScriptElite/cpx/cli/internal/i18n"
)

// tree 是全部命令，在已知语言之后构建。
func tree() *Command {
	root := &Command{
		Name: "cpx",
		Long: T("Cpx command line: sites, domains, DNS, SSL, mail, databases, backups, services and Laravel applications.\nSign in to a panel first: cpx login panel.example.com:8443"),
	}
	root.Subs = append(root.Subs, accountCommands()...)
	root.Subs = append(root.Subs, siteCommands(), domainCommands(), dnsCommands(), sslCommands(), mailCommands(), dbCommands(), backupCommands())
	root.Subs = append(root.Subs, serviceCommands(), customerCommands(), firewallCommands())
	root.Subs = append(root.Subs, laravelCommands()...)
	root.Subs = append(root.Subs, completionCommand(), versionCommand(), completeCommand())
	return root
}

func completionCommand() *Command {
	return &Command{
		Name: "completion", Group: T("Other"), Args: "bash|zsh|fish", MinArgs: 1, MaxArgs: 1,
		Short: T("Prints the shell completion script"),
		Long:  T("Prints the shell completion script. Commands, options and names such as sites and applications complete with Tab."),
		Examples: []string{
			"source <(cpx completion bash)",
			"cpx completion zsh > \"${fpath[1]}/_cpx\"",
			"cpx completion fish > ~/.config/fish/completions/cpx.fish",
		},
		Complete: func(c *Ctx, n int) []string {
			if n > 0 {
				return nil
			}
			return []string{"bash", "zsh", "fish"}
		},
		Run: func(c *Ctx) error {
			script, ok := completionScripts[c.Args[0]]
			if !ok {
				return usageErr(T("Write bash, zsh or fish."))
			}
			c.printf("%s", script)
			return nil
		},
	}
}

var completionScripts = map[string]string{
	"bash": `# cpx bash completion
_cpx() {
	local IFS=$'\n'
	COMPREPLY=($(compgen -W "$(cpx __complete -- "${COMP_WORDS[@]:1:COMP_CWORD}" 2>/dev/null)" -- "${COMP_WORDS[COMP_CWORD]}"))
}
complete -o default -F _cpx cpx
`,
	"zsh": `#compdef cpx
# cpx zsh completion
_cpx() {
	local -a items
	items=("${(@f)$(cpx __complete -- "${(@)words[2,CURRENT]}" 2>/dev/null)}")
	compadd -a items
}
if [ "$funcstack[1]" = "_cpx" ]; then
	_cpx "$@"
else
	compdef _cpx cpx
fi
`,
	"fish": `# cpx fish completion
function __cpx_complete
	set -l tokens (commandline -opc) (commandline -ct)
	cpx __complete -- $tokens[2..-1] 2>/dev/null
end
complete -c cpx -f -a '(__cpx_complete)'
`,
}

// completeCommand 为补全脚本作答：给定到目前为止的词（最后一个是正在输入的词），
// 它列出接下来可能出现的词。
func completeCommand() *Command {
	return &Command{
		Name: "__complete", Hidden: true, Args: "…", MaxArgs: -1, Passthrough: true,
		Run: func(c *Ctx) error {
			for _, s := range candidates(c, c.Args) {
				c.println(s)
			}
			return nil
		},
	}
}

func candidates(c *Ctx, words []string) []string {
	if len(words) == 0 {
		words = []string{""}
	}
	current := words[len(words)-1]
	cmd := tree()
	cmd.link()
	global := globalFlags()
	var positional []string
	for i := 0; i < len(words)-1; i++ {
		w := words[i]
		if strings.HasPrefix(w, "-") {
			name, short := strings.TrimLeft(w, "-"), !strings.HasPrefix(w, "--")
			fl := cmd.ownFlags().lookup(name, short)
			if fl == nil {
				fl = global.lookup(name, short)
			}
			if fl != nil && !fl.isBool && !strings.Contains(w, "=") {
				i++
			}
			continue
		}
		if sub := cmd.find(w); sub != nil && len(positional) == 0 && !cmd.Passthrough {
			cmd = sub
			continue
		}
		positional = append(positional, w)
	}
	// 带值的参数之后：其取值（当已知时）。
	if len(words) >= 2 {
		prev := words[len(words)-2]
		if prev == "--app" || prev == "-a" {
			return withTimeout(c, completeApps)
		}
		if prev == "--profile" {
			return completeProfiles(c, 0)
		}
		if prev == "--lang" {
			return []string{"en", "zh"}
		}
	}
	var out []string
	if strings.HasPrefix(current, "-") {
		for _, set := range []*Flags{cmd.ownFlags(), global} {
			for _, fl := range set.list {
				out = append(out, "--"+fl.name)
			}
		}
		return out
	}
	if cmd.Passthrough {
		return nil
	}
	if len(cmd.Subs) > 0 && len(positional) == 0 {
		out = cmd.names()
	}
	if cmd.Complete != nil {
		c.cmd = cmd
		out = append(out, withTimeout(c, func(c *Ctx) []string { return cmd.Complete(c, len(positional)) })...)
	}
	return out
}

// withTimeout 避免按 Tab 键时因面板响应慢而卡住。
func withTimeout(c *Ctx, f func(c *Ctx) []string) []string {
	done := make(chan []string, 1)
	go func() {
		defer func() {
			if recover() != nil {
				done <- nil
			}
		}()
		done <- f(c)
	}()
	select {
	case r := <-done:
		return r
	case <-time.After(3 * time.Second):
		return nil
	}
}
