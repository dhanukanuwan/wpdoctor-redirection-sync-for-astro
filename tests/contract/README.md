# Contract

Test data that the Astro packages and the WordPress plugin must agree on. It lives in the
packages repository,
[astro-headless-bridge](https://github.com/dhanukanuwan/astro-headless-bridge), in `contract/`.
The plugin repository,
[wpdoctor-astro-headless-bridge](https://github.com/dhanukanuwan/wpdoctor-astro-headless-bridge),
keeps a copy in `tests/contract/`, and its CI fails when the copy differs from the packages
repository's `main`. Don't edit the copy: change the data here, then refresh the copy.

All data is synthetic: invented paths and the reserved example domains.

## Files

### `corpus.json`

The parity corpus, as `parity/corpus.mjs` builds it: rule sets as they are stored in Redirection,
each with its flags resolved, and the request URLs the parity harness tries on every set.

```json
{
  "id": 6,
  "source": "/",
  "target": "/home/",
  "code": 301,
  "flags": { "flag_regex": false, "flag_case": false, "flag_trailing": true, "flag_query": "exactorder" }
}
```

### `rules.json`

The rules Redirection itself resolves from each set in `corpus.json`, on the release named in
`redirection` (the one `.wp-env.json` pins). They are what the parity run hands the matcher, and
what the plugin's rules endpoint must produce from the same Redirection data, less the rules it
skips (see `payload.json`): in this corpus, the 16 with an empty target that aren't regexes,
which Redirection never redirects with. The sets are in the corpus's order, and so are the rules
in each set.

| Field            | Type    | Meaning                                                                    |
| ---------------- | ------- | -------------------------------------------------------------------------- |
| `id`             | integer | Redirection's rule ID                                                      |
| `source`         | string  | The source as stored (Redirection's `url` column)                          |
| `key`            | string  | Redirection's lookup key (its `match_url` column); `regex` for regex rules |
| `target`         | string  | Where the rule redirects to, before any regex replacement                  |
| `status`         | integer | The HTTP status, 300–399                                                   |
| `regex`          | boolean | The source is a regular expression                                         |
| `ignoreCase`     | boolean | Match without regard to case                                               |
| `ignoreTrailing` | boolean | Ignore a trailing slash                                                    |
| `query`          | string  | `exact`, `exactorder`, `ignore` or `pass`                                  |

Every field is required, and no other field is allowed: a field that comes or goes changes the
contract.

### `signing.json`

Test vectors for the request signature, which both directions use: the plugin's notify to the
frontend, and the frontend's read of the rules endpoint. Built by `parity/lib/signing.mjs`.

A signed request carries two headers:

- `X-WPDoctor-Timestamp`: the time it was signed, in Unix seconds (decimal digits only).
- `X-WPDoctor-Signature`: `sha256=` and the lowercase hex HMAC-SHA256, keyed with the shared
  secret (as UTF-8), over `timestamp + "." + METHOD + "." + path + "." + body`:
  - `timestamp` is the header's value as sent.
  - `METHOD` is the HTTP method in uppercase.
  - `path` is the request target as sent, not decoded: the path, with the query string if there
    is one. A WordPress in a subfolder signs the subfolder too.
  - `body` is the raw request body, empty for a `GET`.

The receiver checks, in this order, and gives the first result that applies:

| Result          | When                                                                                                               |
| --------------- | ------------------------------------------------------------------------------------------------------------------ |
| `malformed`     | A header is missing, the timestamp isn't 1–15 digits, or the signature isn't `sha256=` and 64 lowercase hex digits |
| `bad-signature` | The signature isn't the one the secret gives (compared in constant time)                                           |
| `expired`       | The timestamp is more than 300 seconds before the receiver's clock                                                 |
| `future`        | The timestamp is more than 300 seconds after the receiver's clock                                                  |
| `valid`         | None of the above                                                                                                  |

The signature is checked before the time, so `expired` and `future` always mean the secret is
right and only the clocks disagree: the plugin reports them as clock skew, not as a bad signature.

`sign` lists requests with the `message` that is signed and the `signature` header they get.
`verify` lists requests as the receiver sees them, at the receiver's time `now`, with the `result`
it must give; a missing header is `null`.

### `payload.json`

What the plugin's rules endpoint answers, as an example: `redirection` holds a few of
Redirection's rows (`items`, as its `{prefix}redirection_items` table stores them) and its
`redirection_options` (`options`), and `payload` is the answer the plugin must give for exactly
those, generated at `2027-01-01T00:00:00Z`. Built by `parity/lib/payload.mjs`.

**The endpoint:** `GET /wp-json/wpdoctor/v1/redirects` (or `/?rest_route=/wpdoctor/v1/redirects`
on a site without pretty permalinks), signed as `signing.json` describes, with an empty body.
An Application Password for a user who can manage options also works.

| Status | Error code                   | When                                                                             |
| ------ | ---------------------------- | -------------------------------------------------------------------------------- |
| 200    |                              | The payload, with `ETag: "<version>"` and `Cache-Control: no-store`              |
| 304    |                              | `If-None-Match` holds the current ETag, also as a weak `W/` tag, or `*`: no body |
| 401    | `wpdoctor_signature_invalid` | The signature failed: `data.signature` is the result, as in `signing.json`       |
| 401    | `wpdoctor_no_secret`         | Signed, but the site has no usable secret to check it with                       |
| 401    | `rest_forbidden`             | Neither a signature nor credentials                                              |
| 403    | `rest_forbidden`             | Logged in, but the user can't manage options                                     |
| 503    | `wpdoctor_rules_unavailable` | Redirection's table couldn't be read: keep the rules you have                    |

Errors are WordPress's REST errors, `{ "code", "message", "data": { "status" } }`. While
Redirection is inactive, or its table is missing, the answer is 200 with no rules: the WordPress
site applies none either.

**The payload:**

| Field              | Type    | Meaning                                                                                 |
| ------------------ | ------- | --------------------------------------------------------------------------------------- |
| `schema`           | integer | `1`. A client refuses any other value.                                                  |
| `version`          | string  | SHA-256, in lowercase hex, of the JSON of `rules` as `JSON.stringify` writes it         |
| `generatedAt`      | string  | When the payload was built, in UTC to the second (`2027-01-01T00:00:00Z`)               |
| `rules`            | array   | The rules, with the fields of `rules.json`, in Redirection's order: position, then ID   |
| `skipped.total`    | integer | Enabled rules left out                                                                  |
| `skipped.byReason` | object  | Each reason with its count, all four always present, in this order: see the table below |

A rule left out counts under the first reason that applies:

| Reason         | The rule                                                                                        |
| -------------- | ----------------------------------------------------------------------------------------------- |
| `condition`    | Matches on more than the URL (login state, referrer, cookie, …), which only WordPress can check |
| `action`       | Doesn't redirect to a URL: an error, a pass-through, a random post, or nothing                  |
| `code`         | Has a status outside 300–399, which WordPress refuses to redirect with                          |
| `empty-target` | Has no target and isn't a regex, so Redirection never redirects with it                         |

A regex rule with an empty target is kept: its replacement keeps what the pattern didn't match,
so `^/amp` takes `/amp/news` to `/news`. Disabled rules aren't read at all, so they are neither
served nor counted.

## Who checks what

- `pnpm contract:check` (part of `pnpm check`): `corpus.json` is what `parity/corpus.mjs` builds,
  `rules.json` has the same sets and rule IDs, with valid fields, and `signing.json` is what
  `parity/lib/signing.mjs` builds. Its tests pin each vector's result, and two signatures are
  checked against `openssl`. `payload.json` is what `parity/lib/payload.mjs` builds, its payload
  has a valid shape and the version of its rules, and every enabled row is served or skipped.
- `pnpm parity`, on the built-in corpus and the pinned Redirection release (both code trees):
  `rules.json` is exactly what Redirection resolved in that run.
- The plugin repository: its copy equals this folder on `main`, and its tests hold the plugin to
  the copy.

## Changing it

1. In the packages repository: change the corpus (or move the Redirection pin), then
   `pnpm wp-env start && pnpm parity --update-contract`; or change `parity/lib/signing.mjs` or
   `parity/lib/payload.mjs`, then `pnpm contract:update`. Open the pull request and merge it.
2. In the plugin repository: `pnpm contract:sync`, then make the plugin pass against the new copy,
   in a pull request of its own.

Between the two merges the plugin repository's contract check fails. That is the signal to do
step 2.
