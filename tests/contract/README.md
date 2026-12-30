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
what the plugin's rules endpoint must produce from the same Redirection data. The sets are in the
corpus's order, and so are the rules in each set.

| Field            | Type    | Meaning                                                                    |
| ---------------- | ------- | -------------------------------------------------------------------------- |
| `id`             | integer | Redirection's rule ID                                                      |
| `source`         | string  | The source as stored (Redirection's `url` column)                          |
| `key`            | string  | Redirection's lookup key (its `match_url` column); `regex` for regex rules |
| `target`         | string  | Where the rule redirects to, before any regex replacement                  |
| `status`         | integer | The HTTP status                                                            |
| `regex`          | boolean | The source is a regular expression                                         |
| `ignoreCase`     | boolean | Match without regard to case                                               |
| `ignoreTrailing` | boolean | Ignore a trailing slash                                                    |
| `query`          | string  | `exact`, `exactorder`, `ignore` or `pass`                                  |

Every field is required, and no other field is allowed: a field that comes or goes changes the
contract.

## Who checks what

- `pnpm contract:check` (part of `pnpm check`): `corpus.json` is what `parity/corpus.mjs` builds,
  and `rules.json` has the same sets and rule IDs, with valid fields.
- `pnpm parity`, on the built-in corpus and the pinned Redirection release (both code trees):
  `rules.json` is exactly what Redirection resolved in that run.
- The plugin repository: its copy equals this folder on `main`, and its tests hold the plugin to
  the copy.

## Changing it

1. In the packages repository: change the corpus (or move the Redirection pin), then
   `pnpm wp-env start && pnpm parity --update-contract`. Open the pull request and merge it.
2. In the plugin repository: `pnpm contract:sync`, then make the plugin pass against the new copy,
   in a pull request of its own.

Between the two merges the plugin repository's contract check fails. That is the signal to do
step 2.
