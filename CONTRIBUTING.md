# Contributing

Thank you for helping. This file says how to set up the repository, how changes are made, and when
a change is done.

To report a bug or a security issue, or to ask for a feature, see the README's section
[Report a bug, a security issue or a feature request](README.md#report-a-bug-a-security-issue-or-a-feature-request).
Security issues are reported privately, as [SECURITY.md](SECURITY.md) says, never in a public issue.

The Astro packages that work with this plugin live in
[astro-redirect-sync](https://github.com/dhanukanuwan/astro-redirect-sync). A change to what
the two sides exchange, such as the rules payload or the request signature, needs a pull request in
each repository: first the data in the packages repository's `contract/`, then here, `pnpm
contract:sync` and the plugin changes that make the tests pass against the new copy.

## Setup

You need Node 24 (`nvm use`), pnpm (`corepack enable`), PHP 8.3 or later with Composer, and Docker
for the local WordPress. Clone into a folder named `wpdoctor-redirection-sync-for-astro`, the plugin's
slug: wp-env names the plugin's folder after it.

```sh
pnpm install
composer install
pnpm wp-env start   # WordPress on http://localhost:8888 (admin / password), with Redirection
```

[docs/development.md](docs/development.md) lists every command, and
[docs/how-it-works.md](docs/how-it-works.md) describes how the plugin works inside.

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
6. **Docs follow the code.** What users see or set up (a setting, a message, a command, a step)
   is updated in the README, with its fix in Troubleshooting if it is an error. Internals (an
   endpoint, a hook, what is stored) are updated in `docs/how-it-works.md`, and tooling in
   `docs/development.md`.
7. **The leak check is clean.** All fixtures and examples use invented data, such as `example.com`.

## Releasing

Merge the **Version packages** pull request once its CI is green; the Release workflow tags the
version and creates its GitHub release with the zip (see
[Releases](docs/development.md#releases)). Never create a release, or a `v…` tag, by hand: every site updates
to whatever zip the newest release carries. A dry run is a push to a `release-dry-run/…` branch,
which makes a draft.

## Dashboard update, end to end

This checks what a site sees: a newer release in Dashboard → Updates that installs in one click
into the same folder, and WordPress's auto-updates. Run it when the updater, the release zip or
the release workflow changes. It uses a scratch repository, never the plugin's own: every site
installs the newest release from there.

1. **A public scratch repository** on GitHub. It must be public: the updater downloads release
   zips without a token. It holds only the test's commits of `readme.txt`. Create one, or make the
   one from the last run public again:

   ```sh
   gh repo create <you>/wpdoctor-rsa-update-test --public
   gh repo edit <you>/wpdoctor-rsa-update-test --visibility public --accept-visibility-change-consequences
   ```

2. **Docker running**, `pnpm install` and `composer install` done, and `gh` signed in with write
   access to the scratch repository.
3. **Run the test.** It must end with `update-test: OK`.

   ```sh
   pnpm test:update <you>/wpdoctor-rsa-update-test
   ```

   `scripts/update-test.sh`:
   - builds two zips of this checkout, 0.0.1 and 0.0.2, whose `Update URI` names the scratch
     repository, and releases them there as `v0.0.1` and `v0.0.2`
   - installs 0.0.1 in the second wp-env (`.wp-env.zip.json`, http://localhost:8891) with a fresh
     database
   - checks that Dashboard → Updates offers 0.0.2 and that **View details** shows both releases'
     notes, presses **Update Plugins**, and checks that
     0.0.2 is installed in `wp-content/plugins/wpdoctor-redirection-sync-for-astro`, active, with no
     second copy
   - installs 0.0.1 again with auto-updates on, checks that the Plugins screen shows them on, runs
     WordPress's automatic updates in WP-Cron, and checks the same of 0.0.2
   - fails on any PHP error in `debug.log`, or an update WordPress rolled back
   - deletes the two releases and their tags from the scratch repository

4. **To look for yourself**, run it with `--keep`, which leaves the releases, then sign in to
   http://localhost:8891/wp-admin (admin / password):
   - [ ] Plugins: WPDoctor Redirection Sync for Astro 0.0.2, active, with **Disable auto-updates** in
         its row.
   - [ ] Install 0.0.1 again (below). Dashboard → Updates lists 0.0.2; tick it and press **Update
         Plugins**. The Plugins screen shows 0.0.2, active, once.
   - [ ] The plugin's **View details** shows v0.0.2 and its notes.
   - [ ] Delete the releases (below).

   ```sh
   pnpm wp-env --config=.wp-env.zip.json run cli wp plugin install \
     wp-content/wpdoctor-dist/update-test/0.0.1/wpdoctor-redirection-sync-for-astro.zip --force --activate
   gh release delete v0.0.1 --repo <you>/wpdoctor-rsa-update-test --cleanup-tag --yes
   gh release delete v0.0.2 --repo <you>/wpdoctor-rsa-update-test --cleanup-tag --yes
   ```

5. **Afterwards**, make the scratch repository private, or delete it, and stop the second wp-env:

   ```sh
   gh repo edit <you>/wpdoctor-rsa-update-test --visibility private --accept-visibility-change-consequences
   pnpm wp-env --config=.wp-env.zip.json stop
   ```

## The leak check

A pre-commit hook, a commit-message hook and CI check every change against a private list of
forbidden text. Without the list, set `LEAK_CHECK_SKIP=1` to skip the local hooks; CI still runs
the check. See [Leak check](docs/development.md#leak-check).
