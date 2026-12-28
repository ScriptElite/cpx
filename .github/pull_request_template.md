## 改动内容

<!-- 这个 pull request 做了什么，为什么？关联它关闭的 issue。 -->

## 测试方式

<!-- 你运行的命令，以及手动检查了什么。 -->

- [ ] 在 `panel/` 中运行 `vendor/bin/pint --test` 和 `php artisan test`
- [ ] 在 `panel/` 中运行 `php artisan cpx:lang-check --agent=../agent`（新增或修改的文本使用英文，不得残留旧语言字符）
- [ ] 在 `agent/` 和 `cli/` 中运行 `gofmt -l .`、`go vet ./...` 和 `go test ./...`
- [ ] 修改了命令或选项：在 `cli/` 中运行 `go test ./internal/app -run TestReferenceIsCurrent -update`

## 截图

<!-- 面板改动：英文界面中的前后对比。 -->
