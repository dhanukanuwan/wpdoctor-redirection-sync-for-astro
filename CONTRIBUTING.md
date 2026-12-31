# Contributing

Thank you for helping. This file says how to set up the repository, how changes are made, and when
a change is done.

The Astro packages that work with this plugin live in
[astro-headless-bridge](https://github.com/dhanukanuwan/astro-headless-bridge). A change to what
the two sides exchange, such as the rules payload or the request signature, needs a pull request in
each repository: first the data in the packages repository's `contract/`, then here, `pnpm
contract:sync` and the plugin changes that make the tests pass against the new copy.

## Setup

You need Node 24 (`nvm use`), pnpm (`corepack enable`), PHP 8.3 or later with Composer, and Docker
for the local WordPress. Clone into a folder named `wpdoctor-astro-headless-bridge`, the plugin's
slug: wp-env names the plugin's folder after it.

```sh
pnpm install
composer install
pnpm wp-env start   # WordPress on http://localhost:8888 (admin / password), with Redirection
```

The [README](README.md#development) lists every command.

## Branches and pull requests

- One task, one branch, one pull request. Never push to `main`.
- Pull requests are squash-merged once every CI job is green. Never merge on red.
- Commit messages say what changed and why, in plain words. No co-author or "Generated with"
  trailers.

## Definition of done

A change is done when all of these hold. If any of them is red, the change isn't done, even if its
own feature works.

1. **`pnpm check` passes.** It runs everything that needs no Docker, in this order:
   - the leak check, on the working tree and on the staged changes
   - Prettier
   - the contract check: `tests/contract/` equals the packages repository's `contract/`
   - the version check: the version and the requirements are written the same in every file
   - the tests of the Node scripts
   - PHP_CodeSniffer with WPCS and PHPCompatibilityWP, then PHPStan
   - PHPUnit's unit suite
2. **`pnpm check:full` passes.** It runs `pnpm check`, then, in wp-env with Docker:
   - PHPUnit's integration suite, with the WordPress test library, then the part of it that must
     also pass on a multisite network (`pnpm test:php:multisite`)
   - the plugin smoke test (`pnpm smoke:plugin`): the plugin activates with Redirection active and
     inactive, its screens and routes load, a WP-CLI import sends one signed notify per frontend,
     it deactivates and uninstalls and leaves nothing behind,
     `debug.log` stays empty,
     and Plugin Check reports no errors
   - the same smoke test against the release zip (`pnpm smoke:zip`), installed in a second, clean
     wp-env; the zip must hold only what ships
3. **CI is green** on the pull request. CI runs the checks on PHP 8.3 and the newest PHP.
4. **Tests cover the change.** Every new behavior has a test. No skipped or focused tests, and no
   PHPStan baseline. A `phpcs:ignore` carries a comment that says why.
5. **A changeset** (`pnpm changeset`) is added when users will notice the change.
6. **Docs follow the code.** A changed option, command, hook or endpoint is updated in the README.
7. **The leak check is clean.** All fixtures and examples use invented data, such as `example.com`.

## Releasing

Merge the **Version packages** pull request once its CI is green; the Release workflow tags the
version and creates its GitHub release with the zip (see the
[README](README.md#releases)). Never create a release, or a `v…` tag, by hand: every site updates
to whatever zip the newest release carries. A dry run is a push to a `release-dry-run/…` branch,
which makes a draft.

## The leak check

A pre-commit hook, a commit-message hook and CI check every change against a private list of
forbidden text. Without the list, set `LEAK_CHECK_SKIP=1` to skip the local hooks; CI still runs
the check. See the [README](README.md#leak-check).
