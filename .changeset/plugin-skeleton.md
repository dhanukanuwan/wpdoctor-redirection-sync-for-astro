---
'wpdoctor-redirection-sync-for-astro': minor
---

The plugin now starts its modules, of which redirect sync is the first and is on by default. On a site whose PHP is older than 8.3 or whose WordPress is older than 6.7, it shows an admin notice and loads nothing else.
