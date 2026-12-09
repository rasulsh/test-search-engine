# CLAUDE.md — Search Service Implementation Guide

Instructions for Claude Code to implement this project end to end. Read this file
fully before writing any code. Follow it as the single source of truth. When a
detail is missing, choose the simplest option consistent with the constraints
below and note it in the PR description — do not add scope.

---

## 1. What this is

A standalone product-search service for an OpenCart 2.0.3.1 storefront
(~20,000 bilingual Persian/English products). Two-tier search:

- **Tier 1 — keyword (always on, server-side):** MySQL FULLTEXT + Persian
  normalization + typo tolerance + keyboard-layout tolerance + "did you mean".
  This tier must work with zero ML and never breaks.
- **Tier 2 — semantic (additive enhancement):** cosine similarity over
  precomputed product vectors, served by a separate **VPS vector service**
  (`vps/`, bge-m3). If Tier 2 is unavailable, Tier 1 still answers.

Heavy processing (product embedding) runs **offline** on the developer's GPU
machine. The **cPanel** server only serves requests: keyword search, one
server-to-server HTTP call to the VPS (token-authenticated, bounded by a short
timeout), and the hybrid merge. **Query embedding happens on the VPS** — not in
the browser (no model is shipped to shoppers since M18) and never on cPanel:
the cPanel server never runs an embedding model. The VPS holds the query model
and the product vectors, returns `[{product_id, score}]` for a query text, and
is reachable only from cPanel. If the VPS is not configured, unreachable, slow
or failing, `/search` returns keyword-only results and logs the degradation.
Since M26 an **optional Redis result cache** (on the VPS, never on cPanel) can answer
repeated identical queries; cPanel only runs a tiny in-repo client, and any Redis
problem is just a cache miss.

### Hard constraints (do not violate)
- Target host is **cPanel shared hosting** (PHP 8.x + LiteSpeed + MariaDB) under
  CloudLinux LVE limits. **No long-running daemons, no root, no background
  services.** Therefore: **no Meilisearch, no Qdrant, no Redis, no Elasticsearch,
  no Python service on the cPanel server.** (The VPS vector service and, since
  M26, the optional Redis result cache are on a separate host, not part of the
  cPanel deployment; cPanel only holds the PHP client code, no extension or
  Composer package.)
- Search latency target: **under 800 ms** server-side per request (a documented target; the runtime does
  not enforce it, and the CI guards keep their own 200 ms regression bar).
- The server runs **plain PHP, no framework** (no Laravel/Symfony). A tiny
  front controller only. Runtime must have **zero Composer runtime
  dependencies**; Composer is dev-only (tests, lint).
- Everything the server needs is static data produced offline (an index
  "bundle") plus MySQL rows.

### Out of scope (do NOT build now)
- Admin panel / product-management UI (deferred).
- OpenCart core changes. The storefront integration is a separate OC module in
  another repo; here you deliver only a documented HTTP contract and a reference
  storefront snippet (query text only, no browser model).
- Any ANN engine, vector daemon, or GPU dependency on the server.

---

## 2. Repository structure

Keep it shallow. Small, single-purpose files. No deep trees, no speculative
abstraction layers.

```
.
├── CLAUDE.md
├── README.md                     # short onboarding + the documentation index
├── INTEGRATION.md                # HTTP contract + storefront wiring
├── docs/                         # topic docs (flat), M24
│   ├── ARCHITECTURE.md           # tiers, layout, contracts, semantic tier, dev, milestones
│   ├── CONFIGURATION.md          # every config key (server, pipeline, export, VPS)
│   ├── PIPELINE.md               # offline build, bundle, data model, db_export
│   ├── SEARCH-BEHAVIOR.md        # matching, ranking, aliases, soft AND, hybrid blend
│   ├── RUNTIME-FLOW.md           # POST /search stage by stage, components, degradation (M32)
│   ├── TRAINING-COLAB.md         # rebuild / retrain runbook on Google Colab
│   ├── DEPLOY.md                 # deploy, updates, upgrades, rollback, go-live checklist
│   ├── CHANGELOG.md              # config changes per milestone (M40): added / removed / renamed / re-defaulted keys
│   ├── ADMIN.md                  # the admin panel (M39): setup, security model, pages
│   ├── EVALUATION.md             # golden-set evaluation: tools/eval/run_eval.php (M44)
│   ├── INTENT-MAP-TODO.md        # intent-map candidates the owner maps to real categories / tags (M44)
│   └── SEARCH-API.md             # endpoints, logs, debug, eval harness, test page
├── tools/eval/                   # run_eval.php + golden.sample.csv: golden-set evaluation (M44)
├── .gitignore
├── .github/workflows/ci.yml
├── db/
│   ├── schema.sql                # products (+FULLTEXT), search_logs, search_events
│   └── migrations/               # idempotent one-off SQL with a rollback section (M37)
├── pipeline/                     # OFFLINE, developer GPU machine (Python 3.11+)
│   ├── build.py                  # orchestrator: SQL in -> bundle out
│   ├── normalize.py              # Persian normalization (canonical rules)
│   ├── embed.py                  # loads model, embeds products (GPU or mock)
│   ├── keyword.py                # builds synonyms + spellcheck dict from catalog
│   ├── enrich.py                 # LLM shopper keywords per product -> cache -> build --enrich (M51)
│   ├── gen_intents.py            # LLM intent-map candidates for the panel's import box (M51)
│   ├── config.py
│   ├── requirements.txt
│   └── tests/
├── server/                       # cPanel (PHP 8.x, no framework)
│   ├── public/
│   │   ├── app_base.php          # app base: SEARCH_APP_BASE else parent of public/ (M30)
│   │   ├── .htaccess             # re-opens public/, dotfile deny, headers, routes (M30)
│   │   ├── index.php             # front controller / router
│   │   ├── search.php            # POST /search
│   │   ├── health.php            # GET /health
│   │   ├── reload.php            # POST /reload (token-protected, atomic swap)
│   │   ├── events.php            # POST /events (M37: click / dym_click by search_uuid; cart and order dropped in M43)
│   │   ├── admin.php             # the admin panel (M39): login, status, analytics, logs, audit, help (?p=)
│   │   ├── logs.php              # redirect to admin.php?p=logs (M39; was the token page of M21)
│   │   └── analytics.php         # redirect to admin.php?p=analytics (M39; was the token page of M31)
│   ├── src/
│   │   ├── Normalizer.php         # MUST mirror pipeline/normalize.py exactly
│   │   ├── Keyword.php            # FULLTEXT + fuzzy + keymap + did-you-mean
│   ├── TokenStats.php         # token_df.json: IDF weights, generic tokens, stopwords (M44)
│   ├── QueryEntities.php      # brand / platform recognition through the owner's aliases (M44)
│   ├── GoldenEval.php         # success@k / MRR / nDCG@k / compare for tools/eval (M44)
│   │   ├── VpsClient.php          # server-to-server call to the VPS /search-vectors
│   │   ├── Cache.php              # optional Redis result cache for /search (M26)
│   │   ├── RedisClient.php        # minimal in-repo RESP client for Cache (no Composer package)
│   │   ├── Ranker.php             # hybrid merge + business ranking
│   │   ├── IntentMap.php          # intent word -> category ids / names / tags, bundle + panel file (M34, M51)
│   │   ├── IntentStore.php        # storage/intent_map.json: lock, version, backups (M51)
│   │   ├── AdminIntents.php / AdminIntentsViews.php  # the intent map page ?p=intents (M51)
│   │   ├── QueryPrep.php          # entity decode, query cap, SQL-probe refusal (M37)
│   │   ├── Events.php             # search_events writer for events.php (M37)
│   │   ├── Logger.php             # search logs (incl. did_you_mean, tier; v2 columns, M37)
│   │   ├── LogsPage.php           # read-only search_logs query for the panel's logs page (M21, M39)
│   │   ├── AdminAuth.php          # session, throttling, CSRF, HTTPS / address rules (M39)
│   │   ├── Audit.php              # admin_audit trail (M39)
│   │   ├── AdminStatus.php        # status page data, short-timeout VPS / Redis probes (M39)
│   │   ├── AdminPage.php / .css / .js  # panel shell: RTL, side nav, theme toggle (M39)
│   │   ├── AdminViews.php         # panel page bodies (M39)
│   │   ├── AdminOps.php           # the operations page's actions: reload / rollback / cache flush / VPS reload (M40)
│   │   ├── AdminOpsViews.php      # the operations page body (M40)
│   │   ├── ConfigReport.php       # effective-configuration table: value, source, doctor notes, secrets masked (M40)
│   │   ├── AdminStrings.php       # every Persian string and help text of the panel (M39)
│   │   ├── WarmQueue.php          # warm-up flag, status file and lock shared by the panel and warm-cache.php (M49)
│   │   ├── VpsCallLog.php         # one vps_calls row per PHP -> VPS call; never throws, purges by retention (M47)
│   │   ├── VpsCallReport.php      # read-only queries of the panel's VPS page + CSV rows (M47)
│   │   ├── AdminVps.php / AdminVpsViews.php  # "Probe now" and the VPS page (M47)
│   │   ├── Db.php                 # thin PDO wrapper
│   │   ├── Config.php             # config schema + every default; load() merges config.php overrides (M29)
│   │   ├── ConfigDoctor.php       # checks config.php against the schema (M29)
│   │   ├── Analytics.php          # read-only search_logs aggregates (M31)
│   │   ├── AnalyticsInsights.php  # log-v2 metrics: engagement, alias candidates, compare, ... (M37)
│   │   ├── AnalyticsStrings.php   # M38: every Persian UI string + help text of the dashboard
│   │   ├── AnalyticsPage.php      # dashboard content for the panel's analytics page (M31, v2 in M35)
│   │   ├── AnalyticsPage.js       # M35: client-side SVG dashboard + refresh (no third-party code)
│   │   └── AnalyticsPage.css      # M35: dashboard styles (light / dark)
│   ├── config.php                # deployer overrides only (gitignored); config.example.php committed; never rewritten by code
│   ├── storage/settings.json     # panel overrides (M46, gitignored): written only by the admin settings page
│   ├── tools/config-check.php    # config doctor CLI (M29): exits non-zero on an ERROR
│   ├── tools/admin-password.php  # prompts for a password, prints the admin.password_hash (M39)
│   ├── tools/_php-guard.php      # every tools/*.php requires it first: clear message on PHP < 8.1 (M40)
│   ├── tools/logs-export.php     # search_logs -> CSV / JSON CLI for the zero-result loop (M36)
│   ├── tools/vps-probe.php       # GET /health to the VPS, recorded in vps_calls; a 1-minute cron (M47)
│   ├── tools/warm-cache.php      # pre-fills the Redis result cache for the top queries; --if-pending is the cron mode (M48, M49)
│   ├── data/                      # active bundle (gitignored)
│   └── tests/
├── vps/                          # VPS vector service (Python): query embedding + cosine top-K
└── fixtures/
    ├── products.sample.sql       # tiny catalog for tests
    ├── normalization_cases.json  # shared parity fixture (both test suites read it)
    └── eval_queries.json         # labeled queries for precision/recall
```

---

## 3. The three hard contracts

Breaking any of these produces silently wrong results. Enforce each with a test.

1. **Normalization parity.** `pipeline/normalize.py` and
   `server/src/Normalizer.php` must produce identical output for the same input
   (ZWNJ/half-space, ی/ک unification, digit folding, diacritic removal, model-name
   canonicalization, whitespace). Both test suites load
   `fixtures/normalization_cases.json` and assert equality. Bump
   `normalization_version` in both when rules change.
2. **Model parity.** `pipeline/embed.py` (product vectors, `--vps-out`) and
   the VPS query embedder (`vps/search_vectors/embedder.py`) must use the same
   model, revision, pooling, prefixes, and L2-normalization. Vectors from
   different models are not comparable; the VPS `/reload` rejects mismatched
   vectors.
3. **Bundle compatibility.** `meta.json` carries `{normalization_version,
   count, built_at}` (since M42 the cPanel bundle has no vectors, so no model,
   dim or checksum). `POST /reload` must reject a bundle whose
   `normalization_version` does not match the deployed code
   (`model.normalization_version`) or whose `count` differs from the rows
   loaded into the staging table. A bundle of the old shape (with
   `vectors.bin` / `vectors.idx`, accepted during the transition) is also
   checked on its index lines, `vectors.bin` size (`count × meta.dim × 4`) and
   checksum. The VPS vectors have their own `meta.json` (contract 2).

---

## 4. Data contract (the bundle)

`pipeline/build.py` outputs a directory the server consumes:

- `products.load.sql` — INSERT/REPLACE rows for the `products` table (normalized
  title/desc/specs/tags + brand, category, model, price, stock, url, image,
  popularity, plus `normalized_collapsed` since M23). Tags (M21) are the store's `oc_tag` names via `oc_product_tag`
  (export column `tags`); tags, brand and category are FULLTEXT-searched fields
  with their own weights.
- `synonyms.json`, `spellcheck.txt`, `keymap.json`, `intent_map.json`. The owner's aliases are not in the bundle since
  M41: they live in `server/storage/aliases.json`, edited in the admin panel.
- `meta.json` — `{normalization_version, count, built_at}`, see contract 3.

The cPanel bundle carries no vectors since M42: the VPS serves Tier 2 from its
own vectors (`build.py --vps-out`, a different artifact: `vectors.bin` +
`vectors.idx` + `meta.json` with the VPS model's `{model, revision, dim,
pooling, prefixes, checksum}`, which the VPS `/reload` checks, contract 2).
During the transition `/reload` still accepts a bundle that ships the old
`vectors.bin` / `vectors.idx` and runs the old size / checksum / index checks
on them.

---

## 5. Runtime flow (`POST /search`)

Request: `{ "q": string, "customer_id"?: string, "limit"?: int }` (a legacy
`q_vector` is ignored).

1. Normalize `q` (Normalizer.php).
2. Keyboard-layout fix + spell-correct -> keyword query; compute "did you mean".
3. Tier 1: FULLTEXT search -> candidates with keyword scores.
4. Tier 2 (only if the VPS is configured): POST the query text to the VPS
   `/search-vectors` (token + timeout), which embeds it and returns the global
   cosine top-K `[{product_id, score}]` (brute force over all product vectors,
   which is what delivers cross-language recall). Apply the relevance floor
   (`semantic_min_score`, sent as `min_score` and re-applied). Do NOT
   introduce a daemon or external engine on cPanel.
5. Ranker.php: hybrid merge (keyword + semantic) + business ranking
   (stock, popularity) + small match boosts after the floor (brand, category,
   tag phrase; M21, all config-driven).
6. Logger.php: write one row to `search_logs`
   (ts, raw_q, normalized_q, had_vector, result_count, top_ids, customer_id,
   latency_ms, did_you_mean, tier). A log failure never fails the search.
   `debug=1` (token-guarded) returns the per-result score breakdown, never
   logged; the admin panel's logs page (login-guarded, read-only, since M39) shows the log.
7. Return ordered `product_id`s + the "did you mean" suggestion.

If the VPS is not configured, unreachable, times out or errors, return Tier 1
results (keyword-only) and log the degradation. Never error the whole request
because Tier 2 is unavailable.

---

## 6. Update / deploy flow (documented in docs/DEPLOY.md, not automated on server)

1. Export products from OpenCart DB to `export.sql`.
2. `python pipeline/build.py --sql export.sql --out ./bundle`
3. Upload `./bundle` to `server/data_incoming/`; load `products.load.sql` into a
   `products_new` staging table.
4. `POST /reload` with the token: validate `meta.json`; then swap atomically —
   `rename(data_incoming -> data)` and
   `RENAME TABLE products TO products_old, products_new TO products`.
   A rebuild must never serve a half-updated index. Keep the previous version for
   one-step rollback.

---

## 7. Tech + config

- Server: PHP 8.1+, PDO/MySQLi, no framework. Dev-only: PHPUnit, php-cs-fixer or
  PHP_CodeSniffer (PSR-12).
- Pipeline: Python 3.11+, `sentence-transformers`/`transformers`, `numpy`. Real
  embedding needs a GPU; tests use a deterministic **mock embedder** (config
  `EMBEDDER=mock|real`) so CI needs no GPU or model download.
- VPS vector service: Python 3.11+, FastAPI, ONNX Runtime (CPU), numpy; one
  worker under systemd on a 2–4 GB VPS (`vps/README.md`). It embeds queries
  and runs the cosine top-K. No model runs in the browser.
- cPanel reaches the VPS with PHP curl: `SEARCH_VPS_URL`, `SEARCH_VPS_TOKEN`,
  `vps.timeout_ms` (small, default 600). Empty URL = keyword-only.
- Semantic model: `BAAI/bge-m3` (dim 1024), configured in `pipeline/config.py`
  (`SEARCH_VPS_MODEL*`) and on the VPS (`VPS_MODEL*`); it is pending a
  Persian-quality test and may change. The cosine floor
  (`search.semantic_min_score`, default 0.4 for bge-m3) needs real-catalog
  tuning; one-word precision comes from the keyword tier blended with the cosine (M20), not the
  floor. cPanel has no model since M42 (no `model.name` / `dim`
  config): the bundle's `meta.json` carries the normalization version only.
  Never hardcode models, dims, or thresholds; read them from config.
- Config: defaults live in `App\Config`, `config.php` holds only overrides (secrets from
  env inside it); commit `config.example.php` and `.env.example`. Never commit
  secrets, `data/`, bundles, or model files.

---

## 8. Testing requirements

Every PR ships with tests and passes CI. No PR merges with failing or missing
tests for the code it adds.

- **Pipeline (pytest):** SQL parsing on the sample fixture; normalization units;
  bundle format (dim, count, L2-normalization) with the mock embedder;
  determinism.
- **Server (PHPUnit):** Normalizer; Keyword (against a seeded test DB from
  `db/schema.sql` + `fixtures/products.sample.sql`); the VPS client and the
  `/search` merge against a mocked VPS (success, floor, VPS down / slow /
  failing -> keyword-only); Ranker merge; `/search` and `/health`; `/reload`
  atomicity and meta-mismatch rejection.
- **Parity test (both suites):** load `fixtures/normalization_cases.json`, assert
  Python and PHP normalization outputs are identical.
- **Latency guard:** synthesize `20000 × dim` vectors and assert the VPS cosine
  top-K completes under a fixed threshold (`vps/tests/test_store.py`), and
  assert that a slow or dead VPS costs `/search` no more than its timeout.
  CI hardware differs from cPanel and the VPS — treat these as regression
  guards, not absolute SLAs, and note the measured numbers in the PR.
- **Eval harness:** a script that runs `fixtures/eval_queries.json` (labeled
  query -> expected product_ids) and reports precision@k / recall@k, so search
  changes are measurable. Seed small; it will grow from real logs.

---

## 9. Implementation workflow — milestones (one PR per milestone)

Deliver in this order. Each milestone is a small, reviewable PR that builds on
merged predecessors. Do not batch milestones into one PR. Stop after each PR and
wait for review before starting the next.

- **M0 — Scaffold:** structure, `.gitignore`, CI, `config.example.php`,
  `.env.example`, README skeleton. No logic.
- **M1 — Keyword backbone:** `db/schema.sql`, product loader, FULLTEXT search,
  `/health`. Delivers usable keyword search with no ML. Tests.
- **M2 — Persian + typo + logging:** `Normalizer.php` + `normalize.py` (parity),
  `keyword.py` (synonyms + spellcheck dict), keymap tolerance, "did you mean",
  `Logger.php`. Tests + parity test.
- **M3 — Offline pipeline:** `build.py`, `embed.py` (mock + real), bundle output,
  `meta.json`, `/reload` atomic swap. Tests.
- **M4 — Semantic tier:** `client/embedder.js`, `Vectors.php` cosine top-K,
  `Ranker.php` hybrid, `/search` vector path. Tests + latency guard + eval
  harness. (Since M18 query embedding and the top-K run on the VPS; the
  browser embedder and `Vectors.php` are gone.)
- **M5 — Integration + docs:** `INTEGRATION.md` (HTTP contract + minimal
  storefront JS with keyword-only fallback), finalized `README.md`.
- **M21 — Catalog tags + category/brand ranking + log inspection:** tags
  end to end (export, schema, build, passage, spellcheck, keyword search),
  brand/category as searched fields and ranking boosts, `search_logs` columns,
  `logs.php`, the `debug` breakdown, and a `release.py` that builds the cPanel
  zip and the VPS vectors in one command. `normalization_version`, model and
  dim unchanged (no rule changed).

- **M23 — Recall: spacing + soft AND:** `normalized_collapsed` (collapsed title,
  brand, tags; `Normalizer::collapse` mirrored in `normalize.py`, parity fixture
  `collapse_cases`) so joined and separated spellings meet; soft AND (partial-
  coverage top-up below full-coverage hits); alias variants over title, tags,
  brand, category, specs. `normalization_version`, model and dim unchanged.

- **M24 — Documentation restructure + Colab guide:** the README becomes a short
  onboarding with a documentation index; the technical detail moves, unchanged in
  substance, into the flat `docs/` folder; `docs/TRAINING-COLAB.md` is the
  end-to-end rebuild runbook (Colab T4 is the recommended build machine). Docs
  only, no behavior change.

- **M26 — Redis result cache:** optional, off by default; `Cache.php` +
  `RedisClient.php` (in-repo RESP client, no Composer package or extension),
  config `redis`, flush on `/reload`, `search_logs.cache_hit`, `vps/setup.sh
  --redis` (secured, firewalled). Any Redis error is a miss; contracts unchanged.

- **M29 — Config layering + doctor:** `App\Config` is the single source of truth
  (schema, types, every non-secret default); `config.php` holds only overrides and is
  deep-merged over it, so code reads keys without `?? default` and an old `config.php`
  never lacks a key. `ConfigDoctor` + `tools/config-check.php` + the `/health`
  `config` section report ERROR (missing required, bad type) and WARN (unknown key,
  half-configured feature) by key path only. Docs and `.env.example` follow.

- **M30 — cPanel deployment structure:** `server/public/` is the document root and
  stays a child of `server/` (documented layout, two cPanel patterns), `app_base.php`
  resolves the app base (`SEARCH_APP_BASE` else `dirname(__DIR__)`, clear 500 when
  missing), deny-all `.htaccess` safety nets (`server/`, `data/`, `data_incoming/`)
  shipped in `release.zip`, `public/.htaccess` (headers, routing), DEPLOY.md layout,
  one-time setup and go-live exposure checks.

- **M31 — Search analytics:** `Analytics` (top / zero-result queries by normalized form,
  cache hit rate, tier and vector shares, result health, latency avg / p50 / p95 / max,
  did-you-mean share, volume) over the existing `search_logs`, `AnalyticsPage` +
  `public/analytics.php` (reuses `logs.token`, same headers as `logs.php`, `?window=`,
  `?format=json`), one new index `idx_ts_result`, retention documented not automated.

- **M35 — Analytics dashboard v2:** `Analytics` gains zero-rate and latency trends, a weekday x
  hour heatmap, query-length histogram, top brands / categories and the repeat-query rate;
  `AnalyticsPage` is a shell around `AnalyticsPage.js` (inline SVG charts, sortable tables,
  window selector, client-side filter, polling `?format=json` every `logs.refresh_seconds`),
  no third-party request, CSP nonce, token never in the page; JSON additive.

- **M36 — Search-log export + zero-result loop:** `tools/logs-export.php` (CLI over
  `App\LogsExport`: raw or `--grouped` rows, `--window` / `--since` / `--until`, `--zero-only`,
  `--limit`, CSV / JSON, UTF-8, never written under `server/public`, no `customer_id`), packed in
  `release.zip`; `gen_aliases.py --queries-file` reads the grouped export and writes alias
  candidates for `--merge`. Documented in `docs/ALIASES.md`.

- **M32 — Runtime flow doc:** `docs/RUNTIME-FLOW.md` documents the actual
  `SearchController::search()` pipeline (after M29-M31); docs only. Keep it in sync
  whenever `search()` changes.

- **M34 — Keyword→category intent boosting:** `intent_map.json` (owner-curated bundle file,
  keys verified normalized at build), `IntentMap` resolving intent words per query, fed into
  the Ranker's existing category / tag match boosts (hybrid only, after the floor, no new
  knob); `search.intent_max_terms`; `/reload` rejects a malformed file (`invalid_intent_map`).

- **M37 — Search fixes round:** normalization version 4 (ZWNJ → space, bidi marks stripped, `v` / `x`
  never numerals, `ii`-`ix` only after a word; both normalizers + fixture), `QueryPrep` (entities, query
  cap, probe refusal), alias-versioned result-cache key + `redis.ttl_zero`, "did you mean" quality rules,
  `search_logs` v2 + `search_events` (`db/migrations/`, `POST /events`), `AnalyticsInsights` (new analytics
  keys, `compare=1`), seed aliases. Needs a bundle rebuild (version 4) and the log migration.

- **M38 — Persian analytics dashboard + alias fix:** `analytics.php` is RTL Persian (`AnalyticsStrings` holds every
  string and the "؟" help texts), self-hosted Vazirmatn under `public/fonts/vazirmatn/` (OFL, in `release.zip`),
  light / dark toggle, Jalali dates beside the stored Gregorian ones, centered numeric columns; `?format=json`
  unchanged (golden fixture test). `Synonyms::mergeOverlapping` joins owner alias groups sharing a term so
  "پی اس فایو" reaches every PS5 title.

- **M39 — Admin panel: login, shell, status:** `public/admin.php` (one entry, `?p=`), Persian RTL (`AdminStrings`
  holds every string and help text), username + `password_hash` login (`tools/admin-password.php`; the doctor reports
  a missing or invalid `admin.*`, no config = 503), own session (Secure / HttpOnly / SameSite=Strict, idle and absolute
  timeouts, HTTPS only, optional `admin.allowed_ips`), per-IP and global login throttling and the `admin_audit`
  trail (idempotent migration + `.down.sql`, 180-day purge on write, never the password), CSRF on every POST, a
  read-only status page (short-timeout VPS / Redis probes), and the analytics / logs pages moved behind the login
  (`analytics.php` / `logs.php` redirect; `logs.token` deprecated; the analytics JSON stays byte-identical).
  Operations (M40), alias manager and synonyms viewer (M41) and dropping the cPanel `vectors.bin` (M42) follow.
  See `docs/ADMIN.md`.

- **M40 — Admin panel: operations + config upgrade safety:** `?p=ops` (`AdminOps`): validate-only and apply of the staged
  bundle, one-click rollback (`Reload::rollback`, swaps `products` / `products_old` and `data` / `data_old`, refused when the
  previous bundle mismatches the code), result-cache flush by key prefix only, VPS `POST /reload` (`vps.reload_timeout_ms`),
  config doctor; every action CSRF + confirm + audit row, runs to the end if the browser disconnects, shows elapsed time.
  `Reload` is the one code path (also `POST /reload`) and takes a non-blocking lock (`server/reload.lock`, `409 reload_busy`).
  `Config::deprecated()` (renamed keys keep working two releases, removed keys explain themselves in the doctor),
  `docs/CHANGELOG.md` (config changes per milestone), the status page's effective-configuration table (secrets masked),
  and `tools/*.php` checking `PHP_VERSION_ID >= 80100` first (`su - ACCOUNT -c`, not root, in `docs/DEPLOY.md`).

- **M41 — Admin panel: alias manager, synonyms viewer, tester:** `server/storage/aliases.json` is the single source of the
  owner's aliases (`AliasStore`: flock + atomic rename, version hash against stale saves, backups, restore, seed from
  the bundle's file on the first visit; `/reload` ignores a bundled one). `AliasValidator` (errors block, warnings need
  a confirm), `AliasCounts` (on demand), pages `aliases` / `synonyms` / `tester` (`SearchController::fromConfig(...,
  $record = false)`: no log row, no result cache), `Speller::withExtraWords`, `AdminDate` (Jalali beside every date),
  readable audit details, theme switch on every page, `config-check --verbose` listing every key with its source, and
  `SafePath`: the only code that deletes trees (refuses `/`, < 3 segments, symlinks, anything outside its base).

- **M22 — Offline build speed + reliable export:** `pipeline/db_export.py`
  (direct DB -> CSV, replaces the phpMyAdmin export), GPU/fp16/batch-configured
  `RealEmbedder`, and a mock cPanel `vectors.bin` in `release.py` (unread since
  M18; `/reload` checked meta, size and checksum only; removed in M42). Contracts unchanged.

- **M42 — Drop the cPanel vectors + panel polish:** the cPanel bundle loses `vectors.bin` / `vectors.idx`
  (release.zip 33 MB -> 5 MB on a 20k catalog); `/reload` checks `normalization_version` and `meta.count ==
  staging rows` (old-shape bundles keep their old checks); `model.name` / `revision` / `dim` leave `App\Config`
  (`Config::deprecated()`, `docs/CHANGELOG.md`); the status / ops / install pages lose the model and dimension rows.
  Panel: full-width layout (max about 1600 px) and consistent tables, a centered login box, server-side pagination
  and search over all alias groups, and the logs page with whitelisted server-side sorting, a rows-per-page selector
  and a keyword search across raw and normalized query, all in the query string.

- **M43 — Off-topic hygiene and tweaks:** the VPS call carries the normalized query; cart / order event tracking
  removed (`POST /events`: `click`, `dym_click`; old rows ignored, no migration); "did you mean" distance 1 (2 only for
  Latin tokens of 8+ characters with the same first letter); `search.tail_cap` (40) and `semantic_top_k` 100; latency
  target 800 ms (documented, not enforced; CI guards keep a fixed 200 ms bar), `vps.timeout_ms` 600; zero-rate trend over
  unique first-page searches with a moving average and low-confidence / partial marks; `search.synonym_blocklist`
  (drops build-derived groups, never owner aliases); letter + digit variants (`gta6` / `gta 6`); personal-data queries
  masked in `search_logs`; `docs/ALIASES.md` rewritten for the alias manager. Off-topic queries (the store sells gaming
  products only) are expected to return zero results and no suggestion.

- **M44 — Query understanding + evaluation:** `tools/eval/run_eval.php` (golden CSV -> success@k, MRR, nDCG@k, zero-result
  rate, per-query first rank, timestamped JSON, `--compare`; no logging, no result cache; `docs/EVALUATION.md`); no
  substring `LIKE` relevance path (`Keyword`: a short number joins the word before it, other short tokens are whole words
  of the title / tags, `match_type` `like` gone); `token_df.json` + `TokenStats` (IDF-weighted coverage and score, generic
  tokens never qualify a product, `search.generic_df_ratio`, `search.stopwords`); `entities.json` + `QueryEntities`
  (brand / platform boost and demotion through the owner's aliases after the floor, `search.entities_enabled` /
  `entity_boost` / `entity_demote`, `brand_unmatched` in debug, `search_logs` and analytics); the speller keeps a model
  name's digits; analytics silent failures show the first result's title; the intent map starter is `docs/INTENT-MAP-TODO.md`
  (the catalog export is not in the repo). `/reload` validates both new files and tolerates their absence.

- **M45 — Used / new condition + brand-mention fix:** `entities.json` gains the optional `used` key (sorted ids whose
  normalized name or `meta_title` holds `کارکرده` / `کار کرده`; version stays 2, absent = no condition data);
  `QueryEntities` recognizes `کارکرده` / `کار کرده` / `دست دوم` / `used` / `second hand` / `secondhand` (used) and `آکبند` /
  `sealed` (new) and reuses `search.entity_boost` / `entity_demote` after the floor (used query: used up, others down;
  new query or none: used down); `search.condition_enabled`; a candidate of another brand field that mentions the
  recognized brand in its title, tags or category is neutral, not demoted.

- **M46 — Admin panel: settings page:** `?p=settings` (`AdminSettings`, `AdminSettingsViews`): a third config layer, `server/storage/settings.json`
  (`SEARCH_SETTINGS_FILE` for tests), merged by `App\Config` over `config.php` over the code defaults (`Config::layers()` /
  `panelLayer()`; a missing, corrupt or oversized file is ignored and reported, never fatal). Keys are hidden (credentials),
  read-only (`db.*`, `paths.*`, `admin.*`, `reload.*`, `model.normalization_version`) or editable (`Config::editability()`); only
  editable keys are honoured from the file. `SettingRules` (range / enum / format / unit) + `AdminStrings` help line per editable
  key (a test enforces both and that every default passes), `SettingsValidator` (errors block, warnings need a confirm,
  cross-key conflicts on the effective config, doctor reused), `SettingsStore` (lock, atomic write, version hash, backups
  `admin.settings_backups`, restore), audit `settings_save` / `settings_restore` (key names only). **`config.php` is code and
  is never rewritten by the panel or any tool.** The doctor, status table, `/health` and `config-check.php` describe the merged
  result; the installer ignores `settings.json`. Recovery: delete `storage/settings.json`.

- **M47 — VPS call log + VPS page:** `vps_calls` (migration `db/migrations/2026-11-03_vps_calls.sql`, UTC): `VpsClient` records every
  PHP -> VPS call (search, reload, probe) through `VpsCallLog` with outcome (`ok|timeout|unreachable|http_error|bad_body|
  not_configured`), curl timings, the VPS's `Server-Timing` / `X-Vps-Inflight` headers and a request id; one INSERT after
  the response in a try/catch, never changes a result; `vps.log_retention_days` (30). `tools/vps-probe.php` (cron) and the panel's
  "Probe now" record `kind=probe`; `?p=vps` (`VpsCallReport`, `AdminVpsViews`): summary, hourly strips, incidents, call list
  with filters and CSV. VPS: request-id echo, `Server-Timing`, inflight header, one journal line per request, lifecycle
  events. Contracts unchanged.

- **M48 — Result-cache warm-up + CLI extension check:** `tools/warm-cache.php` (`CacheWarmer`, `SearchController::warm()` /
  `isCached()`, `fromConfig(..., $logSearches)`): the top N normalized queries of the last W days (analytics rows only) plus an
  optional grouped CSV go through the normal search at the storefront depth, writing the result cache and no `search_logs` row;
  sequential, `--sleep-ms`, `--only-missing` (default) / `--force`, stop after K consecutive VPS failures, a degraded result is
  never cached and is retried once, `--dry-run`, a lock in `storage/`. `tools/_php-guard.php` also checks `mbstring`, `pdo_mysql`,
  `curl`, `json` (stderr + exit 1). No config key. Contracts unchanged. See `docs/DEPLOY.md`.

- **M49 — Automatic result-cache warm-up:** no manual `warm-cache.php` after a reload. `WarmQueue` writes a coalesced flag
  `storage/warm-cache.pending` (atomic; `requested_at`, up to 5 `reasons`) after a successful bundle reload (`Reload::finish`, so
  also `POST /reload` and rollback), a panel cache flush, a successful VPS vector reload (`AdminOps::vpsReload()` now flushes the
  result cache first, only on success) and "Warm now"; each writes a `warm_requested` audit row; a flag failure never fails the
  operation. `warm-cache.php --if-pending [--quiet]` (every-minute cron): no flag = exit 0 before any DB / Redis; else lock, remove
  the flag at run start, warm `--n` (default `warm.n`), write `warm-cache.status.json`; Redis down / lock held keeps the flag, given
  up after 30 minutes (`error: redis|lock`). Config `warm.auto` (true), `warm.n` (500). Operations page card + status line. No
  change to cache keys, TTLs, ranking or results. See `docs/DEPLOY.md`.

- **M50 — Category priority + category fixes:** `db_export.py` exports `category_ids` (names joined with ` | ` in the same
  id order, no 255-character cut); the bundle gains a `category_ids` column (TEXT `category` / `normalized_category`) and
  `categories.json` (`Categories`, validated by `/reload`: `invalid_categories`). `?p=categories` (`AdminCategories`) edits
  `storage/category_priority.json` (`CategoryPriority`: lock, version, backups, audit `category_priority_save`); the Ranker
  multiplies a hybrid score by the largest factor among the product's categories after the floor
  (`search.category_priority_enabled`, `blend.category_factor` in debug and the tester); a save that changes a factor
  flushes the result cache and calls `WarmQueue::trigger()` (reason `category_priority`, `AdminOps::refreshResults()`, shared with
  the VPS reload); the file's version is also in the result-cache key. Category match boost and intent hits now match one of several categories. Contracts unchanged.

- **M51 — Panel intent map, intent fill, product enrichment:** `?p=intents` (`AdminIntents`, `AdminIntentsViews`) edits
  `storage/intent_map.json` (`IntentStore`: lock, version, backups, audit `intent_map_save`), merged over the bundle's
  `intent_map.json` per key (`IntentMap::fromDirectory(data, panelFile)`); entries take `category_ids` (picked from
  `categories.json`), names still accepted; tags must exist in the live table; a test button and an "Import candidates"
  box (preview, per-entry accept). The intent map applies to every query; `search.intent_fill_min_results` (5, 0 = off)
  appends the intent's products after the ranked rows when the answer is short (order: category priority, stock,
  popularity; debug `tier: intent`, `search_logs.intent_filled` via `db/migrations/2026-12-07_search_logs_intent_filled.sql`).
  The M50 category priority also reorders keyword-only answers (within a match band and entity group). `pipeline/gen_intents.py`
  (candidates, only given ids / tags) and `pipeline/enrich.py` (`enrich_prompt.txt`, cache per product + sha1, written after
  every batch, stdlib only); `build.py` / `release.py --enrich CACHE` fill `normalized_hints` (FULLTEXT, `search.hint_weight` 4,
  `search.hint_blocklist`) and the VPS passage. Intent / hint-blocklist / fill saves go through `AdminOps::refreshResults()`
  (reasons `intent_map`, `hint_blocklist`, `settings`); the intent file's version and the blocklist are in the result-cache key.
  Contracts unchanged (no normalization rule, model or meta change).

- **M52 — Category intent from the query embedding + VPS latency:** `build_vps_vectors` also writes
  `category_centroids.bin` / `.idx` (L2-normalized mean product vector per category id with at least
  `SEARCH_CENTROID_MIN_PRODUCTS`, 20, products; listed in the VPS `meta.json` with a checksum; no extra embedding pass);
  the VPS returns `categories: [{id, score}]` (top 3) from `/search-vectors` and validates the centroid files on `/reload`
  (vectors without them still load). cPanel: with `search.category_intent_enabled` (false), a top score of at least
  `search.category_intent_min_score` (0.5) and a margin over the second of at least `search.category_intent_margin` (0.03),
  the category joins the query's intent (category match boost after the floor + intent fill), unless the bundle does not
  know it or its category priority is below 1; debug / tester `category_intent`; the thresholds are in the result-cache key;
  `run_eval.php --set search.KEY=VALUE` tunes them. VPS latency: query-vector LRU (`VPS_QUERY_CACHE_SIZE`, 5000, 0 = off;
  `/health`, header `X-Vps-Query-Cache`), ONNX intra-op threads = `VPS_THREADS` or the CPUs the process may use;
  `vps_calls.vps_query_cache` (`db/migrations/2026-12-08_vps_calls_query_cache.sql`, fail-soft) and the VPS page's
  embed-vs-total card. Contracts unchanged (no normalization rule or model change; the centroids sit beside the vectors).

- **M53 — Production fixes after the M50–M52 rollout:** a keyword hit holding every required word in its title, tags or
  enrichment hints is solid (`facet_all`), so the hybrid floor keeps hint-only hits (`keyword_hit.solid` in debug / tester);
  `WarmQueue::cronLine()` builds the ops page's cron line from the real `tools/warm-cache.php` under the app base with a
  `/path/to/php` placeholder, and a flag queued behind a running warm-up shows "waiting for the current run" (staleness
  counts from the later of the request and the last run's end); `db_export.py` exports `category_pairs` (one
  `GROUP_CONCAT` of id US name US parent name), `build.py` prefers it so ids and names always pair, `categories.json`
  gains an optional `parent`, and `Categories::labels()` shows `name (parent)` / `name (#id)` where names repeat. No
  config, contract or normalization change.

**Definition of Done (per PR):** code + tests pass in CI; docs updated;
KISS respected (no unused abstraction); PR description complete; no secrets or
data files committed. **A PR that touches config** (adds, removes, renames or re-defaults a
key in `App\Config`) adds a "Config changes" entry for its milestone to `docs/CHANGELOG.md`
(added keys with their default, removed or renamed keys, changed defaults) and, for a removed
or renamed key, an entry in `App\Config::deprecated()` so an old `config.php` is told what to do.

---

## 10. Git / branch / PR workflow (mandatory)

- **Never commit or push to `main` or `master`. Never merge your own PRs.**
- One branch per task: `feat/<milestone>-<slug>`, `test/…`, `docs/…`, `fix/…`,
  `chore/…`.
- Conventional Commits (`feat:`, `fix:`, `test:`, `docs:`, `chore:`).
- Open a PR targeting `master` (this repo's default branch; there is no `main`)
  with `gh pr create`. Keep PRs small and focused.
- Never force-push shared branches; never rewrite `master` history.
- CI (`.github/workflows/ci.yml`) runs on every PR: PHPUnit, pytest, and linters.
  A PR that fails CI is not ready.
- `.gitignore` must exclude: `vendor/`, `node_modules/`, `__pycache__/`,
  `server/data/`, `server/data_incoming/`, bundles, model files, `.env`,
  local config.

### PR description template
```
## What
<one-paragraph summary of the change>

## Why
<which milestone / contract this advances>

## How to test
<commands to run tests locally; expected result>

## Checklist
- [ ] Tests added and passing in CI
- [ ] Docs updated (README / docs/ / INTEGRATION / CLAUDE if needed); config changes in docs/CHANGELOG.md
- [ ] No secrets, data files, or model binaries committed
- [ ] KISS: no unnecessary files or abstraction
- [ ] Targets master from a feature branch; not merged
```

---

## 11. Coding standards

- PHP: PSR-12, PHP 8.1+, strict types, PDO with prepared statements.
- Python: PEP 8, type hints, `ruff`/`flake8` clean.
- **All shell scripts and all code (comments, identifiers, output) in English
  only.** No Persian inside scripts or terminal output.
- Minimal comments — explain "why", never restate "what".
- Small files, flat structure, no dependency the task does not require.
- Read config; never hardcode model names, dimensions, thresholds, table names,
  or credentials.

---

## 12. Verification & Reporting

- You own ALL verification. I will not manually check, test, run, or debug
  anything. For every milestone, before opening the PR, self-verify completely:
  run all tests and linters; stand up a real local DB where relevant; simulate CI
  locally; exercise edge cases and the three hard contracts; and self-review the
  diff. Fix what you find, then open the PR.
- Never present something as verified that you did not actually run. Logic you
  only reasoned about is not "tested".
- Some things you cannot verify because you lack the real environment/data:
  actual cPanel/LiteSpeed/LVE behavior and limits, real latency on the production
  host, behavior against the real ~20k catalog, and Persian embedding/search
  quality on real data. Never imply these are verified — list them under "Needs
  production validation".
- With every PR, and after every update to it, post a report with exactly these
  sections:
  - Checked — what you inspected/validated.
  - Found — issues, edge cases, empirically confirmed behaviors.
  - Changed — what you modified as a result.
  - Tested — suites run, test/assertion counts, pass/fail, environment
    (local DB, simulated CI), and which of the 3 contracts are covered.
  - CI — job results on the head SHA.
  - Needs production validation — what you could not verify, and why.
  - Ready for PR — yes/no, with any open risks.
- You still never merge; I merge based on your report.