---
'wpdoctor-redirection-sync-for-astro': minor
---

Redirect sync notices when Redirection's rules change: through its REST routes (including group toggles and bulk actions, which bypass its per-rule hooks), its per-rule hooks, a change to its default flags, or Redirection being activated or deactivated. Each request that changes anything announces it once, at shutdown, with the new `wpdoctor_redirects_changed` action.
