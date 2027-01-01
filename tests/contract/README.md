# Contract

Test data that the Astro packages and the WordPress plugin must agree on. It lives in the
packages repository,
[astro-redirect-sync](https://github.com/dhanukanuwan/astro-redirect-sync), in `contract/`.
The plugin repository,
[wpdoctor-redirection-sync-for-astro](https://github.com/dhanukanuwan/wpdoctor-redirection-sync-for-astro),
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
frontend, and the frontend's read of the rules endpoint and its report. Built by
`parity/lib/signing.mjs`.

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
served nor counted. A regex that PCRE accepts and JavaScript can't compile, such as rule 13's
possessive `.*+`, is served like any other rule: the frontend reports it (see `notify.json`).

### `notify.json`

How the plugin tells a frontend that the rules changed, what the frontend answers, and how the
frontend then reports the sync to WordPress, as an example. Built by `parity/lib/notify.mjs`.
`syncPath` is the rule for the path the notify is sent to, with examples; `requests` are the
notify for two frontend URLs, and for one with a sync path of its own, with the ID `id`, signed
with `secret` at `now`; `answers` are every kind of answer, each with its `name` and `when` it is
given. `report` holds the report: its `route`, how long WordPress `wait`s for it, example
`requests` to the WordPress site at `wordpress`, and WordPress's `answers`. The reports of a sync
that worked are those for the payload in `payload.json`.

The frontend answers the notify at once, and only then pulls the rules and stores them. WordPress's
PHP worker doesn't wait while the frontend asks WordPress for the rules, which takes another
worker: on a site with few workers, two changes in a row would otherwise leave each waiting for
the other until the requests time out.

**The request:** for each frontend URL, at most once per WordPress request that changed the rules,
and again on each retry, each time with a new ID.

```http
POST {frontend}{syncPath}
Content-Type: application/json
X-WPDoctor-Timestamp: 1798761600
X-WPDoctor-Signature: sha256=…

{"event":"redirects.changed","id":"5f0c2a9e4b7d4c1e8a3f6b2d9e0c7a14"}
```

It is signed as `signing.json` describes, over the frontend URL's own path followed by the sync
path: a frontend at `https://example.com/shop` is sent, and signs, `/shop/_wpdoctor/redirect-sync`.
The body is exactly these two fields, in this order: `event` is always `redirects.changed`, and
`id` is 32 lowercase hex digits, random.

**The sync path** is `/_wpdoctor/redirect-sync` (`syncPath.default`) unless the site sets another,
and then it must be the same on both sides: the plugin's **Sync path** setting and the
integration's `syncPath` option. Both accept exactly the paths that are:

- `/` followed by one or more segments separated by `/`, with no trailing `/`;
- each segment made of `A`–`Z`, `a`–`z`, `0`–`9`, `.`, `_`, `~` and `-`, and neither `.` nor `..`;
- at most 200 characters (`syncPath.max`).

So a sync path is the same encoded and decoded, has no query string or fragment, and can't be a
route parameter. It is compared as given: nothing is trimmed and case matters. `syncPath.valid`
and `syncPath.invalid` are examples, each with `why`; both sides test their check against them.
Since the sync path follows the frontend URL's own path, it is relative to the site's `base`.

**The answers:** JSON, at once. The frontend checks, in this order: its secret, the signature, the
body, and that it has a usable WordPress address. Only those checks come before the answer.

| Status | Body                                         | When                                                                         |
| ------ | -------------------------------------------- | ---------------------------------------------------------------------------- |
| 202    | `{ id }`                                     | Accepted: the notify's ID. The frontend syncs after the answer, then reports |
| 400    | `{ error: "request", message }`              | The signature is valid, but the body isn't a notify                          |
| 401    | `{ error: "signature", signature, message }` | The signature failed: `signature` is the result, as in `signing.json`        |
| 503    | `{ error: "no-secret", message }`            | The frontend has no secret to check the signature with                       |
| 502    | `{ error: "wordpress", message }`            | The frontend has no usable WordPress address to pull from and report to      |

Every field listed for an answer is required, and no other field is allowed. Because the
signature is checked before the time, a 401 with `expired` or `future` means the secret is right
and only the clocks disagree: the plugin shows it as clock skew. Any other status, or a body that
isn't one of these, is an error the plugin reports with its HTTP status.

**The report:** after a 202, the frontend pulls the rules from the rules endpoint (the
`payload.json` endpoint), stores them, and tells WordPress how it went:

```http
POST {WordPress REST root}wpdoctor/v1/redirects/report
Content-Type: application/json
X-WPDoctor-Timestamp: 1798761600
X-WPDoctor-Signature: sha256=…

{"id":"5f0c2a9e4b7d4c1e8a3f6b2d9e0c7a14","version":"…","count":8,"changed":true,"uncompilable":[13],"trailingSlash":{"setting":"always","unreachable":[2]}}
```

The REST root is the one the frontend reads the rules from: `{WordPress}/wp-json/`, or
`/?rest_route=/` on a site without pretty permalinks. It is signed as `signing.json` describes,
over that path (with the query string, if any). The body is the notify's `id`, then either the
result of the sync or its failure:

| Body                                                           | When                            |
| -------------------------------------------------------------- | ------------------------------- |
| `{ id, version, count, changed, uncompilable, trailingSlash }` | The rules are pulled and stored |
| `{ id, error: "wordpress", message }`                          | Pulling the rules failed        |
| `{ id, error: "storage", message }`                            | Storing the rules failed        |

| Field                       | Type             | Meaning                                                                                     |
| --------------------------- | ---------------- | ------------------------------------------------------------------------------------------- |
| `id`                        | string           | The ID of the notify the sync answers                                                       |
| `version`                   | string           | The version of the payload the frontend now holds                                           |
| `count`                     | integer          | The number of rules in it                                                                   |
| `changed`                   | boolean          | Whether the frontend held another version before                                            |
| `uncompilable`              | array of integer | IDs of regex rules JavaScript can't compile, ascending: they never match on the frontend    |
| `trailingSlash`             | object           | `{ setting, unreachable }`, below                                                           |
| `trailingSlash.setting`     | string           | The frontend's `trailingSlash` setting: `always`, `never` or `ignore`                       |
| `trailingSlash.unreachable` | array of integer | IDs of rules that never fire on the frontend because of that setting, ascending (see below) |
| `error`                     | string           | `wordpress` or `storage`                                                                    |
| `message`                   | string           | What went wrong, for people: the plugin shows it on its status panel                        |

Every field listed for a report is required, and no other field is allowed. WordPress answers with
its REST errors, `{ "code", "message", "data": { "status" } }`, or with `{ "recorded": true }`:

| Status | Error code                   | When                                                                          |
| ------ | ---------------------------- | ----------------------------------------------------------------------------- |
| 200    |                              | Recorded: the report is for the last notify sent to a frontend                |
| 200    |                              | That report was recorded already: nothing changes                             |
| 409    | `wpdoctor_report_stale`      | The ID isn't the last notify sent to any frontend: a newer notify replaced it |
| 400    | `wpdoctor_report_invalid`    | The body isn't a report                                                       |
| 401    | `wpdoctor_signature_invalid` | The signature failed: `data.signature` is the result, as in `signing.json`    |
| 401    | `wpdoctor_no_secret`         | WordPress has no usable secret to check it with                               |
| 401    | `rest_forbidden`             | No signature. Only a signature is accepted: no user, whatever they can do     |

The frontend drops a report WordPress refuses as stale: WordPress waits for the newer notify's. It
logs any other report that fails. Until a report comes, WordPress shows the frontend as waiting
for it; with none after `wait` (60) seconds, it notifies the frontend again, as after a failure.

**Unreachable rules.** Astro redirects a path its `trailingSlash` setting spells otherwise before
any middleware runs: with `always` it adds the slash (unless the last segment has a file
extension), with `never` it takes it away, and with any setting it collapses two or more at the
end. It leaves `/` alone, and paths that start with `/_`, `/@`, `/.` or `//`. A rule that matches
only paths Astro redirects that way sees the path Astro redirected to instead, and doesn't match
it, though the same rule works in WordPress: with `always`, a rule for `/old-page` whose "Ignore
trailing slashes" is off. For a regex rule the frontend reports only what it can be sure of from
the pattern, such as `^/old-page$`. The plugin lists these rules on its status panel, with how to
fix them. The example's reports are for a frontend with `trailingSlash: 'always'`, on which rule 2
of `payload.json` (`/Blog/Post`) is unreachable.

## Who checks what

- `pnpm contract:check` (part of `pnpm check`): `corpus.json` is what `parity/corpus.mjs` builds,
  `rules.json` has the same sets and rule IDs, with valid fields, and `signing.json` is what
  `parity/lib/signing.mjs` builds. Its tests pin each vector's result, and two signatures are
  checked against `openssl`. `payload.json` is what `parity/lib/payload.mjs` builds, its payload
  has a valid shape and the version of its rules, and every enabled row is served or skipped.
  `notify.json` is what `parity/lib/notify.mjs` builds, its sync path examples are what they say,
  its requests and reports are signed right, it has every answer and report, each valid, and its
  reports of a sync that worked are those for `payload.json`. Its tests check
  `uncompilable` against the matcher, `trailingSlash.unreachable` against the frontend's check,
  and a signature against `openssl`.
- `pnpm parity`, on the built-in corpus and the pinned Redirection release (both code trees):
  `rules.json` is exactly what Redirection resolved in that run.
- The plugin repository: its copy equals this folder on `main`, and its tests hold the plugin to
  the copy.

## Changing it

1. In the packages repository: change the corpus (or move the Redirection pin), then
   `pnpm wp-env start && pnpm parity --update-contract`; or change `parity/lib/signing.mjs`,
   `parity/lib/payload.mjs` or `parity/lib/notify.mjs`, then `pnpm contract:update`. Open the pull request and merge it.
2. In the plugin repository: `pnpm contract:sync`, then make the plugin pass against the new copy,
   in a pull request of its own.

Between the two merges the plugin repository's contract check fails. That is the signal to do
step 2.
