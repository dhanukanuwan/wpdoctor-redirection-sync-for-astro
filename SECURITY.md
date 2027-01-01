# Security policy

## Report a vulnerability privately

Please don't report a security issue in a public issue, pull request or discussion: anyone can read
those before a fix is out.

1. Open this repository's **Security** tab and press **Report a vulnerability**, or go straight to
   [the report form](https://github.com/dhanukanuwan/wpdoctor-redirection-sync-for-astro/security/advisories/new).
2. Describe:
   - what the issue is, and what an attacker could do with it;
   - what the attacker needs first: a WordPress role, the shared secret, access to the network
     between the two sites, or nothing;
   - the steps, or a proof of concept, that show it;
   - the versions of the plugin, WordPress, PHP and Redirection, and of the Astro package if it's
     involved.

Don't include a real shared secret, or other data from a live site.

## What happens next

We reply in the report, where only you and the maintainers can read it. While we work on a fix we
keep you updated, and we agree with you when the issue is made public. Once the fixed release is
out, the advisory is published, crediting you unless you'd rather not be named.

## Supported versions

Fixes go into a new release. Until version 1.0, only the newest release gets them, so update to it.
WordPress offers the update in **Dashboard → Updates**.

## Which repository

- **This plugin**, the WordPress side: report it here.
- **The Astro packages** (`@wpdoctor/astro-redirect-sync` and its core package): report it in
  [astro-redirect-sync](https://github.com/dhanukanuwan/astro-redirect-sync/security/advisories/new).
- **Both, or you can't tell:** report it in either repository, and we handle both sides.
- **Redirection itself:** report it to Redirection's developers, not here.
