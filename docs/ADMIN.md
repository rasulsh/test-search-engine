# Admin panel

One Persian, right-to-left panel on the cPanel service, `https://<site>/<service>/admin.php`, replacing the
token-protected browser pages. It is plain PHP in `server/public/admin.php` plus a few small classes in
`server/src/`; no framework, no Composer runtime package, no request to any other host.

Built in milestones (M39 to M42). **M39**: login, shell, status page, audit log, and the analytics and logs pages behind
the login. **M40**: the operations page (reload, rollback, cache flush, VPS reload), the effective-configuration table
and the config upgrade safety net. The alias manager and the synonyms viewer follow in M41.

## Setup

1. Apply `db/migrations/2026-10-25_admin_audit.sql` (idempotent; `db/schema.sql` has it for new installs;
   `2026-10-25_admin_audit.down.sql` rolls it back).
2. `php server/tools/admin-password.php` prompts for a password (at least 12 characters, typing hidden) and prints a
   `password_hash()` value. Put it in `config.php`:

   ```php
   'admin' => ['username' => 'owner', 'password_hash' => '$2y$10$...'],  // single quotes: the hash has `$`
   ```

   A plaintext password is never accepted. Without `username` and `password_hash` the panel answers **503**.
3. `php server/tools/config-check.php` reports the admin config: a missing config is a WARN, a half-set one or a
   `password_hash` that is not a hash is an ERROR (key paths only, never values). The same report is on the status
   page and in `/health`.

All keys (`allowed_ips`, timeouts, throttling, retention, proxy settings) are in
[CONFIGURATION.md](CONFIGURATION.md#admin-panel-section-m39).

## Security model

| Rule | How |
| --- | --- |
| HTTPS only | A plain-HTTP request is refused with 403 before any form or cookie. TLS ended at a proxy: set `admin.trust_forwarded_proto` so `X-Forwarded-Proto: https` counts. |
| Address list | `admin.allowed_ips` (IPs, IPv4 / IPv6 CIDR). Others get 403 and never see the form. The address is the one described under [Client address](#client-address). |
| Own session | Name `search_admin`; cookie `Secure`, `HttpOnly`, `SameSite=Strict`, scoped to the folder the panel is served from; strict mode; the id is regenerated on login. |
| Lifetimes | Idle timeout (30 min) and absolute lifetime (8 h). The analytics page's background `?format=json` polls do **not** refresh the idle clock, so an unattended dashboard still logs out. |
| Login check | `hash_equals` for the username and `password_verify` for the password, both always evaluated, one generic error message. |
| Throttling | At most 5 failed logins per address and 50 globally per 15 minutes (counted from `admin_audit`; the right password is refused while throttled, with 429). |
| CSRF | A per-session token on the login form and on every POST (`csrf` field or `X-CSRF-Token`). Logout is POST only. |
| Headers | `Cache-Control: no-store`, `X-Robots-Tag: noindex`, `X-Frame-Options: DENY`, `Referrer-Policy: no-referrer`, a CSP with a per-response nonce (`default-src 'none'`, self-hosted fonts, `connect-src 'self'`), no third-party request. |
| Audit | `admin_audit` (time, address, action, short detail) for login success and failure, throttled attempts, logout and `POST /reload`; M40 and M41 add every write action. The attempted password is never stored. Rows older than `admin.audit_retention_days` (180) are deleted on write (`DELETE ... LIMIT`). |

If `admin_audit` does not exist the panel answers 503 with the migration hint, rather than letting anyone in
unthrottled.

### Client address

Everything that depends on who is calling (the login throttle, `allowed_ips`, the audit log) uses **`REMOTE_ADDR`
only**. `X-Forwarded-For` is a request header any visitor can set, so it is **not** trusted by default: rotating it
cannot reset a throttle counter or satisfy `allowed_ips` (both covered by tests).

If the panel is served through a reverse proxy or CDN, `REMOTE_ADDR` is the proxy's address and all visitors would share
one throttle counter. Then list the proxy in the optional **`admin.trusted_proxies`** (comma separated IPs and
IPv4 / IPv6 CIDR ranges). Only when `REMOTE_ADDR` is in that list is `X-Forwarded-For` read, **from the right**,
skipping entries that are themselves trusted proxies; the first other address is the client. A malformed entry or an
empty header falls back to `REMOTE_ADDR`. Do not list a proxy that does not overwrite or append to the header. On
plain cPanel hosting (no proxy in front), leave it empty.

## Pages (M39)

| `?p=` | What it is |
| --- | --- |
| `status` | Read-only: database and product count, the live bundle's `meta.json` (built at, normalization version, counts), alias and synonym group counts, VPS `/health`, Redis ping and the number of keys under `redis.prefix`, the config doctor result, last reload time. The VPS and Redis probes time out at `admin.probe_timeout_ms` (1 s) and show "unreachable". |
| `ops` | The operations page (M40), below. |
| `settings` | The settings page (M46), below: view and change the server configuration. |
| `aliases` | The alias manager (M41), below. |
| `categories` | Category priority (M50, "اولویت دسته‌ها"), [below](#category-priority-page-m50). |
| `intents` | The intent map (M51, "نیت جستجو"), [below](#intent-page-m51). |
| `synonyms` | Read-only `synonyms.json`; "which groups hold term X" across alias and synonym groups with the merged result; "copy to aliases". Hand edits of `synonyms.json` are lost on the next build; to drop a bad generated group, put a term of it in `search.synonym_blocklist` in `config.php` (owner aliases are never filtered). |
| `tester` | A search without a log row and without the result cache: tier, did-you-mean, the top 10 titles (or 50, link under the table) with match type (`intent_fill` for a row the intent fill appended, M51), the category priority factor (the blend's in hybrid
answers, M50; since M51 also the keyword-only reorder's) and the enrichment hints a query word matched (M51); above the table the
intent keys the query named, their categories / tags and how many rows the fill appended, and (M52, when
`search.category_intent_enabled` is on and the VPS answered) the three category centroids nearest the query with their
cosines and whether the first became an intent category or why not. Ranked at the storefront's depth (`GoldenEval::STOREFRONT_DEPTH`, 300) and cut afterwards, so the order is the one shoppers see ([EVALUATION.md](EVALUATION.md#depth-vs-k)). |
| `analytics` | The M35/M38 dashboard. It counts a row as a search only when it is not a repeat submit, is page 1, is not a `source = 'filter'` reload and not part of a burst; the tile "requests logged / counted as searches" shows how many rows were left out (the logs page still lists them all). `?p=analytics&format=json` is the same JSON as before (byte-identical, covered by `AnalyticsJsonCompatTest`), now needing a session: 401 `{"error":"unauthorized"}` without one. |
| `vps` | The VPS page ([below](#vps-page)): every PHP -> VPS call with its outcome and timings. |
| `logs` | Recent / zero-result / slowest `search_logs` rows, paginated. |
| `audit` | The audit trail. |
| `help` | The full guide. Every page also has a collapsible help box: what it is for, how to use it, the effect on live search, when a change takes effect and the risks. |

`analytics.php` and `logs.php` remain only as redirects to the panel (the token is gone; `logs.token` is
deprecated). The "last reload" figure is the newest `reload_api` audit row, written by `POST /reload` itself (the
`X-Reload-Token` path used by scripts is unchanged).

## Screenshots

Checked in Chromium in both themes (system colour scheme and the stored toggle), RTL, no console error and no
request outside the origin (see the PR report).

| Login (light / dark) | Status (light / dark) |
| --- | --- |
| ![login light](img/admin/login-light.png) ![login dark](img/admin/login-dark.png) | ![status light](img/admin/status-light.png) ![status dark](img/admin/status-dark.png) |

| Analytics, desktop (light / dark) | Analytics at 1366 px | Analytics, mobile |
| --- | --- | --- |
| ![analytics light](img/admin/analytics-desktop-light.png) ![analytics dark](img/admin/analytics-desktop-dark.png) | ![analytics 1366](img/admin/analytics-1366-light.png) | ![analytics mobile](img/admin/analytics-mobile-dark.png) |

| Operations (light) | After "load and activate" (dark) | Operations, mobile |
| --- | --- | --- |
| ![operations](img/admin/ops-initial-light.png) | ![applied](img/admin/ops-applied-dark.png) | ![ops mobile](img/admin/ops-mobile-light.png) |

| Effective configuration (light) | Effective configuration (dark) |
| --- | --- |
| ![config light](img/admin/status-config-light.png) | ![config dark](img/admin/status-config-dark.png) |

| Logs | Audit trail |
| --- | --- |
| ![logs](img/admin/logs-dark.png) | ![audit](img/admin/audit-light.png) |

## Operations page (M40)

`?p=ops` does what used to take a terminal and the reload token. Every action is a POST with the CSRF token, asks for
confirmation first (the dangerous ones), writes one `admin_audit` row and shows a result message in Persian. There is
no upload of `release.zip` or any code, and no `FLUSHALL`.

| Card | What it does | Takes effect |
| --- | --- | --- |
| **Reload the staged bundle** | Shows `data_incoming/` next to the live `data/`: build time, normalization version, count, the count change, how many product ids were added / removed (staged `products_new` against the live `products` table, once the staging table is loaded), the staging table and `products.load.sql`. **Validate only** runs every check of a reload and changes nothing; **load and activate** is the reload itself (optionally loading `products.load.sql` into `products_new` first, the equivalent of `reload.php?load=1`). | at once; the previous version stays as `products_old` + `data_old` |
| **Return to the previous version** | Swaps `products` / `products_old` and `data` / `data_old`. Disabled when either is missing. Refused when the previous bundle's model, dim or normalization version does not match the running code. A second press goes back. | at once; a warm-up is scheduled |
| **Result cache** | Shows the Redis state and how many keys sit under `redis.prefix`; **clear** deletes those keys only (`SCAN` + `DEL`, 5 s timeout), never `FLUSHDB` / `FLUSHALL`, so other data on the same Redis is safe; a warm-up is then scheduled. | at once |
| **Cache warm-up** | State (idle / waiting for cron / running), when and why a warm-up was requested, the last run from `storage/warm-cache.status.json` (time, warmed, already cached, degraded, failed, duration) and **Warm now**, which writes the flag (audited, works with `warm.auto` off). A flag pending more than 3 minutes shows a warning with the exact cron line: the cron job is not running. The panel never runs the warm-up itself (a web request cannot run it); see [DEPLOY.md](DEPLOY.md#warming-the-result-cache). | the cron job starts it within a minute |
| **VPS** | Shows `/health` (count, model, built at) and **load the uploaded vectors** calls the VPS `POST /reload` with `vps.token` and `vps.reload_timeout_ms` (60 s); after a **successful** reload the result cache is flushed (the same code as the cache card) and a warm-up is scheduled, a failed reload changes nothing. The `rsync` of the vector files stays outside the panel. | when the VPS finishes its own check |
| **Config doctor** | Runs the doctor on `config.php` and lists the key paths (never values). | - |
| **Latest operations** | The last 8 operations with their result; this is also where the outcome is when the browser was closed. | - |

The reload and the rollback are `App\Reload`, the same class `POST /reload` (the `X-Reload-Token` path for scripts) uses:
the panel copies none of its logic. They share one non-blocking file lock, `server/reload.lock`: a second reload, rollback
or validation while one runs is refused with "busy" (`409 {"error":"reload_busy"}` on the token endpoint), so a double
click or two tabs can never overlap. The server side of an action calls `ignore_user_abort(true)` and `set_time_limit(0)`
and releases the session lock before it starts; it runs to the end if the browser disconnects, and the page counts the
elapsed seconds while it waits. The result is stored in the audit row (`{"ok":true,"count":24000,"s":12.3}`) and shown
after the redirect, so a closed tab loses nothing. `server/` must be writable by the web user (the lock file, the
directory swaps).

## VPS page

`?p=vps` is the evidence for "why did the semantic tier time out". `VpsClient` writes one `vps_calls` row per call to the
VPS: a `/search` cache miss (`kind = search`), the operations page's "load the uploaded vectors" (`reload`) and a probe
(`probe`, `tools/vps-probe.php` from cron or the button on this page). Only cache misses reach the VPS, so this is about
600 rows a day plus 1,440 probes. Times are **UTC**. The row holds no shopper identity: `normalized_q` only (cut at 120
characters, long pastes and phone-like numbers masked like `search_logs`), never a `customer_id` or session, never the VPS
URL or token. Rows older than `vps.log_retention_days` (30) are purged, a bounded batch on about one write in 50.

| Outcome | Meaning |
| --- | --- |
| `ok` | a complete, valid answer within the limit |
| `timeout` | no complete answer within `timeout_ms`, **connect included**. `connect_ms` empty = the connection never completed (VPS or path); `connect_ms` set and `ttfb_ms` empty = connected but the VPS did not answer in time (slow / overloaded) |
| `unreachable` | connect, DNS or TLS error before any answer (VPS down, port closed, route cut) |
| `http_error` | the VPS answered with a status other than 200 (401 wrong token, 503 no vectors loaded) |
| `bad_body` | status 200 but the body was not the expected JSON |
| `not_configured` | `vps.url` is empty (only a probe records it) |
| `skipped` | a search whose semantic tier was **not called by design**, with `source = none` and the reason in `error`: `not_configured` (no `vps.url`), `disabled` (the tier is not wired) or `empty_query` (the query normalizes to nothing). It is not a failure and not a call: it never lowers ok %, has no duration, and is not an incident. A keyword-only answer with no failure row and no `skipped` row means the result cache answered it |

Columns: `duration_ms`, `namelookup_ms`, `connect_ms`, `appconnect_ms` (TLS) and `ttfb_ms` come from curl (`TOTAL_TIME`, `NAMELOOKUP_TIME`, `CONNECT_TIME`, `APPCONNECT_TIME`, `STARTTRANSFER_TIME`). They are cumulative from the start of the call, and every call opens a new connection, so a slow DNS / TCP / TLS handshake is spent from the same `timeout_ms` budget; an empty value means the phase was not reached or took no measurable time (an IP address has no lookup, plain http has no TLS). `vps_took_ms` is the `took_ms` the VPS puts in its JSON body (embed + search as the VPS saw it). `source` is `live` for every real call (`cache` / `stale` are reserved for a later raw-response cache) and `none` for `skipped`. `sent_differs` / `sent_hash`: the text sent to the VPS is not always the shopper's normalized query (the applied "did you mean" text replaces it when the literal query matched nothing); `normalized_q` keeps the shopper's, `sent_differs = 1` flags the other case and `sent_hash` (first 8 hex of sha1) identifies what was sent;
`timeout_ms` is the limit that call had; `request_id` is the id cPanel sent as `X-Request-Id` and the VPS prints in its
journal line (`journalctl -u search-vectors | grep id=<request_id>`); `vps_queue_ms`, `vps_embed_ms`, `vps_search_ms`
and `vps_inflight` come from the VPS's `Server-Timing` / `X-Vps-Inflight` headers and stay empty against an older VPS.

The page: **summary** for 24 h and 7 days, for searches and for probes separately (calls, ok %, a column per failure
outcome and the skipped count, median / p95 / max duration, and near-timeouts: ok calls slower than 80 % of their `timeout_ms`); **hourly strips**,
one per outcome that occurred, 168 bars of inline SVG with a hover title per bar; **incidents**: failures within 60 s of
each other are one incident (start, end, length, count, outcomes, kinds) with the median duration of the 10 ok searches
before and after it; and the **call list** (latest failures / slowest ok calls / all) filtered by outcome, kind and date
range, 25 to 200 per page, with a CSV export of the same filter (UTF-8, the table's columns only, cells starting with `=`
`+` `-` `@` are quoted so a spreadsheet never runs them).

Reading it: the probe (every minute) is the control. VPS or network down: probes fail at the same time as the searches.
VPS slow under load: probes stay fast and ok while searches time out, with `connect_ms` set and a high `vps_inflight` /
`vps_embed_ms` in the near-timeouts before. **Probe now** (POST, CSRF, an audit row `vps_probe`) makes the same call on
demand. Without the migration the page says which file to apply and `/search` is unaffected (a failed insert is one
`error_log` line, `vps_calls: could not record a call`).

The operations page's "load the uploaded vectors" is recorded too (`kind = reload`, with its own `timeout_ms`). The probe is `GET {vps.url}/health`, which needs no token.

**Embedding time and query cache (M52).** A card under the summary answers "is the time in the model or in the network",
for the ok searches of the last 24 h and 7 days: the VPS's embedding time (`vps_embed_ms`, median and p95, and the median
of the calls that really ran the model), the whole call (`duration_ms`, median and p95), the **embed share** (median of
embed / whole call per call: near 100 % means the model is the cost, not the network) and the **query-cache** hits,
misses and hit rate. The VPS keeps the vectors of recent query texts in memory (`VPS_QUERY_CACHE_SIZE`, 5000) and says
per answer whether it reused one (`X-Vps-Query-Cache: hit | miss | off`); cPanel stores it in
`vps_calls.vps_query_cache` (1 hit, 0 miss, empty = cache off or an older VPS), and the call list has a column for it.
The cache columns need the migration `db/migrations/2026-12-08_vps_calls_query_cache.sql`; without it the card shows
`-` for them and every call is still recorded. The status page's VPS card also shows, from the VPS's `/health`, the
category centroids loaded, the ONNX threads against the CPUs, and the query cache's fill and hit rate since the
service started.

## Effective configuration and upgrades (M40)

The status page ends with a table of **every config key**: the value the app uses, the **source** (`config.php` or the
code default) and the doctor's notes next to the keys they concern (a filter box and an "only what config.php sets or
the doctor flagged" switch). Credentials (`db.dsn`, `db.user`, `db.password`, every `*.token`, `redis.auth`,
`admin.password_hash`) show only "set" or "empty", and so do keys the schema does not know (a secret typed under a wrong
name must not leak). Nothing here is cached: it is what the next request will use.

`App\Config::deprecated()` maps old keys to what replaced them. A **renamed** key keeps working for two releases (its
value feeds the new key unless that is set too) and the doctor / status page warn with the new name; a **removed** key
is ignored and the warning says why and that the line can be deleted. Every config change of a milestone is listed in
[CHANGELOG.md](CHANGELOG.md).

## Alias manager (M41)

The list is `server/storage/aliases.json` (`paths.storage`). Tabs: **groups** (search, add, edit, delete a group; each
term shows its normalized form and the merged group when overlapping groups are joined; "count" computes the products
one term matches, on demand, per group; "test" opens the tester), **backups** (every save or restore keeps the previous
file, newest `admin.alias_backups`; diff against the current file; one-click restore), **advanced** (the whole file as
JSON with the same checks, plus a download).

- *Errors block a save*: not a list of lists of strings, an empty term (or one that normalizes to nothing), a group with
  fewer than 2 distinct normalized terms, duplicates after normalization, a term longer than `admin.alias_max_term_chars`.
- *Warnings need a confirm, only for groups you changed*: the term is in another group (the merged group is shown),
  shorter than 3 characters, matches more than `admin.alias_warn_matches` products, or is in `search.suggest_blocklist`.
- A save sends the file's version hash with the form; if the file changed meanwhile it is refused ("stale") and nothing
  is overwritten. Saves are audited (`alias_save`, `alias_restore`: counts and the first changed terms, never the file).
- Live at once: the next search reads the file; the result-cache key includes its version.

## Category priority page (M50)

`?p=categories` lists the live bundle's `categories.json` (id, name, product count) with one factor per category
(0.5 to 3.0, step 0.05; empty or 1 = no effect), a text filter over name and id, an "only categories with a factor"
switch, **save** and **reset all to 1** (asks first). Persian digits and the Persian decimal separator are accepted.
Every POST carries the CSRF token and goes through the panel's login and session rules like the other pages; a save
writes `server/storage/category_priority.json` (only factors other than 1; `{"<category id>": factor}`) through a
lock, a version check (a form loaded before someone else's save is refused as stale), a timestamped backup under
`storage/backups/` (the newest `admin.settings_backups` stay) and an atomic rename, and one `category_priority_save`
audit row (how many categories changed, the first 30 ids, how many carry a factor, whether it was a reset, and the
flush / warm-up outcome below). An
invalid factor saves nothing and shows the form again with the field marked; an id the bundle does not list is
refused (400). A factor stored for a category the current bundle no longer lists is kept by a save (the category may
come back) and cleared by the reset.

Effect: from the next search, in hybrid answers only (see [SEARCH-BEHAVIOR.md](SEARCH-BEHAVIOR.md#category-priority)).
A save or reset that changes a factor then flushes the result cache (the operations page's flush, by key prefix only)
and flags a warm-up with reason `category_priority` (`WarmQueue::trigger()`: only with `warm.auto` and the result cache
on; one `warm_requested` audit row); the message after the save says whether the flush worked and whether the warm-up
was scheduled. A save that changes nothing leaves the cache alone. A failed flush never fails the save: the result-cache
key also carries the file's version, so an entry written before the save is never served. `search.category_priority_enabled` (settings
page) switches the factors off without deleting the file. Without `categories.json` in the bundle (built before M50)
the page says so and nothing applies; a missing or corrupt priority file is "no factor" and the page reports it.
Recovery: delete `storage/category_priority.json` (or copy a backup over it).

| Category priority (light) | Category priority (dark) |
| --- | --- |
| ![categories light](img/admin/categories-light.png) | ![categories dark](img/admin/categories-dark.png) |

<a id="intent-page-m51"></a>
## Intent map page (M51)

`?p=intents` ("نیت جستجو") edits the owner's intent map ([SEARCH-BEHAVIOR.md](SEARCH-BEHAVIOR.md#intent-map)): a word
the shopper types that no product's text holds, mapped to categories and / or tags. It writes
`server/storage/intent_map.json`, which is merged over the bundle's `intent_map.json` (the panel's entry wins per key).

- **List.** Every live entry, the bundle's and the panel's (source column), with its key in normalized form, its
  categories and tags; a filter box. A panel entry has **edit**, **test** and **delete**; a bundle entry has **test**
  and **override** (saving it in the panel replaces the bundle's entry for that key).
- **Add / edit.** The key (normalized on save: one to 4 words, at most 60 characters), categories picked from the
  bundle's `categories.json` (a filterable checkbox list; the panel stores ids), and tags, one per line or separated by
  commas. Every tag must exist in the live products table (a whole-word match on `normalized_tags`); an unknown tag or
  category, an empty entry or more than 20 of either is refused with the field's message and nothing is saved.
- **Test.** What `IntentMap::resolve()` returns for the key and the first products the full search returns for it
  (the tester's controller: no log row, no result cache), with the intent-fill rows marked.
- **Import candidates.** Paste the JSON of `pipeline/gen_intents.py` (or any intent map, at most 256 KB / 500 entries),
  **preview**: every entry is checked like a save (category names are mapped to ids through `categories.json`), shown
  with its errors, and whether it would replace a live entry; tick the entries to keep and **save the accepted**. Only
  valid, ticked entries are written; nothing is saved by the preview.

Every POST carries the CSRF token; a save goes through a lock, a version check (a stale form is refused), a timestamped
backup under `storage/backups/intent_map-*.json` (the newest `admin.settings_backups` stay) and an atomic rename, and
writes one `intent_map_save` audit row (operation, the keys touched, how many entries the file holds, and the flush /
warm-up outcome). A save that changes the file flushes the result cache and flags a warm-up with reason `intent_map`
(`AdminOps::refreshResults()`); the result-cache key also carries the file's version, so a save is live on the next
request even when the flush fails. A missing or corrupt file is "no panel entry" (the page says so; the bundle's
entries still apply). Recovery: delete `storage/intent_map.json` (or copy a backup over it).

## Settings page (M46)

`?p=settings` shows every tunable of the server configuration and changes the ones that are safe to change from a
browser. `config.php` stays the place for credentials and the structure of the install; this page is for the numbers
and switches you tune while watching the search (weights, floors, caps, the VPS URL and timeout, the Redis cache).

**Three layers.** The value the app uses is the first of: `settings.json` (this page) → `config.php` → the code default
(`App\Config`). `settings.json` (`server/storage/settings.json`, or the file named by `SEARCH_SETTINGS_FILE`) holds only the
keys that differ from what `config.php` / the default say: setting a field back to the inherited value, leaving it blank,
or ticking its "back to default or config.php" box removes it. `config.php` is PHP code and is **never** rewritten by the
panel (the installer writes it once and never reads `settings.json`). Every row shows its source (default / `config.php` /
panel), the current value, the code default and a "changed" mark while you edit it. A key that `config.php` also sets is
listed as an info row on save: the panel wins. To empty a text value that is not empty in `config.php` or the code (for
example clear a stopword list), tick "empty value"; a blank field alone means "inherit".

**Three classes of key** (`Config::editability()`, covered by a test over the whole schema):

| class | keys | on the page |
| --- | --- | --- |
| hidden | every credential: `db.dsn`, `db.user`, `db.password`, `vps.token`, `redis.auth`, `debug.token`, `reload.token`, `admin.password_hash` | not listed, not in any message, audit row, backup or form; rejected if posted |
| read-only | `db.*` (table names), `paths.*`, `model.normalization_version`, `admin.*`, `reload.*` | listed under "locked settings" with their value; edit `config.php`; rejected if posted |
| editable | `search.*`, `storefront.*`, `vps.url`, `vps.timeout_ms`, `vps.reload_timeout_ms`, `redis.*` (except `redis.auth`), `events.allowed_origin`, `log.duplicate_seconds`, `logs.*` | form fields |

**Checking before saving.** "Check changes" is a dry run: it shows the diff (current → new) and every error and warning
and writes nothing. "Save" validates again on the server (the browser's check is never trusted):

- *Errors block the save*: a wrong type (an integer field rejects `1.5`), a value outside the key's range or allowed values,
  a malformed URL / origin / host / prefix, a control character, a text longer than 2048 characters. Typed values stay in
  the form with the message next to their field. Persian digits are accepted for numbers.
- *Warnings need the "I understand" box*: conflicts between keys, evaluated on the effective result (including keys that
  come from `config.php` and the VPS token, which this page cannot show): `vps.url` set while the VPS token is empty;
  Redis enabled with an empty host; `vps.timeout_ms` not smaller than `search.latency_budget_ms`; `tail_cap` above
  `semantic_top_k`, or `result_cap` below it; both entity factors 0 (entity logic off); both blend weights 0; the Redis
  zero-result TTL above the normal TTL or the hot TTL below it; list items that were empty or repeated (lists are
  normalized with the runtime's `Normalizer` and shown back as saved). Each conflict is reported only when the save
  changes one of its keys.
- *Info*: keys also set in `config.php` (the panel wins).

Each key's range comes from how the code uses it (a clamp in the class that reads it, the VPS's accepted range, the
installer's old limits); where the code gives no basis the page only enforces the type and a technical bound. The table
is `App\SettingRules`, the Persian help line of every key is in `AdminStrings` (`settings.help_keys`); a test fails when an
editable key lacks either, or when its own default breaks its rule.

**Applying one setting (per-row Apply).** With JavaScript, a row whose value differs from its saved value (or whose "back
to default" / "empty value" box is ticked) shows **Apply** and **Undo** next to it and the "changed" mark; Apply sends only
that key (`POST ?p=settings`, `action=settings_apply_one`, fields `key`, `value`, `version`, the optional `reset` / `empty` /
`confirm` flags = `1`, the CSRF token as `csrf` or the `X-CSRF-Token` header) and updates the row in place, with no
reload. The server runs the same code as "Save all" for that one key: `SettingsValidator` on the effective config with
just that key changed (so cross-key conflicts with other keys, including ones `config.php` sets, are still found),
`SettingsStore::save` (version check, lock, atomic write, backup) and one `settings_save` audit row with the key name only.
An error is shown under the row and nothing is saved; a warning is shown under the row with **Apply anyway** (the
per-row form of the confirmation box); a value equal to the saved one saves nothing. The page keeps the file version in a
variable and takes the new one from every answer, so applies and a later "Save all" chain without a reload; requests are
sent one at a time. If the file changed meanwhile (another tab or user) the answer is `409` with a message and a
"reload the page" button, and nothing is overwritten. A network or server failure leaves the typed value in place with an
error under the row. Without JavaScript the page is the plain form below, unchanged.

The JSON answer (`Content-Type: application/json`, `Cache-Control: no-store`): `ok`, `status` (`saved`, `no_change`,
`invalid`, `confirm`, `stale`, `busy`, `io`, `rejected`), `message` (Persian), `errors[]` / `warnings[]` (`key`, `code`,
`args`, `text`), `needs_confirm`, and for `saved` / `no_change` also `key`, `value` (new effective value), `source`
(`default` / `config.php` / `panel`) with `source_label`, `default` (code default), `version` (the new file version) and
`flush` (the key may change results). HTTP status: 200 for every validation outcome, 400 for a request that is not ours
(unknown, hidden or read-only key, nested or huge value), 409 stale, 503 lock busy, 500 write failure. Only editable
keys, their values and fixed sentences leave the server; a credential or read-only key is rejected as `rejected` without
being named.

**Long page.** The bottom bar is sticky: it shows the number of unsaved changes next to **Check** and **Save all**
(unchanged: validate, warnings need the confirmation box). Groups start collapsed except those with an unsaved change, an
error or (while filtering) a match; the filter box matches key and help text; "only settings that differ from the default"
narrows the list to rows whose value is not the code default (plus rows being edited). After the first apply that may
change results (`search.*`, `vps.url`, `vps.timeout_ms`) one notice at the top links to the Operations page to flush the
result cache; it is not repeated per row.

**After saving.** The change is live from the next request (no reload, no rebuild). If a changed key can alter which
products a query returns (`search.*`, `vps.url`, `vps.timeout_ms`), the page says so and links to the Operations page:
the result cache is **not** flushed automatically because its key does not carry every setting. **Exception (M51):** a save
or restore that changes `search.hint_blocklist`, `search.hint_weight` or `search.intent_fill_min_results` (M51), or
`search.category_intent_enabled`, `search.category_intent_min_score` or `search.category_intent_margin` (M52), flushes the
result cache itself and flags a warm-up (reason `hint_blocklist` when that key changed, else `settings`), like the
category page.

**History tab.** Every save or restore keeps the previous `settings.json` in `storage/backups/` (newest
`admin.settings_backups`), with a diff against the current settings and a one-click restore. A restore is itself backed
up, so it can be undone. Saves and restores are audited (`settings_save`, `settings_restore`): only the changed key
names and their count, never a value. A save is refused as "stale" when the file changed since the form was opened.

**Safety.** The file is read defensively on every request: missing = no overrides; unreadable, larger than 64 KB or not a
JSON object = ignored (the site keeps serving `config.php` + defaults), reported as an ERROR naming the file on the
status page, in `/health` (`config` section) and by `config-check.php`; ignored or invalid keys are WARNs by key path. A
save over a broken file repairs it (the broken content becomes a backup). If `storage/` is not writable the page stays
readable and saving is disabled with a message. **Recovery:** delete `server/storage/settings.json` to return to
`config.php` + defaults.

## Numbers and dates

Every number the panel prints uses Latin digits, a comma for thousands and a dot for decimals: `1,118`, `11.7%`,
`316 ms`. Jalali dates use the Latin numbering system too (`1405/08/03`). Server-rendered pages print the stored Gregorian text
with the Jalali date beside it through `AdminDate` (plain arithmetic, no ext-intl); the dashboard formats in the browser
(`fa-IR-u-ca-persian-nu-latn`). Persian words and labels stay Persian, and so do the shoppers' own query texts, which
are shown exactly as typed. The server side formats through `AdminViews::num()`, the dashboard script through the one
`fmt` helper in `AnalyticsPage.js` (a test fails if a number or date is formatted anywhere else). The JSON output
carries raw numbers and is unchanged.

In the dashboard's headline cards the "?" button owns a fixed corner (the card's start side is padded for it), the
value never wraps and its unit (`میلی‌ثانیه`, `%`) is drawn smaller and muted after the number. The cards are a CSS grid
(`repeat(auto-fill, minmax(...))`): all cards of a row have the same width and height, and the last row stays at the
start with the same card size.

## Where things live

| File | Role |
| --- | --- |
| `public/admin.php` | the single entry; routing, login flow, headers |
| `src/AdminAuth.php` | session, throttling, CSRF, HTTPS and address rules |
| `src/Audit.php` | the audit table |
| `src/AdminStatus.php` | the status data and its probes |
| `src/AdminPage.php`, `AdminPage.css`, `AdminPage.js` | shell: side navigation, theme toggle, confirm dialogs |
| `src/AdminViews.php` | page bodies |
| `src/AdminSettings.php`, `AdminSettingsViews.php` | the settings page: actions (check / save / restore / apply one key, audit) and HTML (M46) |
| `src/SettingsValidator.php`, `SettingRules.php`, `SettingsStore.php` | per-key rules and conflicts, the rule table, the versioned atomic file with backups (M46) |
| `src/WarmQueue.php` | the warm-up flag (`storage/warm-cache.pending`), status file and lock the cron job and the panel share (M49) |
| `src/VpsCallLog.php`, `VpsCallReport.php` | the `vps_calls` writer (never throws, purges) and the page's read-only queries and CSV rows |
| `src/AdminVps.php`, `AdminVpsViews.php` | "Probe now" and the VPS page's HTML (inline SVG strips, no script) |
| `src/AdminCategories.php`, `CategoryPriority.php`, `Categories.php` | the category priority page (save / reset, audit, HTML), its versioned file with backups, the bundle's `categories.json` (M50) |
| `src/AdminIntents.php`, `AdminIntentsViews.php`, `IntentStore.php` | the intent map page (add / edit / delete, import preview, test, audit, HTML) and its versioned file with backups (M51) |
| `src/AdminStrings.php` | **every Persian string and help text**; edit wording here only |

Theme: follows the system until the toggle is used; the choice is stored in `localStorage` (`admin-theme`, guarded
by try/catch) and applied before first paint, so there is no flash of the wrong theme.

## Not verified here

LiteSpeed / LVE behaviour, the real host's session handling and file permissions, and the behaviour behind the
production proxy (client address, `X-Forwarded-Proto`). Check them with [DEPLOY.md](DEPLOY.md#upgrading-to-m39).

## Panel polish (M42)

- **Layout.** The content fills the window next to the side navigation up to about 1600 px on every page; tables use the
  full card width, numeric, date, percentage and short-code columns are centered (headers like their cells), free text
  starts at the edge, long text wraps or is cut with the whole value as a tooltip. A wide table scrolls inside its card;
  the page itself never scrolls sideways. The login box is centered in the viewport (theme switch stays in the corner).
- **Aliases.** The groups table is paginated on the server: 25 / 50 / 100 / 200 per page (default 50), page links, the
  total. The search covers every group and its result is paginated too. Page, size and search live in the query string
  (`?p=aliases&q=...&per=25&page=2`) and come back after edit, save, delete and cancel, and with the browser's back button.
- **Logs.** Click a column heading to sort the whole filtered result (time, query, normalized query, layer, vector,
  results, latency, cache hit, ...; unknown names are ignored, only whitelisted columns reach the SQL). The search box
  matches the raw and the normalized query (`%`, `_` and quotes are literal) and combines with the three views, the sort,
  the page size and the page; everything is in the query string, so a view can be bookmarked. On a huge table the
  search and unindexed sorts read the newest `logs.scan_limit` rows and the page says so; use `tools/logs-export.php` for
  older data.
