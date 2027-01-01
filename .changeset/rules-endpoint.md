---
'wpdoctor-redirection-sync-for-astro': minor
---

New REST route, `GET /wp-json/wpdoctor/v1/redirects`: Redirection's enabled rules with their flags resolved as Redirection resolves them, a version that is also the ETag (`If-None-Match` gets a 304), and the rules it can't serve counted by reason. It answers requests signed with the shared secret, and users who can manage options.
