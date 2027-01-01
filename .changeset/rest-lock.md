---
'wpdoctor-redirection-sync-for-astro': minor
---

Sites that let only logged-in users into the REST API now answer the frontends' signed request for the rules. A valid signature authenticates the request on `rest_authentication_errors`, first, so a lock that lets already-authenticated requests through (as the REST API handbook's example does) lets it in, with nothing to configure and no user logged in. A signature that fails is refused with its reason rather than the lock's "not logged in". Other routes and unsigned requests are left to the lock.
