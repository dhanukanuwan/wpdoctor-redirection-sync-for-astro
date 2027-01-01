=== WPDoctor Astro Headless Bridge ===
Contributors: dhanukanuwan
Tags: astro, headless, redirects, redirection
Requires at least: 6.7
Tested up to: 7.2
Requires PHP: 8.3
Stable tag: 0.0.0
License: GPL-3.0-or-later
License URI: https://www.gnu.org/licenses/gpl-3.0.html

Connects WordPress to a headless Astro frontend. Keeps the frontend's redirects in sync with the Redirection plugin.

== Description ==

WPDoctor Astro Headless Bridge connects a WordPress site that is used as a headless CMS to its Astro frontend.

The first feature is redirect sync: editors keep managing redirects in the Redirection plugin, and the Astro frontend applies them within about a minute of every change.

The plugin is released on GitHub, not on wordpress.org, and updates from there like any other plugin: new versions show in Dashboard → Updates. Until version 1.0, a release may change how the plugin is set up; its release notes say how.

Documentation: [wpdoctor.se](https://wpdoctor.se/).

== Installation ==

1. Download `wpdoctor-astro-headless-bridge.zip` from the newest release on [GitHub](https://github.com/dhanukanuwan/wpdoctor-astro-headless-bridge/releases). Not the "Source code" zip: WordPress would install that as a second plugin.
2. In WordPress, go to Plugins → Add New Plugin → Upload Plugin, choose the zip, and install and activate it.
3. Set it up under Settings → WPDoctor Astro Headless Bridge.

Later versions show in Dashboard → Updates, and WordPress's "Enable auto-updates" switch works for the plugin.

== Frequently Asked Questions ==

= A redirect works in WordPress but not on the Astro site =

Check the Trailing slash column of the sync status, at the top of the settings screen. An Astro site with `trailingSlash: 'always'` adds a slash to every URL before it tries the redirects, and one with `'never'` takes it away, so a rule whose "Ignore trailing slashes" is off, and whose source URL is spelled the other way, never fires there. The column lists such rules, and the warning below the table says how to fix them: switch on "Ignore trailing slashes" in the rule, Redirection's default, or spell its source URL the way the Astro site does.

== Changelog ==

See the release notes on [GitHub](https://github.com/dhanukanuwan/wpdoctor-astro-headless-bridge/releases).
