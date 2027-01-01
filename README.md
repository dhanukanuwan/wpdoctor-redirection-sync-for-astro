# WPDoctor Redirection Sync for Astro

Keeps the redirects you manage in the [Redirection](https://wordpress.org/plugins/redirection/)
plugin working on a headless Astro site. Published by [WPDoctor](https://wpdoctor.se/).

**Documentation:** [wpdoctor.se/en/docs/redirect-sync](https://wpdoctor.se/en/docs/redirect-sync/), with a guide for each host (Node,
Cloudflare, Netlify and Vercel) and troubleshooting.

## Why this exists

Many sites use WordPress as a headless CMS: editors write in WordPress, and an Astro site shows the
pages to visitors. Visitors never reach WordPress, so the redirects editors make in the Redirection
plugin stop working. A visitor who opens an old link gets a 404 from the Astro site.

The usual workarounds all take redirects out of editors' hands. Developers copy the rules into the
Astro config or the host's redirect file, and every change then waits for a developer and a deploy.

This plugin, with the Astro package
[`@wpdoctor/astro-redirect-sync`](https://github.com/dhanukanuwan/astro-redirect-sync/tree/main/packages/astro-redirect-sync),
fixes that:

- Editors keep managing redirects in Redirection, as they always have.
- The Astro site applies every change within about a minute, with no rebuild and no deploy.
- Each redirect behaves on the Astro site as it does in WordPress: same match, same target, same
  status. The Astro package's matching is tested against Redirection itself.

The plugin does only this. It needs the Redirection plugin, doesn't work with other redirect plugins,
and doesn't connect anything else in WordPress to Astro.

## How it works, in short

1. An editor changes a redirect in Redirection.
2. The plugin tells each Astro site that the rules changed, with a request signed by a secret the two
   sites share.
3. The Astro site fetches the new rules from WordPress and stores them.
4. From then on, the Astro site answers old URLs with the redirect, as WordPress would.

If a notice fails, the plugin retries it for about an hour, and the settings screen shows what went
wrong:

![The sync status on the plugin's settings screen: two Astro sites, each synced, with 28 rules](docs/images/sync-status.png)

## What you need

- **WordPress 6.7** or later, on **PHP 8.3** or later.
- The **Redirection** plugin, installed and active. WordPress won't activate this plugin without it.
- An **Astro site** with the
  [`@wpdoctor/astro-redirect-sync`](https://github.com/dhanukanuwan/astro-redirect-sync/tree/main/packages/astro-redirect-sync)
  package. Its README covers the Astro side; you can set up both sides in the order below.
- The two sites must reach each other. WordPress sends requests to the Astro site's address, over
  `https` (plain `http` works only for `localhost`). The Astro site's server fetches the rules from
  WordPress.

## Why it's on GitHub, not in the plugin directory

You won't find this plugin in the WordPress plugin directory on wordpress.org. It is released here
on GitHub instead, and that doesn't mean it gets less care:

- **Easier to maintain, and open to contributions.** The plugin, its Astro package and their
  releases all live on GitHub, so one change can cover both sides. Anyone can report a problem or
  suggest a change: see
  [Report a bug, a security issue or a feature request](#report-a-bug-a-security-issue-or-a-feature-request),
  and [CONTRIBUTING.md](CONTRIBUTING.md) for pull requests.
- **Checked on every change.** Before a change is merged, its code must pass the WordPress Coding
  Standards (WPCS), including their security rules for escaping output, handling input and checking
  nonces. It must also pass static analysis with PHPStan, and the plugin's tests on PHP 8.3 to 8.6
  and in a real WordPress with Redirection.
- **Kept compatible with Redirection and Astro.** We follow new releases of Redirection and Astro
  and check the plugin against them. Every week, an automatic test compares the Astro package's
  redirects with the newest release of Redirection.
- **Updates from WordPress admin.** You upload the zip once. After that, new versions show in
  **Dashboard → Updates** like any other plugin's, and install in one click, or automatically if
  you switch on auto-updates. You never upload the plugin again. See [Updates](#updates).

## Install and set up

The same steps are in the documentation: [Install Redirect Sync](https://wpdoctor.se/en/docs/redirect-sync/install/).

### Step 1: Install and activate Redirection

If the site doesn't have it yet: **Plugins → Add New Plugin**, search for **Redirection** (by John
Godley), then **Install Now** and **Activate**. Open **Tools → Redirection** once, and finish its
setup wizard so that it creates its database tables.

### Step 2: Install this plugin

1. Download `wpdoctor-redirection-sync-for-astro.zip` from the newest release on
   [GitHub](https://github.com/dhanukanuwan/wpdoctor-redirection-sync-for-astro/releases). Take the
   file with that name, **not** "Source code (zip)": WordPress would install that one as a broken,
   second plugin.
2. In WordPress, go to **Plugins → Add New Plugin → Upload Plugin**, choose the zip, then press
   **Install Now** and **Activate Plugin**.

Updates then show in **Dashboard → Updates** like any other plugin's, and WordPress's "Enable
auto-updates" link works for it.

### Step 3: Create the shared secret

The secret signs every request between WordPress and the Astro site, so nobody else can trigger a
sync or read your rules.

1. Go to **Settings → Redirection Sync for Astro**.
2. Under **Shared secret**, press **Generate a secret**.
3. **Copy the secret now.** It is shown only once. You need it for the Astro site in step 4.

Instead, you can set the secret in `wp-config.php`, which is handy when each environment needs its
own (see [The secret in wp-config.php](#the-secret-in-wp-configphp)).

### Step 4: Set up the Astro site

Follow the
[Astro package's setup](https://github.com/dhanukanuwan/astro-redirect-sync/tree/main/packages/astro-redirect-sync#install-and-set-up),
or the [guide for your host](https://wpdoctor.se/en/docs/redirect-sync/hosts/): Node, Cloudflare, Netlify or Vercel. You give the Astro site two values:

- `WPDOCTOR_SECRET`: the secret from step 3.
- `WPDOCTOR_WORDPRESS_URL`: this WordPress site's address, such as `https://cms.example.com`.

Deploy the Astro site before you go on: WordPress can only notify a site that is running the
package.

### Step 5: Add the Astro site's address

1. Back in **Settings → Redirection Sync for Astro**, under **Frontends**, enter the Astro site's
   address in **Frontend URLs**, such as `https://www.example.com`. If the Astro site has a `base`
   (it lives below a path), include it: `https://example.com/shop`.
2. Several Astro sites can use the same WordPress: put one address per line.
3. Press **Save Changes**.

### Step 6: Sync and check

1. At the top of the same screen, press **Sync now**.
2. The **Result** column says **Waiting for the report**: the Astro site got the notice and is
   fetching the redirects. Reload the page after a few seconds.
3. The **Result** column should now say **Synced: new rules** (or **Synced: already up to date**),
   and **Rules** should show how many redirects the Astro site holds.
4. If the result says something else, look it up in [Troubleshooting](#troubleshooting).

### Step 7: Test a redirect

Pick a redirect from **Tools → Redirection**, such as `/old-page/` to `/new-page/`, and open the old
URL on the Astro site. Or, in a terminal:

```sh
curl -I https://www.example.com/old-page/
```

You should see the redirect's status and target:

```http
HTTP/2 301
location: /new-page/
x-redirect-by: redirection
```

From now on, every change in Redirection reaches the Astro site within about a minute. Nothing else
needs doing.

## Settings

All settings are in **Settings → Redirection Sync for Astro**, for users who can manage options. The
[WordPress reference](https://wpdoctor.se/en/docs/redirect-sync/wordpress/) in the documentation covers them, the sync status and WP-CLI
in more detail.

![The settings screen: the sync status, the frontend URLs, the sync path and the shared secret](docs/images/settings-screen.png)

| Setting           | What it is                                                                                                                                                                                                                 |
| ----------------- | -------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| **Sync status**   | Each Astro site's last sync: when, the result, how many rules it holds, and any rules it can't use. **Sync now** syncs every site; each row's **Sync** button syncs one.                                                   |
| **Frontend URLs** | The Astro sites to keep in sync, one address per line. `https` is required, except for `localhost`. Include the site's `base` path if it has one.                                                                          |
| **Sync path**     | Where each Astro site receives the sync request, after its address. Leave it empty for the default, `/_wpdoctor/redirect-sync`. Change it only together with the Astro site's `syncPath` option; the two must be the same. |
| **Shared secret** | Shows whether a secret is set and where it comes from. **Generate a secret** (or **Replace the secret**) makes a new one and shows it once.                                                                                |

### The secret in wp-config.php

Define the secret in `wp-config.php`, and it takes the place of the one in the settings:

```php
define( 'WPDOCTOR_SECRET', 'the same value as on the Astro site' );
```

- It must be at least 32 characters long. To make one, run `openssl rand -hex 32` in a terminal.
- Use a different secret for each environment. A staging site with a copy of the production
  database would otherwise sign with production's secret. On a copy that must not sync at all,
  define it as an empty string: nothing is signed or sent.
- Replacing the secret stops syncing until every Astro site has the new one.

### Trailing slashes

Keep Redirection's **Ignore trailing slashes** option switched on, both in Redirection's settings and
in each redirect. It is on by default. A redirect then works whether the visitor's URL ends with a
slash or not.

With it off, a redirect can fail on the Astro site even though it works in WordPress. This happens
when the Astro site's `trailingSlash` setting adds or removes the slash before it looks at the
redirects:

| The Astro site's `trailingSlash` | A redirect with "Ignore trailing slashes" off never fires when its source URL |
| -------------------------------- | ----------------------------------------------------------------------------- |
| `'always'`                       | doesn't end with `/` and has no file extension, such as `/old-page`           |
| `'never'`                        | ends with `/`, such as `/old-page/`                                           |
| any                              | ends with two slashes or more, such as `/old-page//`                          |
| `'ignore'`, Astro's default      | never: every redirect works as in WordPress                                   |

You don't have to find these yourself. After each sync, the **Trailing slash** column of the sync
status lists the redirects that can't fire, each linked to the redirect in Redirection, and a
warning below the table says how to fix them.

### Sites that lock the REST API

Some sites allow only logged-in users into the WordPress REST API. The plugin lets the Astro site's
signed requests (for the rules, and its report after a sync) past such a lock, with nothing to
configure, when the lock is a
`rest_authentication_errors` filter that respects earlier authentication, as the
[REST API handbook's example](https://developer.wordpress.org/rest-api/frequently-asked-questions/#require-authentication-for-all-requests)
does.

Two kinds of lock still refuse it: a filter that refuses everyone not logged in, whatever came before,
and a lock outside WordPress (the web server, a firewall, a security service). Allow
`/wp-json/wpdoctor/v1/redirects` and `/wp-json/wpdoctor/v1/redirects/report` (a `POST`) through
such a lock. The sync status shows **The frontend couldn't pull the rules**, or stays at
**Waiting for the report**, until you do.

### WP-CLI

```sh
wp wpdoctor redirects sync                     # sync every Astro site now
wp wpdoctor redirects sync --frontend=<url>    # sync one Astro site from the settings
wp wpdoctor redirects status [--format=json]   # each site's last result (table, json, csv or yaml)
wp wpdoctor redirects export [--pretty]        # the rules the Astro sites get, as JSON
```

`sync` exits with status 1 when any site fails to sync, and prints why.

## Troubleshooting

The documentation has a [troubleshooting page](https://wpdoctor.se/en/docs/redirect-sync/troubleshooting/) for both sides, and the
[limits and gotchas](https://wpdoctor.se/en/docs/redirect-sync/limits/) worth knowing before you start.

### The result in the sync status

The **Result** column shows each Astro site's last sync. Below the result it says what to do, and,
after "Said:", the error the Astro site or the connection gave.

| Result                                         | What it means                                                                                            | How to fix it                                                                                                                                                                                                                                                                                               |
| ---------------------------------------------- | -------------------------------------------------------------------------------------------------------- | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| **Synced: new rules** / **already up to date** | All good.                                                                                                | Nothing.                                                                                                                                                                                                                                                                                                    |
| **Waiting for the report**                     | The Astro site took the notice, and is fetching the rules. It reports back within seconds.               | Reload the page. If it stays, the report never reached WordPress: the Astro site's server log says why (look for `couldn't be reported to WordPress`). WordPress notifies the site again after a minute, and says so below the result.                                                                      |
| **Not notified yet**                           | The site was added and no change has happened since.                                                     | Press **Sync now**.                                                                                                                                                                                                                                                                                         |
| **Not sent: no secret**                        | WordPress has no usable secret, so it sent nothing.                                                      | Generate one (step 3), or fix `WPDOCTOR_SECRET` in `wp-config.php`: it must be at least 32 characters. Then press **Sync now**.                                                                                                                                                                             |
| **The frontend has no secret**                 | The Astro site has no `WPDOCTOR_SECRET`, or one shorter than 32 characters.                              | Set `WPDOCTOR_SECRET` on the Astro site's server to the same value as WordPress's, and restart or redeploy it.                                                                                                                                                                                              |
| **Signature refused**                          | The two sites have different secrets.                                                                    | Copy the secret again so both are exactly the same. Watch for spaces or line breaks at the ends. If you lost it, **Replace the secret** and set the new one on the Astro site.                                                                                                                              |
| **Clock skew**                                 | The secret is right, but the two servers' clocks are more than 5 minutes apart.                          | Make both servers keep the time with NTP.                                                                                                                                                                                                                                                                   |
| **The frontend couldn't pull the rules**       | The Astro site got the notice, but its request for the rules failed.                                     | Check that the Astro site's `WPDOCTOR_WORDPRESS_URL` is this site's address, that its server can reach it, and that no lock or firewall refuses `/wp-json/wpdoctor/v1/redirects` (see [Sites that lock the REST API](#sites-that-lock-the-rest-api)). The Astro site's server log says exactly what failed. |
| **The frontend couldn't store the rules**      | The Astro site got the rules, but its storage refused them.                                              | Check the storage the Astro site uses (a Cloudflare KV namespace, Redis, Netlify Blobs…): that it exists, is connected, and has room. The Astro site's server log says why.                                                                                                                                 |
| **Unexpected answer**                          | Something answered that isn't the Astro package, or a version that doesn't match this plugin.            | Check the frontend URL and the **Sync path**. Update `@wpdoctor/astro-redirect-sync` to the newest version, and the plugin too: the two must be current together.                                                                                                                                           |
| **HTTP error** (with a number)                 | Something else answered: 404 if the address or sync path is wrong, or a proxy's error page.              | Check the frontend URL, including its `base` path, and that the **Sync path** equals the Astro site's `syncPath`. A 404 can also mean the Astro site has no adapter, so it has no server routes.                                                                                                            |
| **Timed out**                                  | The Astro site didn't answer within 10 seconds.                                                          | Check that it's running and not overloaded. The plugin retries on its own.                                                                                                                                                                                                                                  |
| **Unreachable**                                | WordPress couldn't connect at all: a wrong address, DNS, a refused connection, or a certificate problem. | Check the address, and that the WordPress server can open it: `curl -I https://www.example.com/` on that server. `http://` works only for `localhost`.                                                                                                                                                      |

A site that failed is retried automatically: a minute later, then two minutes after that, and so on,
for about an hour. A line such as **Retry 2 of 10 in 3 mins** below the result means a retry is waiting. Retries
run on WP-Cron, which runs only when the site gets visits, so on a quiet site they can come later.

### Other columns

- **Skipped:** redirects the Astro site can't serve, so they aren't sent: those that match on more
  than the URL (login state, referrer, cookie…), that don't redirect to a URL (an error page, a
  pass-through), that have a status outside 300–399, or that have no target. Redirection doesn't
  redirect with the last kind either.
- **Can't compile:** regex redirects that use a feature JavaScript lacks, such as possessive
  quantifiers. Each links to the redirect; rewrite its pattern.
- **Trailing slash:** the Astro site's `trailingSlash` setting, and any redirects it keeps from firing.
  See [Trailing slashes](#trailing-slashes).

### Notices and errors in WordPress

| You see                                                                                             | What to do                                                                                                                                                                                                                   |
| --------------------------------------------------------------------------------------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| "WPDoctor Redirection Sync for Astro requires 1 plugin to be installed and activated: Redirection." | Install and activate Redirection first (step 1), then activate this plugin.                                                                                                                                                  |
| "Redirect sync needs the Redirection plugin, and it isn't active"                                   | Redirection was deactivated. Activate it again; until then the Astro sites get no redirects.                                                                                                                                 |
| "Redirect sync can't find Redirection's table"                                                      | Redirection's setup isn't finished. Open **Tools → Redirection** and complete its setup.                                                                                                                                     |
| "Redirect sync couldn't read Redirection's rules from the database"                                 | A database error. The Astro sites keep the rules they have. Check the database, then press **Sync now**.                                                                                                                     |
| "… is not running. It needs PHP 8.3 or later" (or WordPress 6.7)                                    | Ask your host to upgrade PHP, or update WordPress.                                                                                                                                                                           |
| "… is not running: its vendor folder is missing"                                                    | You installed GitHub's "Source code" zip. Delete the plugin and install `wpdoctor-redirection-sync-for-astro.zip` from the release (step 2).                                                                                 |
| "The frontend URLs were not changed, because this URL is not valid"                                 | Each line must be a full address that starts with `https://` (`http://` only for `localhost`), with no `?query` or `#fragment`. Nothing was saved; fix the line named.                                                       |
| "The sync path was not changed, because … is not a valid path"                                      | Use a path like `/_wpdoctor/redirect-sync`: it starts with `/`, has no trailing slash, and uses only letters, digits, `.`, `_`, `~` and `-`.                                                                                 |
| "… is shorter than 32 characters, so nothing is signed"                                             | The secret is too short. Generate a new one, or make `WPDOCTOR_SECRET` in `wp-config.php` longer.                                                                                                                            |
| "GitHub's rate limit for this server is used up" (when checking for updates)                        | Many sites on your host share GitHub's limit of 60 checks an hour. Wait, or add a GitHub token: `define( 'WPDOCTOR_GITHUB_TOKEN', 'github_pat_…' );` in `wp-config.php`. A fine-grained token with no permissions is enough. |

### A redirect works in WordPress but not on the Astro site

Go through these in order:

1. **Is the redirect enabled** in Redirection, and does it redirect to a URL? Disabled redirects, and
   those counted under **Skipped**, aren't sent.
2. **Did the last sync succeed?** Press **Sync now** and check the result.
3. **Is it listed under Can't compile or Trailing slash?** Fix it as the warning says.
4. **Is the old URL a page that still exists on the Astro site?** The Astro site serves its own
   prerendered pages before it looks at the redirects. Delete the page, or make it render on demand.
5. **Is the URL excluded** by the Astro site's `exclude` option?
6. **Is there a cache** (a CDN, the browser) serving an older answer? Test with `curl -I`, which
   skips the browser cache.

## Documentation

The full documentation is on [wpdoctor.se](https://wpdoctor.se/en/docs/redirect-sync/):

- [Install](https://wpdoctor.se/en/docs/redirect-sync/install/): both sides, from the start to a working redirect.
- Host guides: [Node](https://wpdoctor.se/en/docs/redirect-sync/hosts/node/), [Cloudflare](https://wpdoctor.se/en/docs/redirect-sync/hosts/cloudflare/),
  [Netlify](https://wpdoctor.se/en/docs/redirect-sync/hosts/netlify/) and [Vercel](https://wpdoctor.se/en/docs/redirect-sync/hosts/vercel/).
- [WordPress reference](https://wpdoctor.se/en/docs/redirect-sync/wordpress/): the settings, the sync status, `wp-config.php` and WP-CLI.
- [Astro reference](https://wpdoctor.se/en/docs/redirect-sync/astro/): the integration's options, storage and runtime API.
- [How it works](https://wpdoctor.se/en/docs/redirect-sync/how-it-works/), [Troubleshooting](https://wpdoctor.se/en/docs/redirect-sync/troubleshooting/) and
  [Limits and gotchas](https://wpdoctor.se/en/docs/redirect-sync/limits/).

## Report a bug, a security issue or a feature request

- **A security issue:** please don't open an issue, because issues are public. Report it privately
  under this repository's **Security** tab, with **Report a vulnerability**
  ([the report form](https://github.com/dhanukanuwan/wpdoctor-redirection-sync-for-astro/security/advisories/new)).
  [SECURITY.md](SECURITY.md) says what to include and what happens next.
- **A bug:** check [Troubleshooting](#troubleshooting) first. If it doesn't help,
  [open a bug report](https://github.com/dhanukanuwan/wpdoctor-redirection-sync-for-astro/issues/new?template=bug_report.yml).
  The form asks for what happened, the steps that show it, the sync status and your versions.
  Never paste the shared secret in an issue.
- **A feature request:**
  [open a feature request](https://github.com/dhanukanuwan/wpdoctor-redirection-sync-for-astro/issues/new?template=feature_request.yml),
  and say what you're trying to do as well as the change you have in mind.

Not sure which repository? A problem in WordPress (the settings screen, the sync status, WP-CLI)
belongs here. A problem on the Astro site (redirects that don't fire there, build errors, the site's
log messages) belongs in
[astro-redirect-sync](https://github.com/dhanukanuwan/astro-redirect-sync/issues/new/choose). If you
can't tell, open it in either, and we'll move it.

## Updates

New versions show in **Dashboard → Updates** and on the Plugins screen, and install in one click.
WordPress's **Enable auto-updates** link works for the plugin too. WordPress checks for a new version
twice a day. To check at once, press **Check for updates** in the plugin's row on the Plugins screen.

Update the plugin and the Astro package together: each release's notes say when one needs a newer
version of the other.

## Uninstall

Deactivating the plugin stops syncing and cancels pending retries. The settings stay, for when it is
activated again. Deleting it (**Plugins → Delete**) also removes its settings, secret and sync
status, on every site of a network. Your redirects in Redirection are never touched.

## For developers

- [docs/development.md](docs/development.md): setting up the repository, tests, the release zip and
  releases.
- [docs/how-it-works.md](docs/how-it-works.md): the rules endpoint, change detection, the sync
  request and its answers, the updater and what the plugin stores.
- [CONTRIBUTING.md](CONTRIBUTING.md): how changes are made and when they are done.

## Licence

GPL-3.0-or-later. Copyright (C) 2026 Dhanuka Gunarathna. See [LICENSE](LICENSE).

[Redirection](https://redirection.me/) is a plugin by John Godley, and Astro is made by the Astro
team. This plugin works with both, and is not made or endorsed by either.
