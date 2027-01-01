---
'wpdoctor-redirection-sync-for-astro': minor
---

The settings screen has a shared secret, which will sign the requests between WordPress and its frontends. Generate one with the button (it is shown once, to copy to the frontends), or define `WPDOCTOR_SECRET` in `wp-config.php`, which overrides the settings. The screen shows only whether a secret is set and where it comes from.
