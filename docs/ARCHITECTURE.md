# Architecture

Authoritative design, contracts and the milestone plan for implementers live in [`CLAUDE.md`](../CLAUDE.md). This file is the human-readable overview. Search behavior is in [SEARCH-BEHAVIOR.md](SEARCH-BEHAVIOR.md), the data side in [PIPELINE.md](PIPELINE.md), keys in [CONFIGURATION.md](CONFIGURATION.md).

The request path stage by stage, with the component map and degradation ladder: [RUNTIME-FLOW.md](RUNTIME-FLOW.md).

## Overview

Two tiers, degrading gracefully:

- **Tier 1 — keyword (always on, server-side).** MySQL FULLTEXT + Persian
  normalization + typo/keyboard-layout tolerance + "did you mean". Works with
  zero ML and never breaks.
- **Tier 2 — semantic (additive, M18).** cPanel sends the query text
  server-to-server to a small VPS service ([`vps/README.md`](../vps/README.md))
  that embeds it with bge-m3 and returns the top-K `{product_id, score}` by
  cosine over precomputed product vectors; cPanel merges them with the keyword
  hits. If the VPS is not configured, down, slow or failing, Tier 1 still
  answers (and the degradation is logged).

Heavy work (product embedding) runs **offline** on a GPU machine (the
recommended one is a free Colab T4, see [TRAINING-COLAB.md](TRAINING-COLAB.md))
and produces a static index *bundle* for cPanel plus the product vectors for
the VPS (`build.py --vps-out`). **Query embedding happens on the VPS** — never
in the browser and never on cPanel. The cPanel server only serves requests:
keyword search, one bounded HTTP call to the VPS, and the merge.

**Deployment target.** During testing the VPS was an external host, which is why
the cPanel-to-VPS call is framed around a short timeout. The final target is a
self-hosted VM on the owner's own ESXi server on the LAN, well-resourced, so
that call is expected to be fast and reliable there. The safety net stays
regardless: `vps.timeout_ms` (default 600) bounds the call and any
failure serves keyword-only results.

## Repository layout

```
README.md       Short onboarding and the documentation index
INTEGRATION.md  Storefront HTTP contract and reference snippet
CLAUDE.md       Implementation spec for Claude Code (contracts, milestones, workflow)
docs/           Topic documentation (this folder)
db/             SQL schema (products + FULLTEXT, search_logs)
pipeline/       Offline build pipeline (Python 3.11+, GPU or mock)
server/         cPanel runtime (PHP 8.1+, no framework)
vps/            VPS vector service (bge-m3 query embedding + cosine top-K; see vps/README.md)
fixtures/       Shared test fixtures (normalization cases, eval set, parity strings)
```

## The three contracts

Breaking any of these produces silently wrong results; each is enforced by tests
(details in [`CLAUDE.md`](../CLAUDE.md) §3).

1. **Normalization parity.** `pipeline/normalize.py` and `server/src/Normalizer.php`
   produce identical output; both suites run `fixtures/normalization_cases.json`
   (since M23 including the space-collapse cases; version 4: ZWNJ is a space, bidi marks are stripped, `v` / `x` are never numerals). Bump `normalization_version`
   in both when a rule changes.
2. **Model parity.** Product vectors (`pipeline/embed.py`, `--vps-out`) and the
   VPS query embedder use the same model, revision, pooling, prefixes and
   L2-normalization; the VPS `/reload` rejects mismatched vectors.
3. **Bundle compatibility.** `meta.json` carries `{normalization_version, count,
   built_at}` (no vectors, so no model, dim or checksum since M42); `POST /reload`
   rejects a bundle whose `normalization_version` differs from the deployed code or
   whose `count` differs from the staging rows. A pre-M42 bundle that still ships
   `vectors.bin` / `vectors.idx` is also checked on them during the transition.

## Semantic tier (Tier 2)

Tier 2 adds cross-language recall on top of keyword search. It is purely
additive: keyword-only requests are unchanged.

**Query embedding and cosine top-K — on the VPS (M18).** `search.php` POSTs
`{q, limit: search.semantic_top_k, min_score: search.semantic_min_score}` to
`SEARCH_VPS_URL` + `/search-vectors` with the bearer token
(`server/src/VpsClient.php`, curl). The VPS embeds the raw query with bge-m3
and scans every product vector (global brute force, which is what delivers
cross-language recall; ~8 ms for 20k × 1024 there) and returns the neighbours
at or above the floor, best first. cPanel re-applies the floor, drops ids the
`products` table does not hold, and fuses the rest with the keyword hits
(`server/src/Ranker.php`). The whole call is bounded by
`vps.timeout_ms` (default 600, connect included). Unreachable, timed
out, non-`200` or malformed: the request is answered keyword-only, logs
`search: semantic tier unavailable (<reason>); served keyword-only results` to
the PHP error log, and writes `had_vector = 0` in `search_logs`. Nothing about
the VPS is visible to browsers. Contract details: INTEGRATION.md, "Semantic
tier: cPanel to VPS".

**Relevance floor.** The nearest vectors of a query with no relevant product
are still unrelated items (on the real catalog, "ball bearing" returned case
fans). Neighbours with cosine below `search.semantic_min_score` are dropped,
and a query with no keyword hit and nothing above the floor returns an empty
result instead of `limit` far neighbours. The default is **0.4, on bge-m3's
scale** (M18): e5's old 0.82 would drop nearly every bge-m3 neighbour, and a
`config.php` written before M18 still says 0.82, so change it there when
turning the VPS on. 0.4 is a starting point that **needs tuning on the real
catalog** (eval harness + search logs): on the 6-product fixture, right
one-word hits scored 0.42–0.49 and wrong ones up to 0.43, so no floor
separates short queries. One-word precision comes from the keyword tier (all
terms, aliases, synonyms) blended with the cosine (below); the floor mainly
keeps far neighbours out. Hybrid responses carry `cosine_scores`
(`null` for a product the VPS did not return) so the test page can show each
result's similarity while tuning.

**Reader tolerance.** A semantic hit whose `product_id` is missing from the
`products` table (e.g. VPS vectors reloaded before the cPanel catalog) is
dropped rather than surfaced, and products the VPS has no vector for remain
keyword-only — so updating one host before the other degrades instead of
breaking. Update the cPanel catalog and the VPS vectors from the same export.

The hybrid ranking itself (blend, floor, boosts) is in [SEARCH-BEHAVIOR.md](SEARCH-BEHAVIOR.md#hybrid-ranking).

## Development

```bash
# PHP (server)
COMPOSER_ALLOW_SUPERUSER=1 composer install
vendor/bin/phpcs        # PSR-12
vendor/bin/phpunit      # server tests

# Python (pipeline)
pip install -r pipeline/requirements-dev.txt
ruff check pipeline     # lint
pytest                  # pipeline tests
```

CI (`.github/workflows/ci.yml`) runs the same checks on every pull request.

### Running the database-backed tests

Keyword/FULLTEXT tests need a real MySQL/MariaDB (FULLTEXT is engine-specific).
They read the connection from `SEARCH_TEST_DB_*`; when unset they **skip**
locally, but **fail under CI** (where a MariaDB service is always provided) so a
missing database can never hide a green build.

```bash
docker run -d --name search-mariadb \
  -e MARIADB_ROOT_PASSWORD=root -e MARIADB_DATABASE=search_test \
  -p 3306:3306 mariadb:11.4

export SEARCH_TEST_DB_DSN="mysql:host=127.0.0.1;port=3306;dbname=search_test;charset=utf8mb4"
export SEARCH_TEST_DB_USER=root SEARCH_TEST_DB_PASSWORD=root
vendor/bin/phpunit
```

## Milestone status

- [x] **M0** — Scaffold: structure, `.gitignore`, CI, config examples, README.
- [x] **M1** — Keyword backbone (schema, loader, FULLTEXT + LIKE fallback, `/health`).
- [x] **M2** — Persian normalization (parity), typo/keymap tolerance, "did you mean", logging, `POST /search`.
- [x] **M3** — Offline pipeline (`build.py`, `embed.py` mock+real), bundle + `meta.json`, atomic `POST /reload`.
- [x] **M4** — Semantic tier: browser query embedder, cosine top-K + caching, RRF hybrid + business boosts, `/search` vector path, latency guard, eval harness (browser embedder and PHP cosine replaced by the VPS in M18).
- [x] **M5** — Integration + docs: `INTEGRATION.md` (HTTP contract, storefront reference, model self-hosting), operator runbook, Go-Live checklist.
- [ ] **M6** — Follow-up: "did you mean" served from the bundle's `spellcheck.txt` (cached per worker + APCu, refreshed on `/reload`); zero-result latency guard.
- [ ] **M8** — Search test page (`server/public/test.html`), opt-in `with_details` on `/search`, `fetch_web_model.py` for self-hosted browser assets.
- [ ] **M9** — Relevance tuning: semantic cosine floor (empty result instead of far neighbours), keyword-first hybrid fusion, frequency-gated "did you mean" from high-signal fields, cosine score + "no results" state on the test page.
- [ ] **M10** — Keyword relevance by field: title vs description scored separately (configurable weights), title phrase bonus, title matches always above description-only matches (also in the hybrid merge); keyword latency guard.
- [ ] **M11** — Keyword index covers only the first `desc_index_chars` of each description (requires a rebuild); with semantic results, description-only keyword hits below the semantic floor are dropped.
- [ ] **M12** — SKU search (exact/prefix SKU matches ranked first, SKU in the title-weighted text), `accept_status = '0'` export filter, one-command `release.py` (+ `release.bat`) producing `release.zip`, and `reload.php?load=1` loading the staging table in PHP before the atomic swap.
- [ ] **M13** — Specs field: product attributes and PHP-serialized `feature` titles in a FULLTEXT-indexed `normalized_specs` column (`spec_weight`, ranked between title and description-only matches, also in hybrid mode), and in the embedded passage within `SEARCH_PASSAGE_CHAR_LIMIT`.
- [ ] **M14** — Self-contained release (browser model included by default, `--no-model` for routine updates, `db/schema.sql` packed) and a web installer, `public/install.php`: validates the form, tests the DB connection, creates the schema, writes `config.php` (never overwriting one), loads the staged catalog, then refuses to run again. `store_base` / `image_base` config for absolute `with_details` links.
- [ ] **M15** — Name / alias / form matching: standalone Roman numerals → digits (normalization version 3), query-side expansion from `synonyms.json` and an owner-maintained `aliases.json` (whole terms, title-only variants), `desc_index_chars` default 800.
- [ ] **M14.1** — `release.py` downloads the browser assets itself when `client/` lacks them (cached; `--no-model` skips), so one command builds a complete release. `desc_index_chars` leaves the installer and server config and becomes `release.py --desc-index-chars`.
- [ ] **M15.1** — `normalization_version` in `config.php` (and the installer prefill) defaults to the code's `Normalizer::VERSION`, and the pipeline always stamps its own `NORMALIZATION_VERSION`, so a rules bump reloads with no config edit.
- [ ] **M17** — VPS vector service (`vps/`): bge-m3 (ONNX, CPU) query embedding, `POST /search-vectors` global cosine top-K with a score floor, token auth, validated atomic `POST /reload`, `GET /health`, `setup.sh` + systemd; `build.py` / `release.py --vps-out` produce its bge-m3 product vectors.
- [ ] **M16** — Multi-word queries require every word across title, specs and description (per alias variant), ranked title band, spec band (no title match), description-only, then score; best-partial fallback when nothing holds every word; semantic neighbours not appended to all-words hits (`search.require_all_terms`, default on).
- [ ] **M18** — Semantic tier from the VPS: `/search` POSTs the query server-to-server to the VPS `/search-vectors` (`SEARCH_VPS_URL` / `_TOKEN` / `_TIMEOUT_MS`, `min_score` = the cPanel floor, now 0.4 for bge-m3), RRF-merges the neighbours as before, and falls back to logged keyword-only results when the VPS is off, down, slow or failing. The browser model is gone (`client/`, `fetch_web_model.py`, the model in `release.zip`, `q_vector`); the test page and storefront snippet send only `{q}`.
- [ ] **M20** — Blended hybrid ranking: relevance = keyword_weight × keyword_norm + semantic_weight × semantic_norm with a combined floor (`search.keyword_weight` / `_SEMANTIC_WEIGHT` / `_MIN_RELEVANCE`); replaces the keyword-first tiers, RRF and the description-only gate. Server-only.
- [ ] **M21** — Catalog tags (`oc_tag` / `oc_product_tag`, exported as `tags`) end to end: `normalized_tags` in the FULLTEXT index (weighted just below the title) and the embedding passage, learned by "did you mean"; brand and category as searched fields (`normalized_brand`, `normalized_category`) with config-driven weights; brand / category / tag-phrase ranking boosts after the floor; `search_logs` gains `did_you_mean` and `tier`; read-only token-protected `logs.php` (recent, zero-result, slowest); token-guarded `debug` score breakdown on `/search`; `release.py` also builds the VPS vectors and prints the deploy commands for both hosts. `normalization_version`, model and dim unchanged.
- [ ] **M23** — Recall: collapsed names (`normalized_collapsed`, `Normalizer::collapse` / `normalize.collapse` with a shared parity fixture; a schema change, rebuild + reload) so `farcry` = `far cry` = `Far Cry`, `dualsense` = `dual sense`; soft AND (full-coverage hits first, partial-coverage top-up when fewer than `search.soft_and_min_results`, penalized, server-only); alias variants matched in title, tags, brand, category and specs (FULLTEXT-sized tokens) and an all-terms-swapped variant for multi-alias queries; eval cases (negative queries supported).
- [ ] **M22** — Offline build: `pipeline/db_export.py` exports the catalog straight from the OpenCart DB (server-side cursor, MariaDB `max_statement_time`, this shop's single-language / `meta_title` query) as the recommended step 1, phpMyAdmin CSV demoted to a warned fallback, plus a low-row-count guard in `build.py`; `RealEmbedder` picks cuda/cpu, fp16 on GPU, a configurable batch size and shows progress (`SEARCH_EMBED_*`, [PIPELINE.md](PIPELINE.md#where-to-build-gpu) and [TRAINING-COLAB.md](TRAINING-COLAB.md)); `db_export.py` stays Python 3.6-compatible (it runs on the cPanel server); `release.py` built the unread cPanel `vectors.bin` with the mock embedder (`SEARCH_BUNDLE_EMBEDDER`; removed in M42). No contract, model, dim or normalization change.
- [ ] **M24** — Documentation restructure: the README is a short onboarding with a documentation index; the technical detail lives in `docs/` (this folder), including the new Colab rebuild / retrain runbook `TRAINING-COLAB.md`. Docs only, no behavior change.
- [ ] **M25** — Offline alias generator: `pipeline/gen_aliases.py` asks an OpenAI-compatible LLM for the Persian spellings of the catalog's English brand / title names, writes candidates for human review and `--merge`s the reviewed ones into `aliases.json` ([ALIASES.md](ALIASES.md)). Prep-time only; the search path is unchanged.
- [ ] **M26** — Optional Redis result cache for `/search` (`Cache.php`, `RedisClient.php`, config `redis`, `vps/setup.sh --redis`): off by default, any Redis error is a miss, `/reload` flushes it, `search_logs.cache_hit`. Redis runs on the VPS; cPanel runs only the in-repo RESP client.
- [ ] **M34** — Keyword→category intent boosting: an owner-curated `intent_map.json` (bundle file, keys checked normalized at build) maps an intent word to category / tag names; `IntentMap` resolves it per query and the Ranker feeds the names into the existing category / tag match boosts. No new ranking stage or knob; `search.intent_max_terms` ([SEARCH-BEHAVIOR.md](SEARCH-BEHAVIOR.md#intent-map)).

## Contributing

- One PR per milestone, in order; each ships with tests and passes CI.
- Never commit or push to `main`/`master`; never merge your own PR.
- Conventional Commits; PSR-12 (PHP) and ruff-clean (Python); English only.

See `CLAUDE.md` §9–§11 for the full workflow and coding standards.
- [ ] **M28** — Facet queries: a spec-only query term held by at least `search.facet_min_products` products' specs (a genre / feature value, e.g. "شوتر") counts as solid, so its hits skip the relevance floor; rarer spec mentions stay weak. Query-time count, server-only, no rebuild.
- [ ] **M29** — Config layering + doctor: `App\Config` owns the schema, types and every default; `config.php` holds only overrides (deep-merged over them), so code reads keys without a fallback. `App\ConfigDoctor`, `server/tools/config-check.php` and the `/health` `config` section report missing required keys, bad types, unknown keys and half-configured features by key path only. No search behavior change.
- [ ] **M30** — cPanel deployment layout: `server/public/` is the document root and a child of `server/`; `public/app_base.php` resolves the app base (`SEARCH_APP_BASE` else the parent of `public/`); deny-all `.htaccess` safety nets and `public/.htaccess`; documented in [DEPLOY.md](DEPLOY.md#layout).
- [ ] **M39** — Admin panel shell: login (`admin.username` / `admin.password_hash`), own session, throttling, CSRF, `admin_audit`, status page, analytics and logs behind the login (`docs/ADMIN.md`).
- [ ] **M31** — Search analytics: `App\Analytics` / `analytics.php` (read-only aggregates over `search_logs`, `logs.token`, `?format=json`), the `idx_ts_result` index; see [SEARCH-API.md](SEARCH-API.md#analytics).
- [ ] **M35** — Analytics dashboard v2: `Analytics` gains `zeroRateTrend`, `latencyTrend`, `hourlyHeatmap`, `queryLengthDistribution`, `topBrandsCategories` and `repeatQueryRate` (the data layer stays the only source of numbers); `AnalyticsPage` becomes a shell with a hand-rolled SVG dashboard (no third-party request, CSP nonce) that polls `?format=json` every `logs.refresh_seconds`; the JSON is additive. See [SEARCH-API.md](SEARCH-API.md#analytics).
- [ ] **M36** — Search-log export + zero-result loop: `server/tools/logs-export.php` (CLI, `App\LogsExport`: raw or `--grouped` rows, windows, `--zero-only`, CSV / JSON, never under the web root, no `customer_id`), `gen_aliases.py --queries-file` (the grouped export in, alias candidates out), documented end to end in [ALIASES.md](ALIASES.md#the-zero-result-loop-m36).
- [ ] **M37** — Search fixes round: normalization version 4 (ZWNJ is a space, bidi marks stripped, `v` / `x` never numerals, `ii`-`ix` only after a word); `QueryPrep` (entity decode, query cap, SQL-probe refusal); the result-cache key carries the alias / synonym content hash and empty answers live `redis.ttl_zero`; "did you mean" quality (transposition first, blocklist, first-letter and dropped-letter rules, title / brand / tag + alias dictionary, owner spacing aliases first); the keyboard-layout fix only for plain words with a title match; `search_logs` v2 (`db/migrations/2026-10-24_search_logs_v2.sql`: uuid, session, source, stage latencies, alias / suggestion / cap / probe / repeat flags) and `search_events` (`POST /events`); `AnalyticsInsights` (unique, engagement, cold latency, tier timeline, alias candidates, silent failures, demand gap, trending, `compare=1`) beside the older analytics keys.
- [ ] **M32** — `docs/RUNTIME-FLOW.md`: the actual `POST /search` pipeline (cache, keyword, did-you-mean, VPS, hybrid ranking, log) with the component map and degradation ladder. Docs only; keep it in sync with `SearchController::search()`.
- [ ] **M42** — Drop the cPanel vectors + panel polish: the bundle loses `vectors.bin` / `vectors.idx` (`release.zip` about a sixth of its size); `/reload` checks the normalization version and `meta.count` against the staging rows (a pre-M42 bundle keeps its old checks); `model.name` / `revision` / `dim` leave `App\Config` (listed in `Config::deprecated()`); the model and dimension rows leave the status, ops and install pages. Panel: content fills the window up to about 1600 px, consistent tables, a centered login box, aliases paginated server-side with a search across all groups, and the logs page with whitelisted server-side sorting, rows per page and a keyword search, all in the query string.
- [ ] **M44** — Query understanding + evaluation: no substring `LIKE` relevance path (a short number joins the word before it, any other short token is a whole word of the title / tags); `token_df.json` (IDF token weights, generic tokens, `search.stopwords`); `entities.json` + `QueryEntities` (brand / platform boost and demotion through the owner's aliases, `brand_unmatched`); the speller keeps a model name's digits; `tools/eval/run_eval.php` (success@k, MRR, nDCG@k, compare; [EVALUATION.md](EVALUATION.md)); analytics: silent failures with the first result's title and unmatched brands. Config changes in [CHANGELOG.md](CHANGELOG.md).
- [ ] **M46** — Settings page: `?p=settings` in the admin panel views and changes the server configuration. A third config layer, `storage/settings.json` (code defaults < `config.php` < `settings.json`), read by `App\Config` on every request and written only by the panel; keys are classed hidden / read-only / editable (`Config::editability()`), each editable key has a range, help line and unit (`SettingRules`, `AdminStrings`), `SettingsValidator` checks types, ranges and cross-key conflicts (errors block, warnings need a confirm), `SettingsStore` writes atomically with a version hash and backups (history + restore), audited. `config.php` is never rewritten. Config changes in [CHANGELOG.md](CHANGELOG.md).
- [ ] **M52** — Category intent from the query embedding (off by default) + VPS latency: per-category centroids beside the VPS vectors (no extra embedding pass), `categories` (top 3) in `/search-vectors`, a confident nearest category joins the query's intent (`search.category_intent_*`, debug / tester `category_intent`); a query-vector LRU on the VPS, ONNX threads on every allowed CPU, embed vs total time and query-cache hits on the panel's VPS page. Config changes in [CHANGELOG.md](CHANGELOG.md); upgrade in [DEPLOY.md](DEPLOY.md#upgrading-to-m52).
- [ ] **M53** — Production fixes: a hit holding every required word in its names or enrichment hints is solid (the hybrid floor dropped hint-only hits such as `کامیونی` against English titles); the warm-up cron line names the real `tools/warm-cache.php` and a PHP placeholder, and a request queued behind a running warm-up no longer warns that cron is down; `db_export.py` exports `category_pairs` (one `GROUP_CONCAT` of id / name / parent) so category ids and names always pair, `categories.json` carries the parent and the panel labels categories sharing a name `name (parent)`. No config change; upgrade in [DEPLOY.md](DEPLOY.md#upgrading-to-m53).
- [ ] **M43** — Off-topic hygiene and tweaks: the VPS gets the normalized query; cart / order tracking removed; "did you mean" distance 1 (2 only for long Latin tokens); `search.tail_cap` and `semantic_top_k` 100; latency target 800 ms (`vps.timeout_ms` 600); stable zero-rate trend (unique searches, moving average, low-confidence / partial marks); `search.synonym_blocklist`; letter + digit variants; masked personal-data queries in `search_logs`. Config changes in [CHANGELOG.md](CHANGELOG.md).
