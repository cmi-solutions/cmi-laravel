# Contributing to cmi-laravel

Every change goes through a pull request. Nobody pushes directly to `develop`, `preprod` or `main`.

## Branches

```
feat/… fix/… chore/…  →  develop  →  preprod  →  main
```

| Branch | Purpose | Accepts pull requests from |
|---|---|---|
| `develop` | Integration | Work branches only |
| `preprod` | Pre-production | `develop` only |
| `main` | Production-ready code | `preprod` only |

Start work branches from `develop` and name them `<type>/<description>`:

- the type is `feat`, `fix`, `chore`, `docs`, `refactor`, `test`, `ci` or `release`;
- the description uses lower-case letters, digits and hyphens.

Examples: `feat/add-refund-event`, `fix/callback-bug`, `release/v1-1-0`. Names such as `feature/AddRefund` or
`fix/callback_bug` are refused.

## Commit messages

[Conventional Commits](https://www.conventionalcommits.org/), checked by commitlint: `<type>: <subject>` or
`<type>(<scope>): <subject>`.

- The types are the same as for branches.
- The first line has at most 100 characters.
- The subject does not start with a capital letter, and the scope is lower-case.

Examples: `fix: refuse a callback without a hash`, `docs(readme): explain manual capture`.

## Before you open a pull request

```bash
composer install
composer test
composer analyse
```

- Add tests for what you change, and update `README.md` and `CHANGELOG.md` when users are affected.
- Never commit a store key, an API password or real card data. CI scans the whole history for secrets.
- Open the pull request against `develop`. It needs one approval and passing checks: branch name, commit
  messages, merge direction, static analysis, and the tests on every supported PHP and Laravel version.
- An organization admin merges it.

Releases are `v*` tags on `main`. Only organization admins can create them.
