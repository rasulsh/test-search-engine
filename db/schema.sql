-- Search service schema (MySQL 8 / MariaDB 10.4+, InnoDB, utf8mb4).
--
-- The FULLTEXT index lives on dedicated `normalized_*` columns, never on the raw
-- text. MySQL/MariaDB FULLTEXT has no Persian stemming and mishandles ZWNJ, so
-- M2's Normalizer will populate these columns canonically. In M1 they hold a
-- passthrough copy of the raw text; this keeps the index shape stable across
-- milestones (no schema migration in M2).
--
-- pipeline/build.py copies the products definition below into
-- products.load.sql as the staging table's DDL, so a rebuilt bundle carries
-- schema changes to the live table through the reload swap (no ALTER needed).

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS products (
    product_id       INT UNSIGNED    NOT NULL,
    title            VARCHAR(512)    NOT NULL,
    description      MEDIUMTEXT      NOT NULL,
    -- FULLTEXT-indexed, normalized copies (passthrough in M1, canonical in M2).
    -- Title (fa + en, 511 max) plus the normalized SKU (64 max).
    normalized_title VARCHAR(640)    NOT NULL,
    normalized_desc  MEDIUMTEXT      NOT NULL,
    -- M13: attribute pairs + feature titles (high-signal, not length-capped).
    -- Expression default: MySQL 8 rejects a literal default on TEXT columns.
    normalized_specs MEDIUMTEXT      NOT NULL DEFAULT (''),
    -- M21: store tag names (oc_tag via oc_product_tag), brand and category,
    -- normalized. Tags are franchise / alternate product names: weighted just
    -- below the title; brand and category are weighted below tags (config).
    normalized_tags     TEXT         NOT NULL DEFAULT (''),
    normalized_brand    VARCHAR(255) NOT NULL DEFAULT '',
    -- M50: every category name of the product, each normalized, joined by " / "
    -- (TEXT: the export no longer cuts the list at 255 characters).
    normalized_category TEXT         NOT NULL DEFAULT (''),
    -- M23: Normalizer::collapse of the identity fields (title, brand, tags, space-
    -- separated, cut to 700 characters), so "farcry" meets "Far Cry 5" and
    -- "far cry" meets "FarCry". Only substring-scanned (LIKE), via the covering
    -- index below; 700 characters keeps that index under InnoDB's 3072-byte key limit.
    normalized_collapsed VARCHAR(700) NOT NULL DEFAULT '',
    brand            VARCHAR(255)    NOT NULL DEFAULT '',
    category         TEXT            NOT NULL DEFAULT (''),
    model            VARCHAR(255)    NOT NULL DEFAULT '',
    sku              VARCHAR(64)     NOT NULL DEFAULT '',
    -- Normalizer::normalizeSku(sku): exact/prefix SKU lookups ranked first.
    normalized_sku   VARCHAR(64)     NOT NULL DEFAULT '',
    price            DECIMAL(15, 4)  NOT NULL DEFAULT 0,
    stock            INT             NOT NULL DEFAULT 0,
    url              VARCHAR(1024)   NOT NULL DEFAULT '',
    image            VARCHAR(1024)   NOT NULL DEFAULT '',
    popularity       INT UNSIGNED    NOT NULL DEFAULT 0,
    -- M50: the product's category ids, sorted, comma separated ("12,40"); matched
    -- with FIND_IN_SET. Empty for a bundle built from an export without them.
    category_ids     VARCHAR(1024)   NOT NULL DEFAULT '',
    -- M51: shopper keywords per product from the offline enrichment (pipeline/enrich.py, build.py
    -- --enrich), each normalized, joined by " | ". Empty without --enrich. A searched field of its
    -- own (search.hint_weight, below the tags); search.hint_blocklist ignores words at query time.
    normalized_hints TEXT            NOT NULL DEFAULT (''),
    PRIMARY KEY (product_id),
    KEY idx_model (model),
    KEY idx_normalized_sku (normalized_sku),
    -- M15: alias variants match the title only; this covering index lets that
    -- scan read the short titles instead of every row's long text columns.
    KEY idx_title_scan (normalized_title, popularity),
    KEY idx_collapsed_scan (normalized_collapsed, popularity),
    -- Column order is the order Keyword.php lists in MATCH(): keep them in sync.
    FULLTEXT KEY ft_normalized (
        normalized_title, normalized_tags, normalized_brand, normalized_category,
        normalized_specs, normalized_hints, normalized_desc
    )
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS search_logs (
    id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    ts           DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    raw_q        VARCHAR(512)    NOT NULL,
    normalized_q VARCHAR(512)    NOT NULL DEFAULT '',
    had_vector   TINYINT(1)      NOT NULL DEFAULT 0,
    result_count INT UNSIGNED    NOT NULL DEFAULT 0,
    top_ids      VARCHAR(1024)   NOT NULL DEFAULT '',
    customer_id  VARCHAR(64)     DEFAULT NULL,
    latency_ms   INT UNSIGNED    NOT NULL DEFAULT 0,
    -- M21: the suggestion offered (or applied) and the tier that answered:
    -- 'keyword_only' or 'hybrid'. Logger.php adds both to an older table.
    did_you_mean VARCHAR(512)    DEFAULT NULL,
    tier         VARCHAR(16)     NOT NULL DEFAULT 'keyword_only',
    -- M26: 1 when the result came from the Redis result cache (Logger.php adds it).
    cache_hit    TINYINT(1)      NOT NULL DEFAULT 0,
    -- Log v2 (db/migrations/2026-10-24_search_logs_v2.sql; Logger.php adds the
    -- columns to an older table): rows written by the app carry log_version 2.
    log_version    TINYINT UNSIGNED NOT NULL DEFAULT 1,
    search_uuid    CHAR(36)        NOT NULL DEFAULT '',
    session_id     VARCHAR(64)     DEFAULT NULL,
    source         VARCHAR(16)     NOT NULL DEFAULT 'page',  -- page|autocomplete|filter|paging
    page           TINYINT UNSIGNED NOT NULL DEFAULT 1,
    expanded_q     VARCHAR(512)    DEFAULT NULL,
    alias_hit      TINYINT(1)      NOT NULL DEFAULT 0,
    dym_shown      TINYINT(1)      NOT NULL DEFAULT 0,
    is_capped      TINYINT(1)      NOT NULL DEFAULT 0,
    lat_keyword_ms INT UNSIGNED    DEFAULT NULL,
    lat_vector_ms  INT UNSIGNED    DEFAULT NULL,
    lat_spell_ms   INT UNSIGNED    DEFAULT NULL,
    is_suspicious  TINYINT(1)      NOT NULL DEFAULT 0,
    is_duplicate   TINYINT(1)      NOT NULL DEFAULT 0,
    -- M44: the brand(s) the query named that none of the candidates carries ("asked for, not stocked").
    brand_unmatched VARCHAR(190)   DEFAULT NULL,
    -- 4th and later identical page-1 rows of one session (or query) within 60 s; left out of "a search".
    is_burst       TINYINT(1)      NOT NULL DEFAULT 0,
    -- M51: how many intent-map products were appended after the ranked rows (intent fill); 0 = none.
    intent_filled  SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (id),
    KEY idx_ts (ts),
    -- M31: keeps the analytics zero-result window scan and grouped counts cheap.
    KEY idx_ts_result (ts, result_count),
    KEY idx_session (session_id, ts),
    KEY idx_nq (normalized_q(64), ts),
    KEY idx_uuid (search_uuid)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci;

-- Result clicks and suggestion clicks, keyed by the search_uuid /search returned
-- (public/events.php writes it). Rows with another action (cart, order: tracked
-- before M43) may remain; every report ignores them.
CREATE TABLE IF NOT EXISTS search_events (
    id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    search_uuid CHAR(36)        NOT NULL,
    product_id  INT UNSIGNED    NOT NULL,
    position    SMALLINT UNSIGNED NOT NULL,
    action      VARCHAR(12)     NOT NULL DEFAULT 'click',  -- click|dym_click
    ts          DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_search (search_uuid),
    KEY idx_ts (ts)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci;

-- Admin panel audit trail (M39): logins, failed logins and every write action.
-- The failed-login throttle counts its rows. Rows older than admin.audit_retention_days
-- are purged on write.
CREATE TABLE IF NOT EXISTS admin_audit (
    id     BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    ts     DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    ip     VARCHAR(45)     NOT NULL DEFAULT '',
    action VARCHAR(32)     NOT NULL,
    detail VARCHAR(512)    NOT NULL DEFAULT '',
    PRIMARY KEY (id),
    KEY idx_ts (ts),
    KEY idx_action_ip_ts (action, ip, ts)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci;

-- Every PHP -> VPS call (search, reload, probe), one row each, so a timeout can be traced to a dead VPS,
-- a dead network path or a slow model. Timestamps are UTC. Rows older than vps.log_retention_days are
-- purged on write (rarely).
CREATE TABLE IF NOT EXISTS vps_calls (
    id            BIGINT UNSIGNED  NOT NULL AUTO_INCREMENT,
    ts            DATETIME         NOT NULL DEFAULT (UTC_TIMESTAMP()),
    kind          VARCHAR(8)       NOT NULL,              -- search|reload|probe
    outcome       VARCHAR(16)      NOT NULL,              -- ok|timeout|unreachable|http_error|bad_body|not_configured|skipped
    source        VARCHAR(8)       NOT NULL DEFAULT 'live', -- live|cache|stale|none (none = the call was skipped by design)
    http_status   SMALLINT UNSIGNED DEFAULT NULL,
    duration_ms   INT UNSIGNED     DEFAULT NULL,
    namelookup_ms INT UNSIGNED     DEFAULT NULL,          -- curl timings, cumulative from the start of the call:
    connect_ms    INT UNSIGNED     DEFAULT NULL,          -- NULL = that phase was never reached (or took no time,
    appconnect_ms INT UNSIGNED     DEFAULT NULL,          -- as for an IP address or a plain-http URL)
    ttfb_ms       INT UNSIGNED     DEFAULT NULL,          -- NULL = no first byte
    timeout_ms    INT UNSIGNED     DEFAULT NULL,          -- the configured limit of this call
    error         VARCHAR(200)     DEFAULT NULL,          -- short reason, never the URL or the token
    response_bytes INT UNSIGNED    DEFAULT NULL,
    neighbours    INT UNSIGNED     DEFAULT NULL,
    request_id    CHAR(32)         DEFAULT NULL,
    vps_queue_ms  DECIMAL(9,2)     DEFAULT NULL,          -- from the VPS response headers, NULL on an old VPS
    vps_embed_ms  DECIMAL(9,2)     DEFAULT NULL,
    vps_search_ms DECIMAL(9,2)     DEFAULT NULL,
    vps_took_ms   DECIMAL(9,2)     DEFAULT NULL,          -- took_ms of the VPS's JSON body (search)
    vps_inflight  SMALLINT UNSIGNED DEFAULT NULL,
    normalized_q  VARCHAR(120)     DEFAULT NULL,          -- search calls only
    sent_differs  TINYINT(1)       NOT NULL DEFAULT 0,    -- the text sent to the VPS differs from normalized_q
    sent_hash     CHAR(8)          DEFAULT NULL,          -- sha1 prefix of the text sent
    vps_query_cache TINYINT(1)     DEFAULT NULL,          -- M52: 1 = the VPS reused a cached query vector, 0 = embedded, NULL = cache off / older VPS
    PRIMARY KEY (id),
    KEY idx_ts (ts),
    KEY idx_outcome_ts (outcome, ts)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci;
