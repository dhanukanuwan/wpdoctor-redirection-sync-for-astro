---
'wpdoctor-redirection-sync-for-astro': minor
---

The plugin updates itself from its GitHub releases: a newer release shows in Dashboard → Updates and on the Plugins screen, and installs in one click or by auto-update. Only published, stable releases tagged `v1.2.3` with the release zip attached are offered, with the requirements of their `readme.txt`. Checks are cached for 12 hours (an hour after a failure); an optional `WPDOCTOR_GITHUB_TOKEN` raises GitHub's rate limit.
