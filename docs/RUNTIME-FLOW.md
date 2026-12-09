# Runtime flow of `POST /search`

What actually happens between a shopper's query and the ordered product ids, as implemented in `App\SearchController::search()` (`server/src/SearchController.php`), after M29 (layered config), M30 (deployment layout) and M31 (analytics). This is technical documentation: **keep it in sync with the code** (see [Keeping this in sync](#keeping-this-in-sync)).

Related: the tiers and contracts in [ARCHITECTURE.md](ARCHITECTURE.md), how matching and ranking behave in [SEARCH-BEHAVIOR.md](SEARCH-BEHAVIOR.md), every knob named below in [CONFIGURATION.md](CONFIGURATION.md), the HTTP surface and tooling in [SEARCH-API.md](SEARCH-API.md) and the exact JSON in [INTEGRATION.md](../INTEGRATION.md#http-contract).

## The flow at a glance

```
storefront JS ── {q, limit?} ──► public/search.php  (or index.php -> search.php)
                                        │  parse JSON, debug-token check, SearchController::fromConfig()
                                        ▼
 1  prepare q: decode entities · cap · probe check · normalize ── QueryPrep, Normalizer (parity with the pipeline)
 2  result cache?  ── hit ───────────────────────────────────► log (cache_hit=1) ─► response
        │ miss/off                       Redis (optional, on the VPS LAN)
        ▼
 3  Tier 1 keyword ── Keyword::search():  SKU · token/alias/synonym variants · collapsed names
        │              · FULLTEXT MATCH (title, tags, brand, category, specs, desc) · all-terms
        │              · soft-AND top-up · facet flag                         MySQL products
        ▼
 4  did-you-mean ── only when < suggest_min_results full-coverage hits and no SKU hit:
        │             owner alias spelling, keyboard layout (plain words only), then spell correction
        │             (applied only with 0 literal hits)
        ▼
 5  any-terms fallback ── multi-word, strict AND found nothing → search again, most words first
        ▼
 6  Tier 2 semantic ── VpsClient ──► VPS /search-vectors (bge-m3 cosine top-K, floor)   null = skipped
        ▼
 7  Ranker hybrid ── only if step 6 answered: blend + min_relevance floor + boosts + SKU pin
        ▼
 8  log to search_logs (best effort; v2 columns: uuid, session, stage latencies, alias, flags)
 9  build response {search_uuid, query, did_you_mean, did_you_mean_applied, count, product_ids, cosine_scores?, debug?}
10  cache set (unless degraded) ─► (search.php adds `products` for with_details) ─► JSON
```

## Entry

- **Endpoint:** `POST /search` through the front controller (`public/index.php` routes by file name, so `/search` and `/search.php` both work, at a web root or under a subfolder) or `public/search.php` directly. Both resolve the app through `public/app_base.php` (M30) and load the config with `App\Config::load` (M29, [below](#configuration)).
- **Request body (JSON):** `{q, limit?, customer_id?, session_id?, source?, page?, with_details?, debug?}`.
  - `q` is the raw query text. **The storefront sends only the text: the VPS embeds it.** Nothing embeds in the browser (no model ships to shoppers since M18) and cPanel never runs a model. The `q_vector` mentioned in older material (and in CLAUDE.md's request line) is legacy: a stale client may still send it, and it is ignored.
  - `limit`: the number of ids wanted (default `search.default_limit`). It is clamped to at least 1 and is not capped above.
  - `session_id` (log v2): an opaque, already hashed storefront session id (letters, digits, `.`, `_`, `-`, at most 64; anything else is dropped), used to group a shopper's searches and flag repeats. `source` (`page`, `autocomplete`, `filter`, `paging`; default `page`) and `page` (1-255) are logged as sent.
  - `customer_id` (string) is only logged. `with_details: true` adds display fields to the response (step 9). `debug: 1` needs the `X-Debug-Token` header matching `debug.token` (`403 debug_forbidden` otherwise) and is never cached or logged.
- `405` for a non-`POST`, `400 invalid_json` for a body that is not a JSON object, `500 internal_error` for any other failure. A failing Tier 2 never produces an error.
- `SearchController::fromConfig()` wires the controller from the merged config: the `Keyword` engine (weights, soft-AND, facet knobs), the `Ranker`, the VPS client (`null` when `vps.url` is empty), the optional `Cache` (`null` unless `redis.enabled`), the spell-checker and the business-signal provider.

## Stages in the order `search()` runs them

### 1. Prepare and normalize

A fresh `search_uuid` is drawn first. `QueryPrep::clean()` decodes the HTML entities OpenCart leaves in query strings (twice, so `&amp;#039;` is safe, and the forms whose `&` / `;` were already stripped upstream: `Assassin#039s`, `ampamp`, `ampquot`). A query holding SQL probe fragments (`extractvalue`, `concat(0x`, `union select`, `sleep(`, or a `--` comment next to a quote character; a bare `--` such as `ps5 -- slim` is an ordinary query) is **refused here**: an empty answer, a log row with `is_suspicious = 1`, and no database, spell or VPS work. `QueryPrep::cap()` then cuts the text to `search.query_max_chars` (100) characters and `search.query_max_tokens` (8) words, and **that** text is what every later stage (keyword, recovery, VPS) sees; the caller's `raw` is only echoed and logged.

`Normalizer::normalize()` (ZWNJ becomes a space, bidi marks removed, ی/ک, digit folding, diacritics, model-name canonicalization, whitespace, Roman numerals `ii`-`ix` after a word; version 4). It mirrors `pipeline/normalize.py` exactly (contract 1), so a query and the indexed `normalized_*` columns agree. An empty normalized query skips the cache and the VPS and returns whatever the keyword tier does with no tokens (nothing).

### 2. Result cache check (M26)

Only when the cache is configured, the request is not `debug` and the normalized query is not empty. The key is the sha1 of `[normalized query, limit, semantic configured?, data version]` under `redis.prefix`; the data version is a hash of the contents of `aliases.json` and `synonyms.json` (`Synonyms::version()`), plus a hash of `search.brand_blocklist` when set and, since M50, of `storage/category_priority.json` when the priority is on and holds a factor (`:p<hash>`), and since M51 of the panel's `storage/intent_map.json` (`:i<hash>`, when it holds an entry) and of `search.hint_blocklist` (`:h<hash>`), so editing an alias file makes every earlier entry unreachable at once (the files are re-read on each request when their content changed, no restart). A valid hit returns the stored response immediately: the raw text and `customer_id` are the caller's own, the row is logged with `cache_hit = 1` (and the original `tier` / `had_vector`), and none of stages 3-8 run. A miss, a Redis error, a timeout (`redis.timeout_ms`) or a malformed entry is simply a miss: the search recomputes. Redis is never required.

### 3. Tier 1: keyword (`Keyword::search()`)

Always on, MySQL only. In order:

1. **Tokenize** the normalized query (`Tokenizer`). No tokens: no hits.
2. **SKU:** the query normalized as a SKU is matched against `normalized_sku`: an exact match scores `2,000,000`, a prefix match (at least `search.sku_prefix_min_length` characters and a digit) `1,000,000`. SKU hits come first in the result and are marked `match_type = sku`.
3. **Variants (M44: model numbers):** a short number is also joined to the word before it and a letter-digit name is also split (`ps 4` / `ps4`), and spaced Latin words that read like an alias term meet it (`play station 4`). The literal tokens plus alias / synonym variants from the bundle's `aliases.json` and `synonyms.json` (`Synonyms`, at most `search.alias_max_variants`, generated groups larger than `search.synonyms_max_group_size` ignored). The literal query is searched in every field; the other variants are matched in the title and structured fields only.
4. **Text search per variant.** Tokens are first sorted into required and generic (M44, `TokenStats`: generic ones are optional, weigh 0.1 and never qualify a product; a query of generic words only stops here with no keyword answer). A required token shorter than the host's `innodb_ft_min_token_size` (`search.min_token_size`) is a whole word of the title or tags (a variant of short tokens only is one whole-word scan of the covering title index, `match_type: title`); there is no substring scan. Otherwise one FULLTEXT query `MATCH(normalized_title, normalized_tags, normalized_brand, normalized_category, normalized_specs, normalized_desc) AGAINST('+tok*' IN BOOLEAN MODE)` (the column list must equal the index in `db/schema.sql`). Each token is credited to the best field it is found in: title `search.title_weight`, then tags, brand, category, specs (`search.tag_weight`, `brand_weight`, `category_weight`, `spec_weight`), then the description (`desc_weight`), averaged over the tokens plus `search.phrase_bonus` for the tokens adjacent and in order in the title. Rows are ordered by terms held, then title band, then field band, then score, relevance, popularity.
5. **`require_all_terms`** (`search.require_all_terms`, default on): a multi-word query keeps only products holding every word (`+tok*` for each); with it off, most words first.
6. **Collapsed names** (M23): the query with its spaces removed is matched as a substring of `normalized_collapsed` (title, brand, tags), verified at a word start, scored `search.collapse_weight`. Skipped when the page is already full of better title hits or the collapsed query is shorter than `search.collapse_min_length`.
7. **Soft AND** (M23): when fewer than `search.soft_and_min_results` full-coverage hits exist for a multi-word query, products holding at least `search.soft_and_min_coverage` of a variant's words are added with `match_type = partial`, their keyword score scaled by `search.soft_and_partial_penalty`. They always rank below every full-coverage hit.
8. **Facet flag** (M28): each hit also records `facet_all`: every query term is in the title / tags, or is a spec-only term that at least `search.facet_min_products` products carry in their specs (a genre / feature value). The Ranker uses it as a floor exemption (stage 7).

A live table that predates the M21 columns (tags, brand, category) or M13 specs (error `42S22`) is searched without them; a missing `normalized_sku` / `normalized_collapsed` just yields no SKU / collapsed hits. A table without the M51 `normalized_hints` column is searched without it. With it, the hints are one more field (`search.hint_weight`); a query word of `search.hint_blocklist` gets no hint match, and a product holding such a word only in its hints is dropped for it ([SEARCH-BEHAVIOR.md](SEARCH-BEHAVIOR.md#hints)). A hit holding every required word in its title, tags or hints is `facet_all` (solid, M53).

**Intent (M51).** Before the keyword tier runs, the query (after the did-you-mean / keymap rewrite) is resolved against the intent map: the bundle's `intent_map.json` with the panel's `storage/intent_map.json` merged over it (`IntentMap::fromDirectory()`), category ids turned into names through `categories.json` and back. The answer (keys, category names and ids, tags) feeds the Ranker's category / tag boosts (stage 7), the generic-word answer below, and the intent fill (stage 7c).

A query of generic words only (M44) gets no keyword hits; when the owner's intent map names a category / tag for it, the products of that category / tag (`match_type: intent`, solid) are the answer. A product in several categories is listed when any of them is the mapped one (M50: by id through `category_ids` and the bundle's `categories.json`; on an older bundle, as one of the ` / `-joined names). Other queries keep intent words as a boost.

### 4. Did-you-mean recovery

Tried only when there is **no SKU hit**, the query is not empty and fewer than `search.suggest_min_results` (3) **full-coverage** hits came back (soft-AND partial hits do not count). `recover()` tries, in order:

1. the owner's alias spelling of the query with other spacing (`Synonyms::spacingVariant()`: `رزیدنتاویل` for the alias `رزیدنت اویل`), then
2. the keyboard-layout remaps (Latin typed on a Persian layout and the reverse, `Keymap`, hard-coded layout). Only for a query of plain words: any digit or hyphen (`HF-1502`, `GM 2025`) skips it, only purely alphabetic words are remapped, and the remapped query must have a hit naming all its words in the title or tags (a match in descriptions alone is a coincidence of letters), then
3. the spell-checker (`Speller`: dictionary from the bundle's `spellcheck.txt`, cached per worker and in APCu when available; a data directory without it falls back to a scan of the `products` table), within `search.suggest_max_distance` edits (1 by default; a Latin token of 8+ characters may take 2 when its first letter holds) for candidates seen in at least `search.suggest_min_frequency` products. A swapped neighbour pair (`battel` → `battle`) wins over any other candidate; tokens under 4 characters are never corrected; a short token's candidate must share its first letter (`gtavi` is no `atari`); a candidate that is what is left of the token after dropping letters (`کالاف` → `کالا`) or is in `search.suggest_blocklist` (generic words) is skipped. The dictionary holds title, brand and tag words plus the tokens of the owner's aliases.

An alternative is accepted only if it returns **more** full-coverage hits than the literal query. The suggestion is always reported as `did_you_mean`. It is **applied** (its results replace the literal ones, `did_you_mean_applied = true`) only when the literal query had **zero** full-coverage hits; with a thin literal match the shopper's own results stay and the suggestion is only offered.

### 5. Any-terms fallback

If the results are still empty for a multi-word query while `require_all_terms` is on, the keyword search runs once more with strict AND off: the products matching the most words are served.

The controller then notes whether the result is a clean all-words result (multi-word, no SKU hit, hits present, none partial): that decides stage 7's neighbour rule.

### 6. Tier 2: semantic (`VpsClient`)

Only when a VPS is configured (`vps.url`) and the normalized query is not empty. `POST {vps.url}/search-vectors` with `{q (the normalized text, M43), limit: search.semantic_top_k, min_score: search.semantic_min_score}`, a bearer token (`vps.token`) and a whole-call budget of `vps.timeout_ms` (connect included). The VPS embeds the text with bge-m3 and returns the global cosine top-K `[{product_id, score}]` (brute force over all its product vectors: this is what recovers cross-language matches). The client re-applies the floor and sorts. The result is `null` when the VPS is off, unreachable, slow (over the timeout), returns a non-200 or a malformed body: the reason goes to `error_log` and the search carries on keyword-only. Every call, success or failure, is also recorded once in `vps_calls` (outcome, curl timings, the VPS's `Server-Timing` headers, request id) after the response arrives: one `INSERT` in a try/catch, so it never changes the result and a failure of it is only an `error_log` line ([ADMIN.md](ADMIN.md#vps-page)). A cache hit makes no VPS call and so no row; a search that skips the tier by design (no `vps.url`, the tier not wired, a query that normalizes to nothing) writes one `outcome = skipped` row with the reason, so "skipped" can be told from "failed".

Since M52 the VPS answer also carries `categories: [{id, score}]`, the query's cosine to each category centroid (top 3; empty
when the VPS vectors have no centroids); `VpsClient::categories()` keeps it (a malformed list is dropped whole). The row
records the VPS query-cache outcome (`vps_query_cache`, from the `X-Vps-Query-Cache` header; a table without the column
gets the row without it).

**Category intent (M52, off by default).** Only when stage 6 answered and `search.category_intent_enabled`: the best
category is accepted when its score is at least `search.category_intent_min_score`, its margin over the second at least
`search.category_intent_margin` (no margin check with one category), `categories.json` knows the id and its category
priority factor (M50) is not below 1. An accepted category joins the query's intent exactly like an intent-map category
(id and name; `intent.centroid` in debug), so it takes the same two paths: the category match boost (stage 7, step 6) and the
intent fill of stage 7c (which now also runs with no intent-map key). Rejections change nothing and are listed with their
reason (`no_categories`, `below_min_score`, `small_margin`, `unknown_category`, `demoted`) in `debug.category_intent`. When
on, the two thresholds are part of the result-cache key (`:c<hash>`).

### 7. Hybrid ranking (`Ranker::blend()`), only when stage 6 answered

If stage 6 returned `null`, the keyword order of stages 3-5 is the answer. If it returned a list (even an empty one), `hybrid()` runs:

1. **Inputs.** SKU hits are set aside: they are pinned first and never blended. The other keyword hits keep their score; a hit is **solid** when `name_all` (every term in the title or tags) or `facet_all` (stage 3: also every term in a name, a common facet value or, since M53, the product's enrichment hints) holds.
2. **Neighbour rule.** Semantic neighbours that have no keyword hit are added as candidates only when the result is not a clean all-words result. When all-words hits exist, the cosine only reorders them and nothing is appended below.
3. **Existence filter.** One query for the candidates' business signals (`stock`, `popularity`, the normalized brand / category / tags for the boosts, and since M50 `category_ids`, turned into per-category names through `categories.json`; a live table without a column falls back to the ones it has) doubles as a filter: ids the `products` table does not have are dropped, so a partial reload cannot surface dead ids.
4. **Blend.** `relevance = keyword_weight · kw_norm + semantic_weight · sem_norm`, where `kw_norm` is the keyword score over the best keyword score in the set and `sem_norm` the cosine over the best cosine (0 when the VPS did not return the id). A solid hit the VPS did not return is assumed to sit at the floor (`search.semantic_min_score`, capped at the best cosine returned).
5. **Floor.** Candidates below `search.min_relevance` are dropped, **except** solid hits (title / tag names, a common facet value or, since M53, a hint word), which are only ranked. So a weak keyword hit (the query only in rare specs, the description, brand or category) needs semantic support, and a semantic-only neighbour must clear the floor on cosine alone. An exact SKU hit never reaches the floor: it is pinned.
6. **Boosts**, applied after the floor and multiplying the relevance by `1 + boosts`: in-stock (`search.stock_boost`), popularity (`search.popularity_boost`, relative to the best in the set), and the match boosts `brand_match_boost`, `category_match_boost` (all words of the product's brand / of **one** of its category names, M50, are in the query or one of its alias variants, **or in a category the query's intent words map to**, `IntentMap` / `intent_map.json`, M34) and `tag_match_boost` (a query of at least `tag_match_min_tokens` words is a phrase inside the tags, or a tag the intent words map to, of any length). `IntentMap::resolve()` runs on the same query as the alias variants and is bounded by `search.intent_max_terms`. They reorder close candidates and cannot admit a dropped one.
6a. **Category priority (M50)**, after the floor: the score is multiplied by the largest owner factor among the candidate's category ids (`storage/category_priority.json`, panel page `?p=categories`; unlisted = 1.0; `search.category_priority_enabled`). It reorders, never admits a dropped row; `blend.category_factor` in the debug breakdown. The file's version is part of the result-cache key, and a panel save that changes a factor also flushes the result cache and flags a warm-up (`category_priority`).
6b. **Entities (M44)**, after the floor like the boosts: `QueryEntities` names the brands / platforms the query holds (also through the owner's alias groups); an active dimension multiplies the score by `1 + search.entity_boost` for a candidate carrying the entity and `1 - search.entity_demote` for one carrying another, and a solid keyword hit of another brand than the named one loses its floor exemption (stage 7.5). Without the semantic tier the keyword hits are reordered the same way. An ambiguous brand (flagged by the build) is named only when it is the whole query, and `search.brand_blocklist` names are never recognized. The brands named that no candidate carries (brand field) or mentions (title / tags / category) are `brand_unmatched` (debug, log, analytics), judged per brand. A candidate of another brand field that mentions the recognized brand in its title, tags or category is neutral, not demoted (M45). The used / new condition (M45) is one more such dimension: with `used` in `entities.json` and `search.condition_enabled`, every query has a condition status per candidate (used query: used `+1`, others `-1`; `آکبند` / `sealed` or no condition word: used `-1`), so `recognizeEntities` no longer returns null for a query that names no brand / platform.
7. **Order and cut.** Sorted by final score (ties by id); then the tail cap (M43): every solid hit stays, but only the first `search.tail_cap` (40) of the other rows; then SKU-pinned ids first, de-duplicated, cut to `limit`. `cosine_scores` is the VPS cosine of each returned id (`null` where the VPS did not return it).
7b. **Keyword-only answers (no stage 6), M51:** the M44 entity reorder runs as before; then, with a category priority set, each run of rows of one match band and one entity group is re-sorted by keyword score × category factor (rows carry `category_factor` in debug).
7c. **Intent fill (M51), every tier:** when the query named an intent key (or, M52, an accepted centroid category) and the answer holds fewer than `search.intent_fill_min_results` (5; 0 = off) products, the intent's products not already present are appended after the ranked rows, up to `limit`, ordered by category factor, then stock, then popularity (`Keyword::intentHits()`); `cosine_scores` gets `null` for them, debug marks them `tier: "intent"`, and the log row's `intent_filled` counts them.

### 8. Log

One `search_logs` row, best effort: `ts`, `raw_q`, `normalized_q`, `had_vector` (stage 6 answered), `result_count`, `top_ids` (the first ten), `customer_id`, `latency_ms`, `did_you_mean`, `tier` (`hybrid` when stage 6 answered, else `keyword_only`) and `cache_hit`, plus the log-v2 columns (`log_version = 2`): `search_uuid`, `session_id`, `source`, `page`, `expanded_q` (the alias / synonym variants searched, ` | `-separated) with `alias_hit`, `dym_shown`, `is_capped` (the list reached `search.result_cap`), the per-stage latencies `lat_keyword_ms` / `lat_vector_ms` / `lat_spell_ms` (null on a cache hit or when the stage did not run), `is_suspicious`, `is_duplicate` (the same session, normalized query and page within the last `log.duplicate_seconds`, 120 s) and `is_burst` (the 4th and later identical page-1 rows of one session, or of one query without a session, within 60 s), and `intent_filled` (M51: how many rows the intent fill appended, 0 when none; `db/migrations/2026-12-07_search_logs_intent_filled.sql`). The flags and expansion are stored with a cached answer, so a cache hit logs them too. A failed write (missing table, a rejected value) goes to `error_log` and never fails the search. A table without `did_you_mean`, `tier` or `cache_hit` is back-filled with `ALTER TABLE` on the first write that needs it, falling back to the columns it has.

### 9. Response

```
{ "search_uuid": string, "query": {"raw", "normalized"}, "did_you_mean": ?string, "did_you_mean_applied": bool,
  "count": int, "product_ids": [int…], "cosine_scores"?: [?float…], "debug"?: {…} }
```

`search_uuid` is new per request (also on a cache hit); the storefront echoes it to `POST /events`. `cosine_scores` appears only on hybrid answers. `debug` (token-guarded) adds `{tier, settings, entities, intent, results[]}` (M51: `intent` = `{keys, category_ids, categories, tags, fill_min, filled}` or null; a row may carry `tier: "intent"`, `category_factor` and `hints`) with each id's keyword hit (M53: `solid`, kept by the floor), pin flag and blend detail. `search.php` then adds `products` when `with_details` is true: `ProductDetails` reads `{id, title, url, image, price}` for the returned ids, with `url` / `image` made absolute through `storefront.store_base` / `image_base` when set.

### 10. Cache set

The response (and whether it had a vector) is stored under the stage-2 key with TTL `redis.ttl` (an answer with **no results** lives `redis.ttl_zero`, 300 s, instead: it may be a gap an alias or a reload is about to close; otherwise `redis.ttl_hot` for a query looked up `redis.ttl_hot_threshold`+ times, M33; the counter is bumped by every stage-2 lookup, hit or miss, not by writes), unless it is a **degraded** answer: when a VPS is configured but stage 6 returned `null` (down, slow, failing), the keyword-only answer is **not** cached, so a transient failure never outlives its request. Debug responses are never stored. `POST /reload` flushes every key under `redis.prefix` after a successful swap.

## Components and data

| component | role in `/search` | notes |
| --- | --- | --- |
| **MySQL / MariaDB** | `products` (FULLTEXT over the `normalized_*` columns, `normalized_sku`, `normalized_collapsed`, business signals `stock` / `popularity`, display fields), `search_logs` | the only hard dependency. Table names come from `db.products_table` / `db.search_logs_table` |
| **VPS vector service** | query embedding (bge-m3) and the cosine top-K over its own product vectors | optional; bearer token; reachable only from cPanel; bounded by `vps.timeout_ms` |
| **Redis** | result cache | optional, **off by default** (`redis.enabled`), runs on the VPS LAN (never on cPanel); an in-repo RESP client, no extension |
| **On-disk bundle** (`paths.data`) | `aliases.json` and `synonyms.json` (variants), `spellcheck.txt` (did-you-mean) | `keymap.json` is built into the bundle but the runtime layout is the in-code `Keymap`. the bundle carries no vectors since M42 (`/search` has not read them since M18): the cosine is computed VPS-side from the VPS's own vectors |
| **Config** (`App\Config::load`) | every knob above | code defaults + the deployer's `config.php` overrides, see below |
| **Analytics** (M31) | not part of `/search`: the panel's analytics page reads `search_logs` afterwards | admin login (M39), read-only, `?window=`, `?format=json` ([SEARCH-API.md](SEARCH-API.md#analytics)) |

## Degradation ladder

| failure | what `/search` does |
| --- | --- |
| VPS not configured, down, slow or failing | keyword-only answer (`tier = keyword_only`, no `cosine_scores`), reason in `error_log`; not cached |
| Redis down, slow or returns junk | treated as a miss: recompute; the answer is still returned (a failed `set` is ignored, a failed flush is reported by `/reload`) |
| bundle missing or incomplete (`aliases.json` / `synonyms.json` / `spellcheck.txt`) | no alias variants; the speller falls back to the `products` table; keyword search still answers |
| `products` table from before M21 / M13 / M12 / M23 (missing columns) | the keyword tier searches without those fields; no error |
| `search_logs` from before M21 / M26 (missing columns) | the logger adds them or writes the columns it has; a log failure never fails the search |
| `search_logs` / analytics unavailable | `/search` is unaffected; the panel's analytics page answers `500` |
| config problems | tunables fall back to code defaults; a missing `db.dsn` / `db.user` is reported by `config-check` and `/health` `config`, and database errors surface as `500 internal_error` |
| MySQL down | `500 internal_error`: the one failure the service cannot hide (`/health` reports `degraded`, `503`) |

## Configuration

`bootstrap.php` returns `App\Config::load(Config::file())`: the code's defaults (`App\Config::table()`, the single source of truth) deep-merged with the overrides in `config.php` (or the file named by `SEARCH_CONFIG_FILE`) and then, for editable keys, with the admin panel's `storage/settings.json` (M46; missing or broken = no overrides), every known key cast to its type. `search()` and its helpers read keys directly, with no fallback at the use site. Details and every key: [CONFIGURATION.md](CONFIGURATION.md#the-layered-server-config); `php server/tools/config-check.php` and `GET /health` (`config` section) report problems by key path.

## Deployment context (M30)

`server/public/` is the web document root; the app tree sits one level above it and is not web-accessible:

```
~/search-service/server/      app base (SEARCH_APP_BASE, else the parent of public/)
├── bootstrap.php  src/  tools/  db/
├── config.php                deployer overrides: DB credentials, tokens, VPS, redis (never in the zip)
├── data/                     the active bundle (aliases, synonyms, spellcheck, vectors, meta.json)
├── data_incoming/  data_old/ staging for the atomic reload swap, and the previous bundle
└── public/                   served: index.php search.php health.php reload.php admin.php (logs.php, analytics.php redirect)
```

`config.php` and `data/` are outside the served folder, and deny-all `.htaccess` files (`server/`, `data/`, `data_incoming/`) are a second net if the tree is ever misplaced. Layouts and checks: [DEPLOY.md](DEPLOY.md#layout).

## Keeping this in sync

This document describes `SearchController::search()` and the classes it drives (`Keyword`, `VpsClient`, `Ranker`, `Cache`, `Logger`). **When `search()` changes (a stage added, removed or reordered, a new fallback, a new cache rule, a new response field), update this file in the same PR**, and update the knob lists in [CONFIGURATION.md](CONFIGURATION.md) and the behavior notes in [SEARCH-BEHAVIOR.md](SEARCH-BEHAVIOR.md) with it. A stage-by-stage check against the code takes minutes; stale flow docs mislead the next person to debug a ranking.
