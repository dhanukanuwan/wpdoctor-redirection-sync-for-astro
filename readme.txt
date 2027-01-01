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

For a WordPress site that is used as a headless CMS with an Astro frontend, and whose redirects are managed in the [Redirection](https://wordpress.org/plugins/redirection/) plugin. Editors keep managing redirects in Redirection, and the Astro site applies them within about a minute of every change.

The plugin does only this. It needs Redirection, and WordPress won't activate it without Redirection active. It doesn't work with other redirect plugins, and it doesn't connect anything else in WordPress to Astro.

On the Astro site, the `@wpdoctor/astro-redirect-sync` integration receives the rules and applies them in Astro's middleware.

The plugin is released on GitHub, not on wordpress.org, and updates from there like any other plugin: new versions show in Dashboard → Updates. Until version 1.0, a release may change how the plugin is set up; its release notes say how.

Documentation: [wpdoctor.se](https://wpdoctor.se/).

== Installation ==

1. Install and activate the [Redirection](https://wordpress.org/plugins/redirection/) plugin, if the site doesn't have it yet. WordPress won't activate this plugin without it.
2. Download `wpdoctor-redirection-sync-for-astro.zip` from the newest release on [GitHub](https://github.com/dhanukanuwan/wpdoctor-redirection-sync-for-astro/releases). Not the "Source code" zip: WordPress would install that as a second plugin.
3. In WordPress, go to Plugins → Add New Plugin → Upload Plugin, choose the zip, and install and activate it.
4. Set it up under Settings → Redirection Sync for Astro.

Later versions show in Dashboard → Updates, and WordPress's "Enable auto-updates" switch works for the plugin.

== Frequently Asked Questions ==

= A redirect works in WordPress but not on the Astro site =

Check the Trailing slash column of the sync status, at the top of the settings screen. An Astro site with `trailingSlash: 'always'` adds a slash to every URL before it tries the redirects, and one with `'never'` takes it away, so a rule whose "Ignore trailing slashes" is off, and whose source URL is spelled the other way, never fires there. The column lists such rules, and the warning below the table says how to fix them: switch on "Ignore trailing slashes" in the rule, Redirection's default, or spell its source URL the way the Astro site does.

== Changelog ==

See the release notes on [GitHub](https://github.com/dhanukanuwan/wpdoctor-redirection-sync-for-astro/releases).
