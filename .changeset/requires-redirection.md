---
'wpdoctor-redirection-sync-for-astro': minor
---

The plugin's header says `Requires Plugins: redirection`: WordPress won't activate the plugin without Redirection active, the Plugins screen lists Redirection as required, and it doesn't offer to deactivate Redirection while the plugin is active. If Redirection is deactivated another way, such as with WP-CLI, the plugin's notice still says the frontends get no rules.
