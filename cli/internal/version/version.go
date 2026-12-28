// 包 version 保存命令行的版本号，在构建发布版本时设置
// （-ldflags "-X github.com/ScriptElite/cpx/cli/internal/version.Version=1.2.0"）。
package version

// Version 在从代码检出构建时为 "dev"。
var Version = "dev"
