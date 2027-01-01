---
'wpdoctor-redirection-sync-for-astro': minor
---

A notify no longer holds a PHP worker while the frontend pulls the rules. Each notify carries a new random ID; the frontend answers at once with 202 and that ID, then pulls the rules and reports the result to the new `POST /wp-json/wpdoctor/v1/redirects/report`, which takes only a request signed with the shared secret. Before, two changes within a second or so on a site with two PHP workers left both workers waiting for the frontends' requests for the rules until they timed out, and the frontends stayed behind until the retry a minute later. Until its report comes, a frontend's status is "Waiting for the report"; with none after a minute, it is notified again. Status changes are compare-and-swap writes, since reports come in their own requests. `wp wpdoctor redirects sync` waits up to 15 seconds for the reports; Sync now doesn't wait.
