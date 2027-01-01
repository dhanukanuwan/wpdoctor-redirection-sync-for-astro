---
'wpdoctor-redirection-sync-for-astro': minor
---

After a change to the rules, each frontend gets a signed `POST {frontend}/_wpdoctor/redirect-sync` telling it to pull them. Each frontend's last result is kept: the version and rule count it reports, the rules it couldn't compile, the number of rules skipped, and what went wrong if anything did, with clock skew told apart from a refused signature.
