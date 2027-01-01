# How the plugin works

For maintainers, and for developers who build on the plugin. Users: see the
[README](../README.md). Setting up the repository, tests and releases: [development.md](development.md).

## Request signature

Requests between the two sides carry `X-WPDoctor-Timestamp` (Unix seconds) and
`X-WPDoctor-Signature: sha256=<hex>`, the HMAC-SHA256 of `timestamp.METHOD.path.body` keyed with
the secret. The path is the request target as sent, query string included. A receiver refuses a
timestamp more than 300 seconds from its own clock, and checks the signature first, so it can tell
clock skew apart from a wrong secret. The full rules and test vectors are in
[tests/contract/signing.json](../tests/contract/signing.json), shared with the Astro packages.

## Redirection's rules

The plugin reads the [Redirection](https://redirection.me/) plugin's rules straight from its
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

## Rules endpoint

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
`true`. The report route, `/wp-json/wpdoctor/v1/redirects/report`, is authenticated the same way,
except that a failed signature is refused whoever is logged in: only a signed report is taken.

The payload's full description, with an example and the rows it comes from, is in
[tests/contract/payload.json](../tests/contract/payload.json) and its
[README](../tests/contract/README.md), shared with the Astro packages.

## Change detection

The plugin notices when what the rules endpoint serves changes, however the change was made:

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

## Notify

After a change, each frontend gets a signed request telling it to pull the rules, with a new
random ID each time:

```http
POST https://www.example.com/_wpdoctor/redirect-sync
Content-Type: application/json
X-WPDoctor-Timestamp: 1798761600
X-WPDoctor-Signature: sha256=…

{"event":"redirects.changed","id":"5f0c2a9e4b7d4c1e8a3f6b2d9e0c7a14"}
```

The frontend answers at once: `202 {"id": …}` when it takes the notify. It then pulls the rules
from the rules endpoint, stores them, and reports how that went with a signed
`POST /wp-json/wpdoctor/v1/redirects/report`: the notify's ID with the result, or with what
failed. Until the report comes, the frontend's status is `pending`.

Why the frontend doesn't pull first and answer after: the request that sends the notify holds a
PHP worker while it waits for the answer, and the frontend's pull of the rules needs another. On a
site with two workers, as Local and many small hosts have, two changes within a second or so
would leave both workers waiting for pulls that no free worker could serve, until the pulls timed
out. With the answer first, the worker is free again in milliseconds. The status is written
before the notify goes out, since the report can come before the answer does, and every change to
it is a compare-and-swap on its row, since reports come in requests of their own.

The path after the frontend's URL is the **Sync path** setting, `/_wpdoctor/redirect-sync`
unless you change it to match the frontends' `syncPath` option. It is `/` and one or more
segments of `A`–`Z`, `a`–`z`, `0`–`9`, `.`, `_`, `~` and `-`, with no trailing slash, at most 200
characters; an empty field saves the default. A frontend below a path gets it there:
`https://example.com/shop` is sent `/shop/_wpdoctor/redirect-sync`, and that is the path signed. The frontends are sent one after
another, each with 10 seconds to answer, and redirects aren't followed. The last result for each
frontend is kept in `wpdoctor_redirects_status`, with the notify's ID, the rule count, the rules it
couldn't compile and its trailing slash setting with the rules that setting keeps from firing (see
[Trailing slashes](../README.md#trailing-slashes) in the README), from its report, and the number of rules the payload
skips:

| Result               | What happened                                                         |
| -------------------- | --------------------------------------------------------------------- |
| `pending`            | The frontend took the notify, and its report hasn't come yet          |
| `ok`                 | The frontend reported that it pulled and stored the rules             |
| `clock-skew`         | The frontend found the signature right, but more than 300 seconds off |
| `unauthorized`       | The frontend refused the signature: another secret                    |
| `frontend-no-secret` | The frontend has no secret                                            |
| `wordpress-failed`   | The frontend couldn't pull the rules from WordPress                   |
| `storage-failed`     | The frontend reported that it couldn't store the rules                |
| `invalid-response`   | A `200` or `202` answer that isn't the contract's                     |
| `http-error`         | Any other answer, such as a proxy's error page; its status is kept    |
| `timeout`            | No answer within 10 seconds                                           |
| `unreachable`        | No answer at all: DNS, a refused connection, TLS                      |
| `no-secret`          | This site has no usable secret, so nothing was sent                   |

The status panel shows each result in words, with what to do about it. `clock-skew` is shown as
clock skew, not as a refused signature: the secret is right, and only the clocks of the two sites
are more than 5 minutes apart.

### Retries

A notify that fails is retried by WP-Cron, for each frontend on its own (the
`wpdoctor_redirects_retry` event, with the frontend's URL as its argument). Retry 1 runs a minute
after the failure, retry 2 two minutes after retry 1, and so on up to retry 10, about 55 minutes
after the change. The next retry is scheduled when the notify is sent, so it also runs when the
frontend takes the notify and its report never comes: a minute is the wait the contract gives a
report. A report of success ends the retries, and a newer change starts them again from the
beginning. A retry that runs anyway after a success sends nothing: WP-Cron keeps its events in one
option that requests write without a lock, so two requests at once can bring a cancelled one back. Nothing is retried while this site has no secret: set one, then sync. The status keeps
which attempt the result is from. WP-Cron runs only when the site gets visits, so on a quiet site
the retries come later; a [real cron job](https://developer.wordpress.org/plugins/cron/hooking-wp-cron-into-the-system-task-scheduler/)
keeps them on time. Deactivating the plugin cancels every pending retry.

The request, every answer and the report are described in
[tests/contract/notify.json](../tests/contract/notify.json) and its
[README](../tests/contract/README.md), shared with the Astro packages.

## WP-CLI

The plugin adds these commands:

```sh
wp wpdoctor redirects sync                     # notify every frontend now, as after a change
wp wpdoctor redirects sync --frontend=<url>    # notify one frontend in the settings
wp wpdoctor redirects status [--format=json]   # each frontend's last result: table, json, csv or yaml
wp wpdoctor redirects export [--pretty]        # the payload the rules endpoint serves, as JSON
```

`sync` waits up to 15 seconds for the frontends' reports (WP-CLI runs outside the web server's PHP
workers, so it can), writes a line per frontend, and exits with status 1 when any fails to sync or
doesn't report in time; such a frontend is retried by WP-Cron, as after a change. Sync now on the
settings screen doesn't wait: its rows say **Waiting for the report** until the page is reloaded. `status` lists every frontend in the settings
with `frontend`, `result` (`not-notified` before the first notify, otherwise one of the results
above), `time` and `next_retry` in UTC, `attempt`, `rules`, `skipped`, `uncompilable`,
`trailing_slash`, `unreachable` and `message`. `export` warns on standard error when Redirection isn't active, so standard output
stays JSON, and exits with status 1 when Redirection's table can't be read.

## The settings screen

Redirect sync prints its status at the top of the screen, outside its settings form, on the
`wpdoctor_settings_before_form` action.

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

| Option                         | What it holds                                                                               |
| ------------------------------ | ------------------------------------------------------------------------------------------- |
| `wpdoctor_frontends`           | The frontend URLs, normalized, as a list.                                                   |
| `wpdoctor_secret`              | The generated secret. Not autoloaded. Ignored while `WPDOCTOR_SECRET` is defined.           |
| `wpdoctor_redirects_status`    | Each frontend's last notify result, by frontend URL. Not autoloaded.                        |
| `wpdoctor_redirects_sync_path` | Where each frontend receives the notify, after its URL. Default `/_wpdoctor/redirect-sync`. |
