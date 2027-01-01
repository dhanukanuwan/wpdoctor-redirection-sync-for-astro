---
'wpdoctor-redirection-sync-for-astro': minor
---

First release. The plugin keeps the redirects you manage in the [Redirection](https://redirection.me/) plugin working on a headless Astro site with [`@wpdoctor/astro-redirect-sync`](https://www.npmjs.com/package/@wpdoctor/astro-redirect-sync). After every change to Redirection's rules, it sends each Astro site a signed notice, and the site fetches the rules from the plugin's REST route: the change applies within about a minute, with no rebuild and no deploy. **Settings → Redirection Sync for Astro** holds the Astro sites' addresses, the shared secret (or `WPDOCTOR_SECRET` in `wp-config.php`) and each site's sync status, with **Sync now**. A notice that fails is retried for about an hour, `wp wpdoctor redirects sync`, `status` and `export` work from WP-CLI, and new versions show in **Dashboard → Updates**. Needs WordPress 6.7, PHP 8.3 and the Redirection plugin. See [the documentation](https://wpdoctor.se/en/docs/redirect-sync/).
