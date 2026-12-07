# Storefront integration

How an OpenCart 2.0.3.1 storefront talks to the search service. This covers the
HTTP contract, how the service reaches the VPS vector service for semantic
results, and a reference storefront snippet. OpenCart core is not modified. The
actual OpenCart module lives in a separate repository and follows this document.

Since M18 the browser runs **no model**: the storefront sends only the query
text. The cPanel service asks the VPS (`vps/`, bge-m3) for semantic neighbours
server-to-server and answers keyword-only whenever the VPS is not available.

- [Deployment shape](#deployment-shape)
- [HTTP contract](#http-contract): [`POST /search`](#post-search),
  [`GET /health`](#get-health), [`POST /reload`](#post-reload),
  [error codes](#error-codes)
- [Semantic tier: cPanel to VPS](#semantic-tier-cpanel-to-vps)
- [Storefront reference](#storefront-reference)
- [Changing the model](#changing-the-model)

---

## Deployment shape

```
~/search-service/server/            <- the repo's server/ directory (NOT web-exposed)
    config.php  data/  data_incoming/  src/  ...
~/public_html/                       <- the OpenCart storefront
    search-api/   -> symlink or copy of ~/search-service/server/public

VPS (vps/README.md)                  <- bge-m3 query model + product vectors
    POST /search-vectors             <- called by search.php only, never by browsers
```

- **Same origin as the store.** The service sends no CORS headers and does not
  answer `OPTIONS` preflights, so the storefront must call it on its own origin:
  a subfolder such as `/search-api/`, or a host that shares the store's origin.
  A different (sub)domain needs CORS support that does not exist yet.
- **Only `server/public` is web-exposed.** `config.php` (credentials, reload
  token), `data/` and `src/` stay outside the web root. The endpoint scripts
  find the app through `public/app_base.php`: `SEARCH_APP_BASE`, else the
  parent of `public/`; a symlinked `search-api/` works. Layouts and the
  `.htaccess` safety nets: [DEPLOY.md, Layout](docs/DEPLOY.md#layout).
- **Both URL forms work** (`/search-api/search` and `/search-api/search.php`):
  `public/.htaccess` routes the extensionless names to the front controller, and
  the front controller routes by file name, so a subfolder works too.
- **The VPS is private.** Only the cPanel server calls it (token + firewall,
  see `vps/README.md`, "Keeping the model private"). Browsers never see its
  address or token.
- **Nothing to self-host in the browser.** No model, WebAssembly runtime or
  font is downloaded by shoppers. A `search-client/` folder left from before
  M18 is unused and can be deleted.

The endpoint paths below are written as `/search`, `/health`, `/reload`. On a
subdirectory deploy, read them as `/search-api/search.php`, and so on.

## HTTP contract

All responses are JSON: `Content-Type: application/json; charset=utf-8`. Persian
text is returned unescaped (UTF-8), and `/` may be escaped as `\/`, which is
standard JSON. Every error body has the shape `{"error": "<code>"}`, plus extra
fields where noted.

### `POST /search`

Request headers: `Content-Type: application/json`.

```json
{
  "q": "لپ تاپ سبک",
  "customer_id": "42",
  "session_id": "5d41402abc4b2a76b9719d911017c592",
  "limit": 20
}
```

| field | type | required | behaviour |
| --- | --- | --- | --- |
| `q` | string | yes | Raw query text as the shopper typed it. It is also what the service sends to the VPS for the semantic tier. A missing, non-string or blank `q` is treated as `""` and returns no results (the VPS is not asked). |
| `customer_id` | string | no | Stored in `search_logs` only. **Must be a JSON string.** A number is silently logged as `NULL`, so send `String(id)`. Longer than 64 characters: the search is answered but its log row is dropped. |
| `session_id` | string | no | Log v2. An opaque **hash** of the OpenCart session id (`md5($this->session->getId())` is enough; never send the raw id): letters, digits, `.`, `_`, `-`, at most 64 characters, anything else is ignored. It groups one shopper's searches (searches per session, the zero-result → reformulation pairs behind the alias candidates) and flags a repeated submit (`is_duplicate`: same session, normalized query and page within `log.duplicate_seconds`, 120 s by default). |
| `source` | string | no | Where the search came from: `page` (default), `autocomplete`, `filter` or `paging`. Logged only; anything else becomes `page`. `filter` marks a sort / limit / warehouse reload of the same search: it is logged but the analytics do not count it as a new search. |
| `page` | int | no | The results page the shopper is on (1-255, default 1). Logged only: `limit` still decides how many ids come back. |
| `limit` | int | no | Maximum number of ids to return. Values below 1, or non-numeric values, are treated as 1. The default is `search.default_limit` (20). There is no server-side maximum, so the storefront should keep it at 50 or less. |
| `with_details` | bool | no | Only the JSON value `true` enables it (a string `"true"` or `1` is ignored). Adds a `products` array with display fields. Omit it and the response is exactly as below. Used by the search test page; the storefront renders from OpenCart and does not need it. |
| `debug` | `1` / `true` | no | M21, operator tooling, not for the storefront. Adds a per-result score breakdown (`debug`, below). Needs the header `X-Debug-Token` equal to the configured `SEARCH_DEBUG_TOKEN`; without a configured token, or with a wrong or missing header, the request is refused `403 debug_forbidden` and not run. The breakdown is never logged. |

Response `200`:

```json
{
  "search_uuid": "0b6a1d3e-5c52-4f7a-9d77-1c2f3a4b5c6d",
  "query": { "raw": "لپ تاپ سبک", "normalized": "لپ تاپ سبک" },
  "did_you_mean": null,
  "did_you_mean_applied": false,
  "count": 18,
  "product_ids": [43, 46, 47, 44, 45]
}
```

| field | meaning |
| --- | --- |
| `search_uuid` | A new random UUID for every request (also for an answer served from the cache). Echo it to `POST /events` with what the shopper does with the results. |
| `query.raw` | `q` echoed back. |
| `query.normalized` | `q` after Persian normalization (the canonical rules, contract 1). |
| `did_you_mean` | `null`, or a keyboard-layout fix (`ئشزذخخن` → `macbook`) or spelling fix (`macbok` → `macbook`). Only tried when the literal query has fewer than `search.suggest_min_results` (3) keyword hits, and only returned when the suggestion itself has **more** keyword hits than the literal query, so it never points to an empty result. It derives from shopper input, so render it as text, never as HTML. |
| `did_you_mean_applied` | `true` when the literal query matched nothing and the returned ids are for the suggestion: show "Showing results for …". `false` when the literal query had a few hits: the ids are for what the shopper typed, and the suggestion is only offered: show "Did you mean …?" linking to a search for it. |
| `count` | `product_ids.length`. |
| `product_ids` | Ordered OpenCart `product_id`s, best first. The service returns ids only; the storefront renders the products. |
| `cosine_scores` | Only on a hybrid response, that is when the VPS answered (see below): the cosine similarity of each returned product to the query, as computed on the VPS, aligned by index with `product_ids`, rounded to 4 decimals, `null` for a product the VPS did not return (below the floor or outside its top-K). A diagnostic for tuning (the test page shows it). Its absence means the response is keyword-only. |
| `debug` | Only with `"debug": 1` and a valid `X-Debug-Token`: `{"tier": "keyword_only" \| "hybrid", "settings": {the ranker's weights and boosts}, "results": [{"product_id", "rank", "keyword_hit": {"match_type", "score", "title_match", "field_match", "name_all"} \| null, "pinned", "blend": {"keyword": {"score", "normalized"}, "semantic": {"cosine", "normalized", "assumed"}, "blended", "boosts": {"stock", "popularity", "brand", "category", "tag"}, "score"} \| null}]}`, in the order of `product_ids`. `keyword_hit` is `null` for a semantic-only neighbour, `pinned` is `true` for an exact-SKU hit (placed above the blend), and `blend` is `null` unless the VPS answered (keyword-only order has no blend). |
| `products` | Only with `"with_details": true`: `[{"id", "title", "url", "image", "price"}]` in the same order as `product_ids`, read from the `products` table (`title` is the stored title, `url`/`image` as exported, or joined to `storefront.store_base` / `image_base` when those are set in `config.php` and the value is relative, `price` a number). An id missing from the table is skipped. |

Semantics the storefront should know:

- A `q_vector` field sent by a pre-M18 storefront is ignored; the answer is
  the same as without it.
- **Keyword-only** (no VPS configured, or the VPS is unreachable, slower than
  `vps.timeout_ms`, or answers with an error): FULLTEXT
  results, still `200`. Products whose title matches the query come first, then products
  that match in their specs (attributes and feature titles), then products
  that match only in their description. `count` can be `0`.
- A multi-word query returns only products holding **every** word (in title,
  specs and description combined): `کیبورد قرمز` is red keyboards, not all
  keyboards plus all red products. When no product holds every word, the
  products holding the most words are returned instead. Set
  `search.require_all_terms=0` to always return partial matches.
- Soft AND (M23): when fewer than `search.soft_and_min_results` (3) products hold
  every word, partial-coverage matches (half the words by default) are added
  *below* every full-coverage product, so a word nothing matches no longer empties
  the result. The response shape is unchanged (`product_ids` stay ordered).
- Joined and separated spellings of a name find the same products (`farcry` =
  `far cry`, `dualsense` = `dual sense`; M23, after the catalog is rebuilt and
  reloaded).
- Only the first `SEARCH_DESC_INDEX_CHARS` (default 800) characters of each
  description are keyword-indexed; a word that appears only deeper in the
  description does not match.
- Name forms are matched across the bundle's synonyms and the shop's aliases
  (`gta 5` also finds "Grand Theft Auto V" and "جی تی ای ۵"), and standalone
  Roman numerals `ii`-`ix` equal digits after a word (`GTA VI` = `GTA 6`; a lone `v` or `x`
  is never a number, so `query.normalized` of `GTA V` is `gta v`, and the owner alias group
  `gta 5` = `gta v` keeps the two spellings together). A query is also cut to 100 characters
  and 8 words before it is searched, HTML entities in it are decoded, and a query that
  contains SQL fragments gets an empty answer. The response shape is unchanged.
- **Hybrid** (the VPS answered): cosine neighbours below
  `search.semantic_min_score` are dropped, and so are keyword hits that match
  only in the description (not the title or specs) with a cosine below it
  (one the VPS did not return counts as below it, unless the VPS returned a
  full top-K list, in which case it is kept). Every keyword hit ranks above every
  semantic-only product (title matches, then spec matches, then description-only matches); the semantic side reorders keyword hits among
  themselves and adds relevant products below them (weighted Reciprocal Rank
  Fusion, then in-stock and popularity boosts). When the keyword hits of a
  multi-word query hold every word, neighbours only reorder them and are not
  added below. A query with no keyword hit and
  no neighbour above the floor returns `count: 0`, so either response can come
  back empty. Show a "no results" state.
- Tags, brand and category (M21) are searched like the title and specs: a
  query word found in a product's tags (the store's `oc_tag` names, often a
  franchise or alternate name), brand or category matches it, ranked just
  below a title match (tags), then brand, specs, category. In a hybrid
  response a brand, category or tag-phrase that the query names also gets a
  small ranking boost ([docs/SEARCH-BEHAVIOR.md](docs/SEARCH-BEHAVIOR.md#hybrid-ranking), [docs/PIPELINE.md](docs/PIPELINE.md#searched-fields)).
- Every request writes one row to `search_logs`: the raw and normalized query,
  `had_vector` (`1` when the VPS answered, a hybrid response), `tier`
  (`keyword_only` or `hybrid`), `result_count`, the first ten ids, the
  suggestion, `customer_id` and `latency_ms`. Logging is best-effort: a
  rejected log row never fails the search, and a `q` longer than 512
  characters is truncated in the log, not dropped.

Errors: `400 invalid_json` (the body is not valid JSON, or is a bare string or number), `403
debug_forbidden` (`debug` asked without a valid debug token), `405
method_not_allowed` (not a `POST`), `500 internal_error` (such as a database
outage). On any non-`200`, fall back to OpenCart's native search. See the
snippet below.

### `POST /events`

Result tracking (log v2). The page that received a `search_uuid` reports what the shopper did, one small call per event; the numbers feed the admin analytics page (click-through, MRR, silent failures, alias candidates). No token: the unguessable `search_uuid` is the capability, and the endpoint refuses unknown ids, unknown actions and a repeat of the same event within 5 seconds.

```json
{ "search_uuid": "0b6a1d3e-5c52-4f7a-9d77-1c2f3a4b5c6d", "product_id": 43, "position": 3, "action": "click" }
```

| field | meaning |
| --- | --- |
| `search_uuid` | from the `/search` response (required) |
| `product_id` | the product (required, at least 1; send `0` for `dym_click`) |
| `position` | 1-based place in the results (0-65535), for the mean click position and MRR |
| `action` | `click` (default) or `dym_click` (the "did you mean" link). Cart and order were dropped in M43: they are refused with `400` |

Answers `204` (recorded, or a repeat), `400` (malformed), `404` (unknown `search_uuid`), `405`. Send it with `navigator.sendBeacon(url, JSON.stringify(body))`: the body goes as `text/plain`, which a browser sends cross-origin without a preflight, and survives the page unloading. For a `fetch()` from another origin set `events.allowed_origin`. The table is `search_events` (`db/schema.sql`, `db/migrations/2026-10-24_search_logs_v2.sql`).

### `GET /logs.php` and `GET /analytics.php`

Operator tooling, not part of the storefront contract. Since M39 both pages live in the admin panel
(`admin.php?p=logs`, `admin.php?p=analytics`, login required, see [docs/ADMIN.md](docs/ADMIN.md)); the old
URLs answer `302` to the panel and the token is gone. Nothing on the storefront side uses them.

### `GET /health`

No body. Use it for uptime monitoring.

```json
{ "status": "ok", "checks": { "database": true, "product_count": 18 },
  "config": { "ok": true, "errors": [], "warnings": [] } }
```

| status | HTTP | meaning |
| --- | --- | --- |
| `ok` | 200 | Database reachable. `product_count` is the live `products` row count. **`0` means no catalog has been loaded yet**, so also alert on `product_count == 0`. |
| `degraded` | 503 | Database unreachable: `{"database": false, "product_count": null}`. |

`config` is the config doctor's verdict ([CONFIGURATION.md](docs/CONFIGURATION.md#config-doctor)): `ok` is false when a required key is missing or a value has the wrong type, and `errors` / `warnings` list **key paths and statuses only**, never values (the endpoint is unauthenticated). It does not change the status code.

`405 method_not_allowed` for any method other than `GET`, **including `HEAD`**, so
configure the uptime monitor to use `GET`.

### `POST /reload`

Operator-only. It validates the staged bundle and swaps it in atomically. See
the [deploy runbook](docs/DEPLOY.md) for the steps before it.

Query parameter `load=1` (optional): before validating, load
`data_incoming/products.load.sql` into the `products_new` staging table from
PHP (the one-command release path). The compatibility check (model, dim,
normalization version) runs first, so an incompatible bundle is rejected before
anything is loaded; the load itself must succeed completely, and the usual
consistency checks then run on the loaded table, before any swap. Without
`load=1`, the operator must have loaded the staging table already (manual
fallback). The request may run for a while on a full catalog; it keeps going if
the client disconnects.

Authentication: send the token configured in `SEARCH_RELOAD_TOKEN`, either as
a header (preferred) or as a JSON body field. The header wins when both are
sent.

```bash
curl -sS -X POST -H "X-Reload-Token: $SEARCH_RELOAD_TOKEN" \
     "https://shop.example.com/search-api/reload.php?load=1"
# or: -H 'Content-Type: application/json' -d '{"token":"..."}'
# manual fallback (staging already loaded): same URL without ?load=1
```

Success `200`:

```json
{ "ok": true, "count": 20000 }
```

After a success, the previous table is kept as `products_old` and the previous
bundle directory as `data_old`, for a one-step rollback. `data_incoming/` no
longer exists; the next upload recreates it.

Failures:

| HTTP | body | cause |
| --- | --- | --- |
| 401 | `{"error":"unauthorized"}` | Token missing or wrong. |
| 405 | `{"error":"method_not_allowed"}` | Not a `POST`. |
| 409 | `{"error":"reload_busy"}` (the internal reason is `busy`) | Another reload or rollback (this endpoint or the admin panel) is running; the lock `server/reload.lock` allows one at a time (M40). Nothing changed; retry when it is done. |
| 422 | `{"error":"invalid_bundle","reason":"…","details":{…}}` | Validation failed. **Nothing was swapped.** Reasons are listed below. |
| 500 | `{"error":"internal_error"}` | Unexpected failure (such as a database error). |
| 503 | `{"error":"reload_disabled"}` | No `SEARCH_RELOAD_TOKEN` configured, so reload is off. |

`invalid_bundle` reasons. `details` carries `expected` / `actual` values where
that helps.

| reason | fix |
| --- | --- |
| `missing_meta`, `invalid_meta` | `data_incoming/meta.json` is absent or not JSON. Re-upload the bundle. |
| `normalization_version_mismatch` | The bundle was built with different normalization rules than the deployed code (contract 3; since M42 the only compatibility key, as the cPanel bundle has no model or dimension). Rebuild with the matching code. `normalization_version` itself follows the deployed code, except in a `config.php` from before M15.1, which needs a one-time edit ([normalization version upgrades](docs/DEPLOY.md#upgrading-to-m15)). |
| `invalid_intent_map` | `data_incoming/intent_map.json` is not a JSON object of `{"category": [..], "tags": [..]}` entries (`details.file` names it). Fix `pipeline/intent_map.json` (see [intent map](docs/SEARCH-BEHAVIOR.md#intent-map)) and rebuild. |
| `invalid_categories` | `data_incoming/categories.json` (M50) is not a JSON list of `{"id": int, "name": string, "products": int}` with unique positive ids (`details.file` names it). Rebuild the bundle; a bundle without the file is accepted. |
| `invalid_token_df`, `invalid_entities` | M44: `data_incoming/token_df.json` / `entities.json` is present but not valid (not JSON, a version other than the one `meta.json` names / the code expects, or, for `token_df.json`, an `n` that differs from `meta.count`). Both files are optional (a bundle built before M44 has neither), a present one must be valid: rebuild the bundle. |
| `invalid_synonyms` | `data_incoming/synonyms.json` is not a JSON list of lists of strings (`details.file` names it). Fix `pipeline/aliases.json` (see [aliases](docs/SEARCH-BEHAVIOR.md#aliases)) and rebuild. |
| `missing_index`, `missing_vectors` | Only for a bundle of the old shape (before M42) that ships one of `vectors.idx` / `vectors.bin` but not the other. A bundle without both files is the current shape and needs neither. |
| `missing_staging_table` | `products_new` does not exist. Call with `?load=1`, or load `products.load.sql` into the database first. |
| `missing_load_sql` | `?load=1` was sent but `data_incoming/products.load.sql` is absent. Re-extract `release.zip` (or upload the file). |
| `staging_load_failed` | A statement of `products.load.sql` failed (`details.statement` is its number, `details.error` the database error), or the file ends mid-statement (truncated upload). The staging table may be partial; it is never swapped in. Re-extract the release, or on hosts with tight limits use the manual fallback load. |
| `unexpected_statement` | `products.load.sql` contains a statement that is not one `build.py` writes for `products_new` (`details.start` shows its beginning). Nothing after it ran. Rebuild the release; never hand-edit the file. |
| `count_mismatch` | `meta.count` and the `products_new` rows disagree (for a bundle of the old shape, also the `vectors.idx` lines). Usually an incomplete SQL load: recreate `products_new` and reload the SQL. |
| `vectors_size_mismatch`, `checksum_mismatch` | Only for a bundle of the old shape (before M42): `vectors.bin` is truncated or corrupted (such as an interrupted upload or FTP ASCII mode). Rebuild without it, or re-upload it in binary mode. |
| `directory_swap_failed` | Renaming `data_incoming` to `data` failed (permissions). The table swap was rolled back, so the service is unchanged. |
| `busy` | Not an `invalid_bundle`: another reload or rollback holds `server/reload.lock`. `POST /reload` answers it as `409` `reload_busy` (above); the admin panel shows it as "in progress". Nothing changed. |
| `lock_unavailable` | `server/reload.lock` cannot be created (the app folder is not writable by the web user): `POST /reload` answers `500` `internal_error`; the panel says so. Nothing ran. |
| `nothing_to_roll_back` | Panel only (its "previous version" button): `products_old` or `data_old` is missing, so there is no previous version. Never returned by `POST /reload`. |

### Error codes

| code | HTTP | endpoints |
| --- | --- | --- |
| `invalid_json` | 400 | `/search` |
| `debug_forbidden` | 403 | `/search` with `"debug"` |
| `unauthorized` | 401 | `/reload` |
| `not_found` | 404 | front controller, unknown path |
| `method_not_allowed` | 405 | all |
| `invalid_bundle` | 422 | `/reload` |
| `internal_error` | 500 | `/search`, `/reload` |
| `app_base_not_found` | 500 | every endpoint: `bootstrap.php` is not in the app base (the parent of `public/`, or `SEARCH_APP_BASE`); a deploy-layout error, see [DEPLOY.md](docs/DEPLOY.md#layout) |
| `reload_disabled` | 503 | `/reload` |
| `reload_busy` | 409 | `/reload` (another reload or rollback is running; retry later) |

`/health` reports failure through `status: "degraded"` with HTTP 503, not
through an `error` code.

---

## Semantic tier: cPanel to VPS

`search.php` calls the VPS vector service (`vps/README.md`) server-to-server
with PHP's curl, once per search, after the keyword search:

```
POST {SEARCH_VPS_URL}/search-vectors
Authorization: Bearer {SEARCH_VPS_TOKEN}
Content-Type: application/json

{"q": "<raw query>", "limit": search.semantic_top_k, "min_score": search.semantic_min_score}
-> 200 {"results": [{"product_id": 2002, "score": 0.71}, ...], "model": "BAAI/bge-m3", "took_ms": 31.4}
```

| setting (`config.php` key; the URL and token also read the environment) | default | meaning |
| --- | --- | --- |
| `SEARCH_VPS_URL` | empty | Base URL of the VPS service (`https://vsearch.example.com`, the URL `vps/setup.sh --domain` prints). Empty = keyword-only search, nothing is called. |
| `SEARCH_VPS_TOKEN` | empty | The VPS's `VPS_TOKEN`. A secret: keep it in the environment or `config.php` (install.php asks for it). |
| `vps.timeout_ms` | `600` | Budget for the whole call, connect included. A slower VPS means a keyword-only answer for that search. |
| `search.semantic_min_score` | `0.4` | The cosine floor, sent as `min_score` and re-applied on cPanel. See below. |
| `search.semantic_top_k` | `100` | How many neighbours are asked for. |

- **Fallback.** Unreachable, timed out, any non-`200` (`401` wrong token,
  `503` no vectors loaded, …) or a malformed body: the search is answered
  keyword-only with `200` and never fails because of the VPS. Each such
  search writes one line to the PHP error log,
  `search: semantic tier unavailable (<reason>); served keyword-only results`
  (`<reason>` is `timeout`, `unreachable: …`, `http_<status>` or
  `malformed_response`), and its `search_logs` row has `had_vector = 0`.
- **Latency.** Keyword search plus the VPS round trip; a dead VPS costs at
  most `vps.timeout_ms`. Keep the timeout well inside the 800 ms
  target plus network time on the real hosts (measure there).
- **The floor.** bge-m3 cosines sit far lower than e5's: the old 0.82 would
  drop nearly every bge-m3 neighbour. 0.4 is a starting point and **needs
  tuning on the real catalog** (eval harness, search logs). No floor separates
  short queries well (on the fixture, right one-word hits scored 0.42–0.49 and
  wrong ones up to 0.43): one-word precision comes from the keyword tier (all
  terms, aliases, synonyms) blended with it (M20: weighted keyword + cosine relevance with its own floor, see [docs/SEARCH-BEHAVIOR.md](docs/SEARCH-BEHAVIOR.md#hybrid-ranking)), and the floor mainly keeps far
  neighbours out.
- The VPS's own `VPS_SEMANTIC_MIN_SCORE` applies only to callers that send no
  `min_score`; cPanel always sends its floor.
- The product ids the VPS returns are checked against the live `products`
  table; ids it does not hold (vectors newer than the catalog) are dropped.

---

## Storefront reference

What the storefront does per search:

1. On submit, send `{q, customer_id}` (and optionally `limit`). The browser
   runs no model: the service adds semantic results itself when its VPS is
   available.
2. Render `product_ids` in order. When `did_you_mean` is present, show
   "Showing results for …" if `did_you_mean_applied`, otherwise "Did you
   mean …?".
3. If the search service itself fails (network error or non-`200`), redirect
   to OpenCart's native search, so the store's search box never breaks.

| situation | what is sent | result |
| --- | --- | --- |
| VPS configured and answering within `vps.timeout_ms` | `q` | hybrid |
| No VPS configured, or VPS down, slow, or erroring | `q` | keyword-only (still `200`) |
| Search service down or non-`200` | redirect | OpenCart native search |

**Result tracking (optional, log v2).** Keep the `search_uuid` of the answer the page was rendered from and report to `/events`:

1. *Session.* Send `session_id` with the search (a hash of the OpenCart session id).
2. *Click.* Give every product link on the results page `data-search-pid` and `data-search-pos` and add one listener (no framework):

   ```js
   document.addEventListener('click', function (e) {
     var a = e.target.closest('a[data-search-pid]');
     if (a) {
       navigator.sendBeacon(EVENTS_URL, JSON.stringify({
         search_uuid: SEARCH_UUID, product_id: +a.dataset.searchPid,
         position: +a.dataset.searchPos, action: 'click'
       }));
     }
   }, true);
   ```

   The "did you mean" link sends `{search_uuid, product_id: 0, position: 0, action: 'dym_click'}` the same way.

The snippet expects a form with a text input and two output elements. The
OpenCart module prints the logged-in customer id (or nothing) into
`data-customer-id`, and wires this into its own template or header search. The
product links use OpenCart's standard `product/product` route.

<!-- The block below is exercised by an end-to-end browser test; keep it runnable. -->
```html
<form id="search-form" data-customer-id="">
  <input id="search-input" type="search" name="search" autocomplete="off">
  <button type="submit">Search</button>
</form>
<p id="search-suggestion" hidden></p>
<ol id="search-results"></ol>

<script type="module">
  const SEARCH_URL = '/search-api/search.php';
  const LIMIT = 20;
  const MAX_QUERY_CHARS = 200;

  async function searchProducts(q, customerId) {
    // Only the query: the service adds semantic results server-side (VPS).
    const body = { q, limit: LIMIT };
    if (customerId) {
      body.customer_id = String(customerId);
    }
    const res = await fetch(SEARCH_URL, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify(body),
    });
    if (!res.ok) {
      throw new Error(`search service returned HTTP ${res.status}`);
    }
    return res.json();
  }

  function render(result) {
    const suggestion = document.getElementById('search-suggestion');
    suggestion.hidden = !result.did_you_mean;
    const label = result.did_you_mean_applied ? 'Showing results for' : 'Did you mean';
    suggestion.textContent = result.did_you_mean ? `${label}: ${result.did_you_mean}` : '';

    const list = document.getElementById('search-results');
    list.replaceChildren(...result.product_ids.map((id) => {
      const link = document.createElement('a');
      link.href = `index.php?route=product/product&product_id=${encodeURIComponent(id)}`;
      link.textContent = `Product ${id}`;  // the OpenCart module renders real product cards here
      const item = document.createElement('li');
      item.append(link);
      return item;
    }));
  }

  const form = document.getElementById('search-form');
  const input = document.getElementById('search-input');
  form.addEventListener('submit', async (event) => {
    event.preventDefault();
    const q = input.value.trim().slice(0, MAX_QUERY_CHARS);
    if (!q) {
      return;
    }
    try {
      render(await searchProducts(q, form.dataset.customerId));
    } catch (err) {
      console.warn('search: service unavailable, falling back to OpenCart search', err);
      location.href = `index.php?route=product/search&search=${encodeURIComponent(q)}`;
    }
  });
</script>
```

Notes:

- No model, runtime or font is loaded in the browser, and nothing is
  requested from any third-party host: the only request is the `POST` to
  `search.php` on the store's own domain.
- A storefront still built for M4–M17 (sending `q_vector`) keeps working:
  the field is ignored. Replace its snippet with this one **before** deleting
  the `search-client/` folder: the old snippet imports `embedder.js` from
  there, and without it the whole script (and the search box) stops.

---

## Changing the model

The semantic model lives on the VPS. Contract 2 (`CLAUDE.md`) is now between
`pipeline/embed.py` (product vectors, `SEARCH_VPS_MODEL*` / `SEARCH_VPS_POOLING`
/ prefixes in `pipeline/config.py`) and the VPS query embedder (`VPS_MODEL*`
/ `VPS_POOLING` / `VPS_QUERY_PREFIX` in `/etc/search-vectors.env`); the VPS's
`/reload` rejects vectors whose `meta.json` disagrees. Follow
`vps/README.md` ("Model parity", "Updating the product vectors"), then re-tune
`search.semantic_min_score` for the new model's score range. Nothing changes
on cPanel or in the storefront.

cPanel has no model setting since M42 (the former `model.name` / `dim` only
described the bundle's `meta.json` for `/reload`, and `/search` never read the
bundle's vectors).
