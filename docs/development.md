# Development

For maintainers and contributors of WPDoctor Redirection Sync for Astro. Users: see the
[README](../README.md). How the plugin works inside is in [how-it-works.md](how-it-works.md).

## Setup

You need Node 24 (`nvm use`), pnpm (`corepack enable`, or `npx pnpm@12`), PHP 8.3 or later with
Composer, and Docker for the local WordPress. Keep the clone's folder name,
`wpdoctor-redirection-sync-for-astro`: wp-env names the plugin's folder after it.

```sh
pnpm install        # wp-env, Prettier and changesets; also points git at the hooks in .githooks
composer install    # PHP tools
pnpm lint           # Prettier; `pnpm format` fixes formatting
pnpm lint:php       # WordPress Coding Standards and PHPCompatibilityWP (phpcs)
pnpm stan           # PHPStan, level 8
pnpm test:php       # PHPUnit, unit suite (no WordPress needed)
pnpm wp-env start   # WordPress on http://localhost:8888 (admin / password), with Redirection
pnpm test:php:integration  # PHPUnit, integration suite, in wp-env
pnpm test:php:multisite    # PHPUnit, the integration tests that also run on a multisite network
pnpm smoke:plugin   # the plugin smoke test, in wp-env
pnpm build:zip      # the release zip, in dist/
pnpm smoke:zip      # the release zip, installed in a second, clean wp-env, and the smoke test there
pnpm test:update <owner>/<repository>  # the dashboard update test, against a public scratch repository
pnpm version:check  # the version and the requirements are written the same in every file
pnpm test:scripts   # tests of the Node scripts in scripts/ (node --test)
pnpm contract:check # tests/contract/ equals the packages repository's contract/
pnpm contract:sync  # refreshes tests/contract/ from it
pnpm check          # everything above that needs no Docker, in order
pnpm check:full     # pnpm check, then wp-env: integration suites, smoke test, release zip
```

[CONTRIBUTING.md](../CONTRIBUTING.md) has the definition of done that these checks enforce.

The PHP tools are Composer dev dependencies; their settings are in `phpcs.xml.dist` and
`phpstan.neon.dist`. PHPStan has no baseline: fix what it finds rather than recording it.

PHPUnit has three suites, each with its own configuration file:

- `unit` (`phpunit.xml.dist`): plain PHPUnit, no WordPress. It runs anywhere.
- `integration` (`phpunit.integration.xml.dist`): the WordPress test library that wp-env provides.
  The tests use their own table prefix, so the local site's content is left alone. Its acceptance
  tests (`tests/Integration/AcceptanceTest.php`) make each kind of change an editor or a script
  makes through Redirection's own routes and classes: a single edit, a bulk enable, disable and
  delete, a group toggle, an import, a settings change, a slug change that adds a redirect, and a
  WP-CLI import. Each must send exactly one signed notify to each frontend.
- `multisite` (`phpunit.multisite.xml.dist`): the integration tests that must also pass on a
  network, run by the test library as multisite. Uninstalling is one.

`pnpm smoke:plugin` activates the plugin with Redirection active, and loads the front page, the
admin screens and the REST routes. Later it checks that WordPress refuses to activate the plugin
while Redirection is inactive, and loads the same pages again after Redirection is deactivated
under the active plugin. With Redirection active it also runs
Redirection's own `wp redirection import`, and checks that it sends exactly one signed notify to
each frontend (`tests/smoke/notify-capture.php` answers them). With the REST API locked to
logged-in users (`tests/smoke/rest-login-required.php`, a must-use plugin for that step), a signed
request for the rules must get past the lock, and unsigned or wrongly signed ones must not. Then it deactivates and uninstalls
the plugin and checks that nothing of it is left. It saves the plugin's options first and puts them back at the end,
so the local site keeps its settings. It fails if `wp-content/debug.log` holds anything, or if Plugin Check reports an error. Plugin Check
runs on the files that ship: it skips the paths in `.distignore`, and the one check that applies
only to plugins hosted on wordpress.org. The script lists the admin screens and REST routes to load;
add each new one there. To run it on another PHP version, start wp-env with `WP_ENV_PHP_VERSION`, for
example `WP_ENV_PHP_VERSION=8.6 pnpm wp-env start`.

## The release zip

`pnpm build:zip` builds `dist/wpdoctor-redirection-sync-for-astro.zip`, the file a release carries,
with `wpdoctor-redirection-sync-for-astro/` as its top folder. It holds the files git knows of, less the
paths `.distignore` lists, and a `vendor/` folder from `composer install --no-dev`: Composer's
autoloader and nothing else. The build fails if the version or the requirements disagree between
files (below), and checks the zip against its own list of what ships (`SHIPPED_FILES` and
`SHIPPED_FOLDERS` in `scripts/build-plugin-zip.sh`): a new file that ships is added there, and one
that doesn't is added to `.distignore`.

`pnpm smoke:zip` builds the zip and installs it with `wp plugin install` in a second wp-env,
`.wp-env.zip.json` on http://localhost:8891. It has the same WordPress, PHP and Redirection as the
first, a fresh database, and no mapping of this repository. Then it runs the smoke test against
the installed copy. CI does the same on every pull request and keeps the zip as an artifact for a
week. Stop the second wp-env with `pnpm wp-env --config=.wp-env.zip.json stop`.

`pnpm test:update <owner>/<repository>` checks the updates a site sees, end to end, with two
releases of the zip in a public scratch repository: Dashboard → Updates, one click, and
auto-updates. CONTRIBUTING.md has the checklist it belongs to ("Dashboard update, end to end").

`pnpm version:check` fails unless each of these is written the same in every file that holds it:

- the version: `package.json`, the plugin header, the `WPDOCTOR_RSA_VERSION` constant, and the
  readme's `Stable tag`
- the oldest PHP: the header's and the readme's `Requires PHP`, `Requirements::PHP`, and
  `composer.json`'s `php` requirement
- the oldest WordPress: the header's and the readme's `Requires at least`, and
  `Requirements::WORDPRESS`

## Contract with the Astro packages

`tests/contract/` is a copy of `contract/` in the packages repository: the test data both sides
must agree on, such as the rules the plugin's endpoint must produce from a given set of
Redirection rules. Its [README](../tests/contract/README.md) describes each file. Don't edit the copy:
change the packages repository, then run `pnpm contract:sync`.

`pnpm contract:check` (part of `pnpm check`) and the Contract workflow (on every pull request, and
daily) fail when the copy differs from the packages repository's `main`. While that repository is
private, they read it with a token: `CROSS_REPO_READ_TOKEN` in CI, and locally that variable,
`GITHUB_TOKEN` or the GitHub CLI's login. To check against a branch there, set `CONTRACT_REF`.

## Leak check

A pre-commit hook, a commit-message hook and CI check every change against a private list of
forbidden text. The list is not in the repository: the hooks read
`~/.config/wpdoctor/leak-patterns.txt`, and CI reads the `LEAK_PATTERNS` secret. Without the list,
set `LEAK_CHECK_SKIP=1` to skip the local hooks; CI still runs the check. All fixtures and examples
use invented domains and paths, such as `example.com`.

## Releases

Versions and changelogs are managed with [changesets](https://github.com/changesets/changesets).
Add one with every change that users will notice:

```sh
pnpm changeset
```

The plugin is a private package: changesets versions it, and it is never published to npm.
`pnpm version-packages` also copies the version into the plugin header, the `WPDOCTOR_RSA_VERSION`
constant and the readme's Stable tag.

The Release workflow (`.github/workflows/release.yml`) does the rest, and is the only workflow
that may write to the repository:

1. On every push to `main` with changesets waiting, it opens or updates the **Version packages**
   pull request, which runs `pnpm version-packages`: the new version, and its section in
   `CHANGELOG.md`. A pull request that a workflow opens starts no other workflow, so it runs CI and
   Contract on it itself.
2. Merging that pull request releases the version (`scripts/release.sh`): GitHub tags the merge
   commit `v1.2.3` and creates a release with the zip from `pnpm build:zip` attached and the
   version's changelog section as its notes. Sites see the update within 12 hours, or at once
   with **Check for updates**.

A version that is already released is left alone, so a push to `main` without changesets does
nothing. A published release is only ever made on `main`, in Actions: `scripts/release.sh`
refuses anywhere else.

For a dry run, push a branch named `release-dry-run/…` with the version already bumped (run
`pnpm version-packages` on it and commit). The workflow makes a **draft** release of it, with the
tag name, notes and zip a real one would have. GitHub makes no tag for a draft, and the updater
never offers one. The workflow can also be run by hand (Actions → Release → Run workflow): on any
branch it makes a draft; on `main`, with "draft" off, it retries a release that failed. Delete the
draft afterwards.

The workflow's token must be allowed to open pull requests: Settings → Actions → General →
Workflow permissions → **Allow GitHub Actions to create and approve pull requests**.

## History

The plugin started in the [astro-headless-bridge](https://github.com/dhanukanuwan/astro-headless-bridge)
repository and moved here with its history. Pull request numbers in the older commit messages refer
to that repository.
