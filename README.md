# WPDoctor Redirection Sync for Astro

A WordPress plugin that syncs the redirects managed in the
[Redirection](https://wordpress.org/plugins/redirection/) plugin to a headless Astro site. For sites
that use WordPress as a headless CMS with an Astro frontend. Published by
[WPDoctor](https://wpdoctor.se/).

**Status:** in development. Nothing is released yet.

Editors keep managing redirects in Redirection, and the Astro frontend applies them within about a
minute of every change. The plugin serves the rules and tells the frontend when they change.

The plugin does only this. It needs Redirection: its header says `Requires Plugins: redirection`,
so WordPress won't activate it without Redirection active. It doesn't work with other redirect
plugins, and it doesn't connect anything else in WordPress to Astro.

On the Astro side, the
[`@wpdoctor/astro-redirect-sync`](https://github.com/dhanukanuwan/astro-headless-bridge) integration
receives the rules; it lives in its own repository,
[astro-headless-bridge](https://github.com/dhanukanuwan/astro-headless-bridge), with the other
Astro packages.

The plugin is released on GitHub, not on wordpress.org. Install the zip from a release once, and
later versions show up in Dashboard → Updates like any other plugin's.

Requires WordPress 6.7 and PHP 8.3 or later. Documentation: [wpdoctor.se](https://wpdoctor.se/).

## Settings

**Settings → Redirection Sync for Astro**, for users who can manage options:

- **Sync status** (Redirect sync), at the top: for each frontend, its last
  [notify](#notify) and when it was, the result, the rules it holds, the rules the payload skips,
  the rules it couldn't compile (each linked to the rule in Redirection), and the next retry.
  **Sync now** notifies every frontend, and each row's **Sync** button its own frontend; the
  screen then says how many synced. Each frontend has up to 15 seconds to answer, so it can take
  a moment.
- **Frontend URLs:** the Astro sites that use this WordPress, one per line, such as
  `https://www.example.com`. Each must use `https`, except on `localhost`, `*.localhost`,
  `127.0.0.1` and `[::1]`, and may have a path but no query string or fragment. URLs are stored
  normalized: lowercase scheme and host, no default port, no trailing slash. If any line isn't a
  valid URL, the list isn't changed and the screen names the line that is wrong.
- **Modules:** a switch for each module.
- **Sync path** (Redirect sync): where each frontend receives the [notify](#notify), after its
  URL. `/_wpdoctor/redirect-sync` unless you set another, and then it must equal the `syncPath`
  option of the frontends' integration.
- **Shared secret:** signs the requests between WordPress and its frontends. The screen shows only
  whether a secret is set and where it comes from. **Generate a secret** stores a new random one
  (64 hex characters) and shows it once, to the user who generated it, to copy to each frontend's
  `WPDOCTOR_SECRET` environment variable.
- A link to the [documentation](https://wpdoctor.se/docs/redirect-sync/).

Modules print their status at the top of the screen, outside its settings form, on the
`wpdoctor_settings_before_form` action.

### `WPDOCTOR_SECRET`

Define the secret in `wp-config.php` instead, and it overrides the one in the settings:

```php
define( 'WPDOCTOR_SECRET', 'the same value as on the frontends' );
```

The constant wins even when it is empty, so a staging site with a copy of production's database
doesn't sign with production's secret: define it there with the staging secret, or empty to sign
nothing. A secret shorter than 32 characters isn't used, from either place.

### Request signature

Requests between the two sides carry `X-WPDoctor-Timestamp` (Unix seconds) and
`X-WPDoctor-Signature: sha256=<hex>`, the HMAC-SHA256 of `timestamp.METHOD.path.body` keyed with
the secret. The path is the request target as sent, query string included. A receiver refuses a
timestamp more than 300 seconds from its own clock, and checks the signature first, so it can tell
clock skew apart from a wrong secret. The full rules and test vectors are in
[tests/contract/signing.json](tests/contract/signing.json), shared with the Astro packages.

## Modules

The plugin is built from modules that can each be switched on and off. Redirect sync is the first
module and is on by default. On a site whose PHP or WordPress is older than the plugin needs, the
plugin shows an admin notice to administrators and loads nothing else.

### Redirect sync

The module reads the [Redirection](https://redirection.me/) plugin's rules straight from its
table, `{prefix}redirection_items`, and its default flags from the `redirection_options` option.
It doesn't call Redirection's classes, so it reads the same data whichever of Redirection's two
code trees is loaded (`REDIRECTION_REFACTOR`). Like Redirection's own front end, it takes every
enabled rule, whatever its group, ordered by position and then by ID.

WordPress won't activate the plugin without Redirection active (`Requires Plugins: redirection`),
and the Plugins screen doesn't offer to deactivate Redirection while the plugin is active. Redirection
can still be deactivated in other ways, such as `wp plugin deactivate`, and its table can be
missing. Then the frontends get no rules, and administrators see a notice on the Dashboard, the
Plugins screen and the settings screen.

Each rule's flags are resolved as Redirection resolves them: the site's defaults, then the
rule's stored flags. A rule whose stored flags lack `flag_regex` is matched as a plain path even
when its `regex` column is set, as Redirection matches it, and a regex always matches the query
exactly. Rules the frontend can't serve are left out and counted, under the first reason that
applies:

| Reason         | The rule                                                                       |
| -------------- | ------------------------------------------------------------------------------ |
| `condition`    | Matches on more than the URL (login state, referrer, cookie, …)                |
| `action`       | Doesn't redirect to a URL (an error, a pass-through, a random post, nothing)   |
| `code`         | Has a status outside 300–399, which WordPress won't redirect with              |
| `empty-target` | Has no target and isn't a regex, so Redirection never redirects with it either |

### Rules endpoint

`GET /wp-json/wpdoctor/v1/redirects` (`/?rest_route=/wpdoctor/v1/redirects` without pretty
permalinks) answers the rules the frontends apply:

```json
{
  "schema": 1,
  "version": "df826c7a…",
  "generatedAt": "2027-01-01T00:00:00Z",
  "rules": [
    {
      "id": 1,
      "source": "/old-page",
      "key": "/old-page",
      "target": "/new-page",
      "status": 301,
      "regex": false,
      "ignoreCase": true,
      "ignoreTrailing": true,
      "query": "exact"
    }
  ],
  "skipped": { "total": 0, "byReason": { "condition": 0, "action": 0, "code": 0, "empty-target": 0 } }
}
```

`version` is the SHA-256 of the rules, so it changes exactly when they do. It is also the
response's `ETag`, and a request with `If-None-Match` set to it gets `304 Not Modified` with no
body. The response carries `Cache-Control: no-store`, so no cache in between keeps a copy.

The endpoint answers a request [signed](#request-signature) with the shared secret, or a user who
can manage options, for example with an
[Application Password](https://make.wordpress.org/core/2020/11/05/application-passwords-integration-guide/).
Anyone else gets `401` (`403` for a logged-in user without the capability). A signature that
fails says why in `data.signature`: `bad-signature`, `malformed`, or `expired` and `future`,
which mean the secret is right but a clock is off. The signed path is the one WordPress receives,
so a proxy in front of WordPress must not rewrite it. If Redirection's table can't be read, the
answer is `503`, and the frontends keep the rules they have.

**Sites that lock the REST API.** Some sites let only logged-in users into the REST API, usually
with a `rest_authentication_errors` filter like the one in the
[REST API handbook](https://developer.wordpress.org/rest-api/frequently-asked-questions/#require-authentication-for-all-requests),
which lets through any request that something before it has authenticated. The plugin
authenticates a signed request to this route on that same filter, first, so the frontends get
the rules on a locked site with nothing to configure and no user logged in. A signature that
fails is refused with the reason above, not the lock's "not logged in". Nothing else gets past the
lock. Two kinds of lock still refuse the signed request: a filter that refuses anyone not logged in
without looking at what came before it, and a lock outside WordPress, in the web server or a
firewall. The frontend reports their `401` with the lock's error code. Let
`/wp-json/wpdoctor/v1/redirects` through such a lock, or change the filter to keep an earlier
`true`.

The payload's full description, with an example and the rows it comes from, is in
[tests/contract/payload.json](tests/contract/payload.json) and its
[README](tests/contract/README.md), shared with the Astro packages.

### Change detection

The module notices when what the rules endpoint serves changes, however the change was made:

- A successful write to Redirection's REST routes for redirects, groups, bulk actions and imports.
  Group toggles and bulk actions on every rule write to Redirection's table directly, so the route
  is the only sign of them. Reads, failed requests, import dry runs and resetting hit counts
  change nothing.
- Redirection's hooks for a rule created, updated, deleted, enabled or disabled, from wp-admin,
  WP-CLI, an import or Redirection's post monitor (a redirect added when a slug changes).
- A change to the default flags in Redirection's settings. Other settings don't change any rule.
- Redirection activated or deactivated.

However many changes a request makes, they are announced once, at `shutdown`, after the response
is finished (with `fastcgi_finish_request()` on PHP-FPM), so whoever made them doesn't wait. The
announcement is an action other code can use too:

```php
add_action( 'wpdoctor_redirects_changed', function ( array $changes ) {
	// $changes lists what changed, each once: hook names, `redirection_options`,
	// `activated_plugin redirection/redirection.php`, or a REST method and route.
} );
```

### Notify

After a change, each frontend gets a signed request telling it to pull the rules:

```http
POST https://www.example.com/_wpdoctor/redirect-sync
Content-Type: application/json
X-WPDoctor-Timestamp: 1798761600
X-WPDoctor-Signature: sha256=…

{"event":"redirects.changed"}
```

The path after the frontend's URL is the **Sync path** setting, `/_wpdoctor/redirect-sync`
unless you change it to match the frontends' `syncPath` option. It is `/` and one or more
segments of `A`–`Z`, `a`–`z`, `0`–`9`, `.`, `_`, `~` and `-`, with no trailing slash, at most 200
characters; an empty field saves the default. A frontend below a path gets it there:
`https://example.com/shop` is sent `/shop/_wpdoctor/redirect-sync`, and that is the path signed. The frontends are sent one after
another, each with 15 seconds to answer, and redirects aren't followed. The last result for each
frontend is kept in `wpdoctor_redirects_status`, with the rule count, the rules it couldn't
compile and its trailing slash setting with the rules that setting keeps from firing (see
[Trailing slashes](#trailing-slashes)), from its answer, and the number of rules the payload
skips:

| Result               | What happened                                                         |
| -------------------- | --------------------------------------------------------------------- |
| `ok`                 | The frontend pulled and stored the rules                              |
| `clock-skew`         | The frontend found the signature right, but more than 300 seconds off |
| `unauthorized`       | The frontend refused the signature: another secret                    |
| `frontend-no-secret` | The frontend has no secret                                            |
| `wordpress-failed`   | The frontend couldn't pull the rules from WordPress                   |
| `storage-failed`     | The frontend couldn't store the rules                                 |
| `invalid-response`   | A `200` answer that isn't the contract's                              |
| `http-error`         | Any other answer, such as a proxy's error page; its status is kept    |
| `timeout`            | No answer within 15 seconds                                           |
| `unreachable`        | No answer at all: DNS, a refused connection, TLS                      |
| `no-secret`          | This site has no usable secret, so nothing was sent                   |

The status panel shows each result in words, with what to do about it. `clock-skew` is shown as
clock skew, not as a refused signature: the secret is right, and only the clocks of the two sites
are more than 5 minutes apart.

#### Trailing slashes

Keep Redirection's **Ignore trailing slashes** switched on, its default, both in Redirection's
options and in each rule. Then a rule redirects on the Astro site whether its source URL is
written with a trailing slash or without: `/old-page` and `/old-page/` alike.

With it off, whether a rule can fire depends on the Astro site's `trailingSlash` setting. An Astro
site with `trailingSlash: 'always'` adds the slash to every URL before it tries the redirects, and
one with `'never'` takes it away. A rule that matches only the other spelling never fires there,
though it works in WordPress:

| The Astro site's `trailingSlash` | A rule with "Ignore trailing slashes" off never fires when                |
| -------------------------------- | ------------------------------------------------------------------------- |
| `'always'`                       | Its source doesn't end with `/` and has no file extension, as `/old-page` |
| `'never'`                        | Its source ends with `/`, as `/old-page/`                                 |
| any                              | Its source ends with two slashes or more, as `/old-page//`                |
| `'ignore'`, Astro's default      | Nothing else: every rule works as in WordPress                            |

The Astro site checks its rules on every sync and answers with the ones that can't fire. The
status panel shows each frontend's setting in its **Trailing slash** column, with those rules
linked to them in Redirection, and a warning below the table that says how to fix them: switch on
"Ignore trailing slashes" in the rule, or write its source the way the Astro site spells URLs. For
a regex rule, end the pattern with `/?$`. `wp wpdoctor redirects sync` says the same. For a regex
rule, the Astro site reports only what it can be sure of from the pattern, such as `^/old-page$`.

A notify that fails is retried by WP-Cron, for each frontend on its own (the
`wpdoctor_redirects_retry` event, with the frontend's URL as its argument). Retry 1 runs a minute
after the failure, retry 2 two minutes after retry 1, and so on up to retry 10, about 55 minutes
after the change. A success ends the retries, and a newer change starts them again from the
beginning. Nothing is retried while this site has no secret: set one, then sync. The status keeps
which attempt the result is from. WP-Cron runs only when the site gets visits, so on a quiet site
the retries come later; a [real cron job](https://developer.wordpress.org/plugins/cron/hooking-wp-cron-into-the-system-task-scheduler/)
keeps them on time. Deactivating the plugin or switching the module off cancels every pending
retry.

The request and every answer are described in
[tests/contract/notify.json](tests/contract/notify.json) and its
[README](tests/contract/README.md), shared with the Astro packages.

### WP-CLI

While the module is on:

```sh
wp wpdoctor redirects sync                     # notify every frontend now, as after a change
wp wpdoctor redirects sync --frontend=<url>    # notify one frontend in the settings
wp wpdoctor redirects status [--format=json]   # each frontend's last result: table, json, csv or yaml
wp wpdoctor redirects export [--pretty]        # the payload the rules endpoint serves, as JSON
```

`sync` writes a line per frontend and exits with status 1 when any fails to sync; a frontend that
failed is retried by WP-Cron, as after a change. `status` lists every frontend in the settings
with `frontend`, `result` (`not-notified` before the first notify, otherwise one of the results
above), `time` and `next_retry` in UTC, `attempt`, `rules`, `skipped`, `uncompilable`,
`trailing_slash`, `unreachable` and `message`. `export` warns on standard error when Redirection isn't active, so standard output
stays JSON, and exits with status 1 when Redirection's table can't be read.

## Updates

The plugin updates itself from its GitHub releases, like a plugin from wordpress.org: the update
shows in Dashboard → Updates and on the Plugins screen, installs in one click, and WordPress's
"Enable auto-updates" switch works. Its `Update URI` header,
`https://github.com/dhanukanuwan/wpdoctor-redirection-sync-for-astro`, names the repository, and keeps
WordPress from offering a wordpress.org plugin with the same slug as an update.

WordPress's own update check asks the plugin, which reads the repository's releases from GitHub's
API. It offers the newest release that is:

- published, and not a draft or a pre-release
- tagged `v` and three numbers, such as `v1.2.3`
- carrying the release zip, `wpdoctor-redirection-sync-for-astro.zip`, as an attachment. GitHub's
  source zip is never used: its folder name holds the commit hash, so WordPress would install it
  as a second plugin.

`Requires at least`, `Requires PHP` and `Tested up to` come from that release's `readme.txt`, so
WordPress won't install a release the site's PHP or WordPress is too old for.

The plugin's "View details" window shows the newest release: its version, requirements and date,
the Description section of its `readme.txt`, and a changelog of the newest releases (up to 10)
with their release notes. The plugin's row on the Plugins screen has a **Check for updates** link
for users who may update plugins: it checks GitHub again at once, and says whether a newer
version is available, the plugin is up to date, or why the check failed.

Each check is kept for 12 hours, and a failed one for an hour, in the `wpdoctor_update_check` site
transient. Without a token, GitHub allows 60 requests an hour per IP address, which the sites on a
shared host share. To raise the limit, define a token in `wp-config.php`; a fine-grained token
with no permissions is enough for a public repository:

```php
define( 'WPDOCTOR_GITHUB_TOKEN', 'github_pat_…' );
```

## Uninstall

Deleting the plugin (Plugins → Delete, or `wp plugin uninstall`) removes everything it keeps, on
every site of a network: the options below, the generated secret waiting to be shown, the
pending retries, and the last update check. Redirection's rules and settings stay. With a persistent object cache, a
generated secret that was never shown stays in the cache until it expires, 10 minutes after it
was made. Deactivating the plugin only cancels the retries; the settings stay for when it is
activated again.

## Options

What the plugin stores, for each site:

| Option                         | What it holds                                                                                        |
| ------------------------------ | ---------------------------------------------------------------------------------------------------- |
| `wpdoctor_frontends`           | The frontend URLs, normalized, as a list.                                                            |
| `wpdoctor_secret`              | The generated secret. Not autoloaded. Ignored while `WPDOCTOR_SECRET` is defined.                    |
| `wpdoctor_modules`             | Whether each module is on, by module ID (`redirects`). A module it doesn't list follows its default. |
| `wpdoctor_redirects_status`    | Each frontend's last notify result, by frontend URL. Not autoloaded.                                 |
| `wpdoctor_redirects_sync_path` | Where each frontend receives the notify, after its URL. Default `/_wpdoctor/redirect-sync`.          |

## Development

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

[CONTRIBUTING.md](CONTRIBUTING.md) has the definition of done that these checks enforce.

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

### The release zip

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

### Contract with the Astro packages

`tests/contract/` is a copy of `contract/` in the packages repository: the test data both sides
must agree on, such as the rules the plugin's endpoint must produce from a given set of
Redirection rules. Its [README](tests/contract/README.md) describes each file. Don't edit the copy:
change the packages repository, then run `pnpm contract:sync`.

`pnpm contract:check` (part of `pnpm check`) and the Contract workflow (on every pull request, and
daily) fail when the copy differs from the packages repository's `main`. While that repository is
private, they read it with a token: `CROSS_REPO_READ_TOKEN` in CI, and locally that variable,
`GITHUB_TOKEN` or the GitHub CLI's login. To check against a branch there, set `CONTRACT_REF`.

### Leak check

A pre-commit hook, a commit-message hook and CI check every change against a private list of
forbidden text. The list is not in the repository: the hooks read
`~/.config/wpdoctor/leak-patterns.txt`, and CI reads the `LEAK_PATTERNS` secret. Without the list,
set `LEAK_CHECK_SKIP=1` to skip the local hooks; CI still runs the check. All fixtures and examples
use invented domains and paths, such as `example.com`.

### Releases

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

## Licence

GPL-3.0-or-later. Copyright (C) 2026 Dhanuka Gunarathna. See [LICENSE](LICENSE).
