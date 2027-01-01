---
'wpdoctor-redirection-sync-for-astro': minor
---

A notify that fails is retried by WP-Cron, for each frontend on its own: a minute after the failure, then two minutes after that, and so on, up to ten retries. A success ends the retries and a newer change starts them again; deactivating the plugin or switching the module off cancels them.
