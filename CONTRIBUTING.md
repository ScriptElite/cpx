# Contributing to Cpx

Thanks for your interest in Cpx. Bug reports, ideas, translations,
documentation and code are all welcome. Please read the
[code of conduct](CODE_OF_CONDUCT.md) first, and report security problems
privately as [SECURITY.md](SECURITY.md) describes.

## Before you start

- **Bugs and ideas:** open an issue with the template. Search first; someone
  may have reported it already.
- **Larger changes:** open an issue to talk about it before writing much
  code, so we can agree on the approach.
- **Development setup:** see [docs/development.md](docs/development.md), and
  [docs/architecture.md](docs/architecture.md) for how the pieces fit.

## Ground rules

- **The panel never runs as root.** Anything that needs root belongs in the
  agent, exposed as a narrowly scoped JSON-RPC method that validates its
  input. Do not add generic "run this command" methods.
- **The agent only touches what it owns.** Files it writes start with
  `Managed by Cpx`; it never overwrites or deletes anything without that
  mark. Work inside a customer's home runs as that customer.
- **No SQLite for the panel.** The panel uses PostgreSQL, including in tests.
- **Panel services stay separate from customer services.** Do not reuse the
  panel's PHP, web server or database for customer sites.
- **Customers see only their own data.** New hosting pages and API endpoints
  use the existing access checks (`Access`, `visibleTo()`, the API
  middleware); add a test that another customer is refused.
- **Every change can be explained and, where possible, undone.** Follow the
  existing patterns: a confirmation for anything destructive, an activity
  log entry, Undo for 10 minutes where it makes sense.
- **UI follows the mockups in [`design/`](design)** and the rules in
  `design/mockup/source/src/GUIDE.md`: one job per page, a list first then a
  detail, colour only for status. Workflows may be inspired by other panels,
  but names, layouts, icons and wording must be Cpx's own.

## Workflow

1. Fork the repository and create a branch from `main`.
2. Make your change with tests.
3. Run the checks below.
4. Open a pull request with the template: what changed, why, how you tested
   it, and screenshots for UI changes.

## Checks

Panel:

```sh
cd panel
vendor/bin/pint --test
php artisan cpx:lang-check --agent=../agent
php artisan test
```

Agent:

```sh
cd agent
gofmt -l .
go vet ./...
go test ./...
```

Command line:

```sh
cd cli
gofmt -l .
go vet ./...
go test ./...
```

The command line's tests include the check that `docs/cli.md` and
`docs/cli.md` matches the commands; after changing a command or an option,
regenerate them with `go test ./internal/app -run TestReferenceIsCurrent -update`.

CI also runs real-server jobs that change the machine (`-tags realhost`).
Run those only on a throwaway server or VM.

To keep Actions minutes down, CI never starts on its own: pushes and pull
requests run nothing. Maintainers start it from Actions → CI → Run workflow
on the branch. The quick size (the default) runs the checks above on PHP
8.4, in about eight minutes. The full size adds PHP 8.5 and the real-server
jobs and takes an hour or more; use it for changes to the agent, the
installer or the update path. Run the tests locally before you push.

## Text and translations

- 面板的源文本用英文写在 `__()` 中，中文译文放在 `panel/lang/zh.json`；
  `panel/lang/en.json` 用于存放英文覆盖项。`cpx:lang-check` 会在文本缺失、
  未被使用、未翻译，或在视图中直接出现旧语言字符时失败。
- agent 的消息用英文写在 `T()` 中，中文译文放在
  `internal/i18n/catalog.go`；其测试执行同样的规则。命令行目前只提供英文。
- 含标记的句子使用 `<x-t text="…">`，不要拼接字符串。

欢迎改进中文或英文的措辞，也欢迎翻译成其他语言（新增
`panel/lang/<code>.json` 以及 Go 的翻译目录）。

## Code style

- PHP follows Laravel's conventions, enforced by Laravel Pint.
- Go code is formatted with `gofmt` and checked with `go vet`. The command
  line uses only the standard library.
- 脚本和代码注释使用简体中文；标识符、提交信息和 pull request 使用英文。
- 遵循周围的代码风格：命名、注释密度和惯用法。

## Documentation

User documentation lives in [`docs/`](docs) in English. Update the relevant
page in the same pull request as the change.

Release notes (`release-notes/<version>.md`) are written in English too;
see [`release-notes/README.md`](release-notes/README.md).

## License

By contributing, you agree that your contributions are licensed under the
[AGPL-3.0](LICENSE), like the rest of Cpx.
