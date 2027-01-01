=== WPDoctor Redirection Sync for Astro ===
Contributors: dhanukanuwan
Tags: astro, headless, redirects, redirection
Requires at least: 6.7
Tested up to: 7.2
Requires PHP: 8.3
Stable tag: 0.0.0
License: GPL-3.0-or-later
License URI: https://www.gnu.org/licenses/gpl-3.0.html

Syncs the redirects managed in the Redirection plugin to a headless Astro site.

== Description ==

Many sites use WordPress as a headless CMS: editors write in WordPress, and an Astro site shows the pages to visitors. Visitors never reach WordPress, so the redirects editors make in the [Redirection](https://wordpress.org/plugins/redirection/) plugin stop working, and old links end in a 404 on the Astro site. The usual workaround, copying the rules into the Astro site's code or the host's config, means every change waits for a developer and a deploy.

This plugin, with the Astro package `@wpdoctor/astro-redirect-sync`, fixes that:

* Editors keep managing redirects in Redirection, as they always have.
* The Astro site applies every change within about a minute, with no rebuild and no deploy.
* Each redirect behaves on the Astro site as it does in WordPress.

The plugin does only this. It needs Redirection, and WordPress won't activate it without Redirection active. It doesn't work with other redirect plugins, and it doesn't connect anything else in WordPress to Astro.

The plugin is released on GitHub, not on wordpress.org, and updates from there like any other plugin: new versions show in Dashboard → Updates. Until version 1.0, a release may change how the plugin is set up; its release notes say how.

The documentation, with a guide for each host and troubleshooting, is on [wpdoctor.se](https://wpdoctor.se/en/docs/redirect-sync/). The [README on GitHub](https://github.com/dhanukanuwan/wpdoctor-redirection-sync-for-astro#readme) has the same setup steps.

== Installation ==

1. Install and activate the [Redirection](https://wordpress.org/plugins/redirection/) plugin, if the site doesn't have it yet, and finish its setup under Tools → Redirection.
2. Download `wpdoctor-redirection-sync-for-astro.zip` from the newest release on [GitHub](https://github.com/dhanukanuwan/wpdoctor-redirection-sync-for-astro/releases). Not the "Source code" zip: WordPress would install that as a second plugin.
3. Go to Plugins → Add New Plugin → Upload Plugin, choose the zip, and install and activate it.
4. Under Settings → Redirection Sync for Astro, press Generate a secret, and copy it: it is shown once.
5. Set up the Astro site with `@wpdoctor/astro-redirect-sync`, giving it the secret as `WPDOCTOR_SECRET` and this site's address as `WPDOCTOR_WORDPRESS_URL`, and deploy it.
6. Back in the settings, add the Astro site's address under Frontend URLs, save, and press Sync now. The result says "Waiting for the report" for a moment: reload the page, and it should say "Synced: new rules".

Later versions show in Dashboard → Updates, and WordPress's "Enable auto-updates" switch works for the plugin.

== Frequently Asked Questions ==

= Why isn't the plugin in the WordPress plugin directory? =

It is released on GitHub instead, and that doesn't mean it gets less care:

* It is easier to maintain there, next to its Astro package, and anyone can report a problem or suggest a change with an issue or a pull request.
* Before a change is merged, its code must pass the WordPress Coding Standards (WPCS), including their security rules for escaping output, handling input and checking nonces. It must also pass static analysis with PHPStan, and the plugin's tests on PHP 8.3 to 8.6 and in a real WordPress with Redirection.
* We follow new releases of Redirection and Astro and check the plugin against them. Every week, an automatic test compares the Astro package's redirects with the newest release of Redirection.
* You upload the zip once. After that, new versions show in Dashboard → Updates like any other plugin's, and install in one click, or automatically if you switch on auto-updates.

= How do I report a bug, a security issue or a feature request? =

* A security issue: please don't open a public issue. Report it privately with [Report a vulnerability](https://github.com/dhanukanuwan/wpdoctor-redirection-sync-for-astro/security/advisories/new) on GitHub. SECURITY.md in the repository says what to include.
* A bug: check the [troubleshooting page](https://wpdoctor.se/en/docs/redirect-sync/troubleshooting/) first. If it doesn't help, [open a bug report](https://github.com/dhanukanuwan/wpdoctor-redirection-sync-for-astro/issues/new?template=bug_report.yml) on GitHub. Never paste the shared secret in an issue.
* A feature request: [open a feature request](https://github.com/dhanukanuwan/wpdoctor-redirection-sync-for-astro/issues/new?template=feature_request.yml) on GitHub.

= The sync status shows an error =

The message below the result says what to do. The [troubleshooting page](https://wpdoctor.se/en/docs/redirect-sync/troubleshooting/) lists every result, with its fix.

= A redirect works in WordPress but not on the Astro site =

Check the Trailing slash column of the sync status, at the top of the settings screen. An Astro site with `trailingSlash: 'always'` adds a slash to every URL before it tries the redirects, and one with `'never'` takes it away, so a rule whose "Ignore trailing slashes" is off, and whose source URL is spelled the other way, never fires there. The column lists such rules, and the warning below the table says how to fix them: switch on "Ignore trailing slashes" in the rule, Redirection's default, or spell its source URL the way the Astro site does.

== Changelog ==

See the release notes on [GitHub](https://github.com/dhanukanuwan/wpdoctor-redirection-sync-for-astro/releases).
