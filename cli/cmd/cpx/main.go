// 命令 cpx 是 Cpx 的命令行：站点、域名、DNS、SSL、邮件、数据库、备份和服务，
// 以及部署和运行 Laravel 应用；既可在服务器本机运行，也可在开发者电脑上运行。
package main

import (
	"os"

	"github.com/ScriptElite/cpx/cli/internal/app"
)

func main() {
	os.Exit(app.Main(os.Args[1:], app.System()))
}
