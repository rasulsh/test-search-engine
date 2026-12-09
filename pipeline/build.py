"""Offline bundle builder: catalog export in -> index bundle out.

    python pipeline/build.py --sql export.sql --out ./bundle
    python pipeline/build.py --csv export.csv --out ./bundle
    python pipeline/build.py --csv export.csv --vps-out ./vps_vectors

Input is a simple, documented shape (NOT the raw OpenCart export); see docs/PIPELINE.md for
the columns and how to derive them from OpenCart. Output is the bundle the server
consumes (CLAUDE.md sec. 4): products.load.sql, synonyms.json, intent_map.json, spellcheck.txt,
keymap.json, token_df.json, entities.json (M44), meta.json. The owner's aliases live on the
server (server/storage/aliases.json, edited in the admin panel); the build neither reads nor
ships them. The bundle carries no
vectors since M42: the product vectors for the semantic tier are built with --vps-out.
"""

from __future__ import annotations

# Running `python pipeline/build.py` puts this directory on sys.path[0], which
# would shadow the stdlib `keyword` module that `collections` imports during
# interpreter startup. Load the real stdlib keyword before any such import.
import os as _os
import sys as _sys

_HERE = _os.path.dirname(_os.path.abspath(__file__))
if _sys.path and _os.path.abspath(_sys.path[0]) == _HERE:
    _sys.path.pop(0)
    import importlib

    importlib.import_module("keyword")
    _sys.path.insert(0, _HERE)

import argparse
import csv
import hashlib
import html
import importlib.util
import io
import json
import re
from datetime import UTC, datetime
from pathlib import Path
from typing import Any

import numpy as np
import phpserialize

import config as pipeline_config
import enrich as _enrich
from embed import create_embedder, embed_passages
from normalize import NORMALIZATION_VERSION, collapse, normalize, normalize_sku

# keyword.py shadows the stdlib `keyword` module (pre-imported under pytest), so
# load the local file by path rather than via a plain import.
_kw_spec = importlib.util.spec_from_file_location(
    "catalog_keyword", Path(__file__).with_name("keyword.py")
)
assert _kw_spec is not None and _kw_spec.loader is not None
_keyword = importlib.util.module_from_spec(_kw_spec)
_kw_spec.loader.exec_module(_keyword)

# Documented input columns build.py expects.
INPUT_COLUMNS = (
    "id", "title_fa", "title_en", "desc", "brand", "category",
    "model", "sku", "price", "stock", "url", "image", "popularity",
    "attributes", "feature", "tags", "category_ids", "category_pairs",
)

# M50: db_export.py joins a product's category names with this, in the order of its
# `category_ids` (pipeline/db_export.py CATEGORY_SEPARATOR). The bundle stores the names joined
# with CATEGORY_DISPLAY_SEPARATOR, as before M50.
CATEGORY_SEPARATOR = " | "
# M53: `category_pairs` (db_export.py): "id US name US parent-name" records joined by RS. When the
# export has it, it is the only source of the category ids, names and parents; an export without it
# (before M53) pairs `category_ids` with `category` by position.
PAIR_FIELD_SEPARATOR = "\x1f"
PAIR_RECORD_SEPARATOR = "\x1e"
CATEGORY_DISPLAY_SEPARATOR = " / "
CATEGORIES_FILE = "categories.json"
# M52: per-category mean vectors for the VPS's category intent, written next to vectors.bin.
CENTROIDS_BIN = "category_centroids.bin"
CENTROIDS_IDX = "category_centroids.idx"

# GROUP_CONCAT separator of the `attributes` export column (docs/PIPELINE.md, export).
ATTRIBUTE_SEPARATOR = " | "

_SERVER_COLUMNS = (
    "product_id", "title", "description", "normalized_title", "normalized_desc",
    "normalized_specs", "normalized_tags", "normalized_brand", "normalized_category",
    "normalized_collapsed", "brand", "category", "model", "sku", "normalized_sku",
    "price", "stock", "url", "image", "popularity", "category_ids", "normalized_hints",
)

# M51: the enrichment hints of a product (enrich.py) are stored normalized, joined with this
# (server/src/Keyword.php HINT_SEPARATOR).
HINT_SEPARATOR = " | "

# The staging table is created from the live table's definition in the schema,
# so products.load.sql is self-contained and carries schema changes.
SCHEMA_PATH = Path(__file__).resolve().parents[1] / "db" / "schema.sql"


# --- Input parsing ---------------------------------------------------------

def read_products(path: str | Path) -> list[dict[str, Any]]:
    path = Path(path)
    if path.suffix.lower() == ".csv":
        # newline="" keeps embedded CR/LF as written, so `feature`'s byte counts hold.
        with path.open(encoding="utf-8", newline="") as handle:
            text = handle.read()
        rows = parse_csv(text)
        warn_low_row_count(text, len(rows))
    else:
        rows = parse_sql(path.read_text(encoding="utf-8"))
    return [_clean_row(row) for row in rows]


def warn_low_row_count(text: str, parsed: int) -> bool:
    """Silent-corruption guard for CSV: broken quoting swallows many rows into
    one. Every well-formed row starts a line with its numeric id, so far fewer
    parsed rows than such lines means the file is corrupt (docs/PIPELINE.md: use
    db_export.py). Warns on stderr and returns True when it looks that way."""
    lines = len(re.findall(r"(?m)^\d+,", text))
    if lines > 10 and parsed < 0.9 * lines:
        print(f"WARNING: the CSV parsed into {parsed} rows but holds about {lines} lines "
              "starting with a product id; its quoting is probably corrupt (phpMyAdmin "
              "exports do this). Re-export with pipeline/db_export.py.", file=_sys.stderr)
        return True
    return False


_TEXT_COLUMNS = ("title_fa", "title_en", "desc", "brand", "category", "model", "sku", "tags")
_TAG = re.compile(r"<[^>]*>")
_SPACE = re.compile(r"\s+")  # str.isspace() set: ZWNJ is NOT whitespace, so it survives


def clean_text(value: str | None) -> str | None:
    """Visible text of an OpenCart field.

    OpenCart stores names and descriptions HTML-escaped, often twice (the editor
    emits `&quot;`, then OpenCart escapes it to `&amp;quot;`). Indexing that raw
    would put markup and entity names into FULLTEXT and the embeddings.
    """
    if value is None:
        return None
    text = str(value)
    for _ in range(3):
        decoded = html.unescape(text)
        if decoded == text:
            break
        text = decoded
    return _SPACE.sub(" ", _TAG.sub(" ", text)).strip()


def attribute_pairs(raw: str | None) -> list[tuple[str, str]]:
    """(name, value) pairs from the aggregated `attributes` export column
    ("name: value | name: value"). A part without ": " is a bare value."""
    pairs: list[tuple[str, str]] = []
    for part in str(raw or "").split(ATTRIBUTE_SEPARATOR):
        # The trailing space keeps a name with an empty value ("name:") a pair.
        name, sep, value = ((clean_text(part) or "") + " ").partition(": ")
        if not sep:
            name, value = "", name
        if value.strip():
            pairs.append((name.strip(), value.strip()))
    return pairs


def feature_titles(raw: str | None) -> list[str] | None:
    """Every "title" value in the PHP-serialized `feature` column.

    PHP serialize() counts string lengths in BYTES, so the text is parsed as
    UTF-8 bytes by a real unserializer. Returns [] for an empty field and None
    for a malformed one (wrong lengths, truncation, trailing data). A value
    whose quotes were HTML-escaped as a whole is retried unescaped.
    """
    text = str(raw or "").strip()
    if not text:
        return []
    for candidate in dict.fromkeys((text, html.unescape(text))):
        stream = io.BytesIO(candidate.encode("utf-8"))
        try:
            data = phpserialize.load(stream, decode_strings=True)
        except (ValueError, RecursionError):
            continue
        if stream.read(1):
            continue
        return [title for title in map(clean_text, _titles(data)) if title]
    return None


def _titles(data: Any) -> list[str]:
    if not isinstance(data, dict):
        return []
    found: list[str] = []
    for key, value in data.items():
        if key == "title" and isinstance(value, str):
            found.append(value)
        else:
            found.extend(_titles(value))
    return found


def clean_tags(raw: str | None) -> str:
    """Tag names of a product as one space-joined string (the `tags` export
    column: DISTINCT oc_tag.name values, docs/PIPELINE.md export).

    Trims, collapses whitespace and drops empties and 1-character tokens. The
    export joins names with a space, so tag boundaries are gone: a digit stays
    even when alone ("Fallout 4" must keep its 4) and tokens are not
    de-duplicated, which would break the adjacent words of a multi-word tag
    that the server's tag-phrase boost matches. The export's DISTINCT already
    removes repeated names. A bare NULL (phpMyAdmin's CSV text for a product
    without tags) is empty, not a tag.
    """
    text = clean_text(raw) or ""
    if text.upper() == "NULL":
        return ""
    return " ".join(t for t in _SPACE.split(text) if len(t) > 1 or t.isdigit())


def compose_specs(product: dict[str, Any]) -> str:
    """High-signal spec text: attribute pairs, then feature titles."""
    pairs = [f"{name}: {value}" if name else value
             for name, value in attribute_pairs(product.get("attributes"))]
    return ATTRIBUTE_SEPARATOR.join(pairs + (feature_titles(product.get("feature")) or []))


def _clean_row(row: dict[str, Any]) -> dict[str, Any]:
    return {key: clean_text(val) if key in _TEXT_COLUMNS else val for key, val in row.items()}


def parse_csv(text: str) -> list[dict[str, Any]]:
    # Real HTML descriptions exceed the 128 KB default; sys.maxsize overflows a C long on Windows.
    try:
        csv.field_size_limit(_sys.maxsize)
    except OverflowError:
        csv.field_size_limit(2**31 - 1)
    return [dict(row) for row in csv.DictReader(io.StringIO(text))]


def parse_sql(sql: str) -> list[dict[str, Any]]:
    """Parse `INSERT INTO t (cols) VALUES (...), (...);` statements into rows.

    Quote-aware: handles '' escapes, commas/parens inside strings, NULL, and
    numeric literals. Only the columns named in each INSERT are used.
    """
    rows: list[dict[str, Any]] = []
    upper = sql.upper()
    cursor = 0
    while True:
        start = upper.find("INSERT INTO", cursor)
        if start == -1:
            break
        open_paren = sql.find("(", start)
        close_paren = sql.find(")", open_paren)
        columns = [c.strip().strip("`") for c in sql[open_paren + 1:close_paren].split(",")]
        values_at = upper.find("VALUES", close_paren) + len("VALUES")
        tuples, cursor = _scan_tuples(sql, values_at)
        for tup in tuples:
            if len(tup) != len(columns):
                raise ValueError(f"row has {len(tup)} values for {len(columns)} columns")
            rows.append(dict(zip(columns, tup, strict=True)))
    return rows


def _scan_tuples(sql: str, index: int) -> tuple[list[list[str | None]], int]:
    tuples: list[list[str | None]] = []
    length = len(sql)
    while index < length:
        while index < length and sql[index] in " \t\r\n,":
            index += 1
        if index >= length or sql[index] != "(":
            break
        tup, index = _scan_one_tuple(sql, index)
        tuples.append(tup)
    return tuples, index


def _scan_one_tuple(sql: str, index: int) -> tuple[list[str | None], int]:
    index += 1  # past '('
    values: list[str | None] = []
    chars: list[str] = []
    quoted = False
    in_string = False
    length = len(sql)
    while index < length:
        char = sql[index]
        if in_string:
            if char == "'":
                if index + 1 < length and sql[index + 1] == "'":
                    chars.append("'")
                    index += 2
                    continue
                in_string = False
                index += 1
                continue
            chars.append(char)
            index += 1
            continue
        if char == "'":
            in_string = True
            quoted = True
            index += 1
            continue
        if char in " \t\r\n":
            index += 1
            continue
        if char == ",":
            values.append(_finalize_field("".join(chars), quoted))
            chars, quoted = [], False
            index += 1
            continue
        if char == ")":
            values.append(_finalize_field("".join(chars), quoted))
            return values, index + 1
        chars.append(char)
        index += 1
    raise ValueError("unterminated VALUES tuple")


def _finalize_field(raw: str, quoted: bool) -> str | None:
    if quoted:
        return raw
    token = raw.strip()
    if token == "" or token.upper() == "NULL":
        return None
    return token


# --- Transform -------------------------------------------------------------

def compose_passage(
    product: dict[str, Any],
    desc_char_limit: int,
    passage_char_limit: int = 0,
    hints: list[str] | None = None,
) -> str:
    """Bounded field embedded per product, in priority order: titles, tags
    (franchise / alternate names, so they sit early), brand, category, the
    enrichment hints (M51, enrich.py; before the specs so a passage cut keeps them), model,
    feature titles, attribute values, then a truncated
    description. At most passage_char_limit characters (0 = no cap) so it stays
    within the model's token limit: the description gives way first, then the
    tail of the specs. RAW text (not normalized), so the M4 client can embed
    the raw query without re-implementing the normalizer."""
    parts = [
        product.get("title_fa"),
        product.get("title_en"),
        clean_tags(product.get("tags")),
        product.get("brand"),
        category_text(product),
        *(hints or []),
        product.get("model"),
        *(feature_titles(product.get("feature")) or []),
        *(value for _, value in attribute_pairs(product.get("attributes"))),
    ]
    head = " ".join(str(p).strip() for p in parts if p is not None and str(p).strip())
    desc_chars = desc_char_limit
    if passage_char_limit > 0:
        cut = index_description(head, passage_char_limit)
        # A cut head leaves no room for the description, only a word gap.
        desc_chars = 0 if cut != head else min(desc_char_limit, passage_char_limit - len(head) - 1)
        head = cut
    desc = (str(product.get("desc") or ""))[:max(0, desc_chars)].strip()
    return " ".join(p for p in (head, desc) if p)


def index_description(description: str, max_chars: int) -> str:
    """Leading part of a description that is keyword-indexed.

    Cut back to whitespace so the last indexed token is never a fragment that a
    prefix match could hit (a mid-word cut may land after a diacritic or ZWNJ,
    which are not word characters). max_chars <= 0 keeps the whole text.
    """
    if max_chars <= 0 or len(description) <= max_chars:
        return description
    head = description[:max_chars]
    if not description[max_chars].isspace():
        head = re.sub(r"\S+$", "", head)
    return head.rstrip()


# Width of products.normalized_collapsed (db/schema.sql): bounded by the covering
# index's key size, so a long tag list is cut rather than rejected.
COLLAPSED_MAX_CHARS = 700


def collapsed_identity(title: str, brand: str, tags: str) -> str:
    """Space-collapsed identity text of a product (M23): title, brand and tags,
    each Normalizer-collapsed and joined by a space, cut to the column width.
    The server matches a collapsed query against it by substring."""
    parts = (collapse(title), collapse(brand), collapse(tags))
    return " ".join(p for p in parts if p)[:COLLAPSED_MAX_CHARS]


def category_records(product: dict[str, Any]) -> list[tuple[int, str, str]] | None:
    """(id, name, parent name) per category from the M53 `category_pairs` column, first record per
    id kept, names cleaned like the other text columns; None for an export without the column (or a
    product without categories). The separators are split before cleaning: clean_text folds them
    as whitespace."""
    raw = str(product.get("category_pairs") or "")
    records: dict[int, tuple[int, str, str]] = {}
    for record in raw.split(PAIR_RECORD_SEPARATOR):
        fields = record.split(PAIR_FIELD_SEPARATOR)
        if len(fields) < 2 or not fields[0].strip().isdigit():
            continue
        cid = int(fields[0].strip())
        parent = fields[2] if len(fields) > 2 else ""
        records.setdefault(cid, (cid, clean_text(fields[1]) or "", clean_text(parent) or ""))
    return list(records.values()) or None


def category_ids(product: dict[str, Any]) -> list[int]:
    """The product's category ids (M53 `category_pairs`, else the M50 export column `category_ids`,
    comma separated); [] for an export without either."""
    records = category_records(product)
    if records is not None:
        return [cid for cid, _, _ in records]
    return [int(part) for part in str(product.get("category_ids") or "").split(",")
            if part.strip().isdigit()]


def _positional_names(product: dict[str, Any]) -> list[str]:
    """`category` split on CATEGORY_SEPARATOR, empty names kept in place (an export before M53)."""
    raw = str(product.get("category") or "").strip()
    return [name.strip() for name in raw.split(CATEGORY_SEPARATOR)] if raw else []


def category_names(product: dict[str, Any]) -> list[str]:
    """The product's (non-empty) category names. From `category_pairs` when the export has it; with
    `category_ids` the export joined them with CATEGORY_SEPARATOR in id order; without (an export
    from before M50) the field is one text."""
    records = category_records(product)
    if records is not None:
        return [name for _, name, _ in records if name]
    raw = str(product.get("category") or "").strip()
    if not raw:
        return []
    if not category_ids(product):
        return [raw]
    return [name for name in _positional_names(product) if name]


def category_text(product: dict[str, Any]) -> str:
    """The category names as the bundle stores them (joined by " / ", as before M50)."""
    return CATEGORY_DISPLAY_SEPARATOR.join(category_names(product))


def category_pairs(product: dict[str, Any]) -> list[tuple[int, str]] | None:
    """(id, name) pairs. From `category_pairs` they always pair; from an older export by position,
    None when the counts differ (a name holding the separator) or the export has no ids."""
    records = category_records(product)
    if records is not None:
        return [(cid, name) for cid, name, _ in records]
    ids, names = category_ids(product), _positional_names(product)
    if not ids or len(ids) != len(names):
        return None
    return list(zip(ids, names, strict=True))


def build_categories(products: list[dict[str, Any]]) -> list[dict[str, Any]]:
    """categories.json (M50): every category id of the export with its name, product count and
    (M53, `category_pairs` only) its parent's name, sorted by id. A name comes from a product whose
    names pair with its ids; an id never paired keeps an empty name (reported on stderr). An export
    without category ids gives []."""
    counts: dict[int, int] = {}
    names: dict[int, str] = {}
    parents: dict[int, str] = {}
    unpaired = 0
    for product in products:
        for cid in dict.fromkeys(category_ids(product)):
            counts[cid] = counts.get(cid, 0) + 1
        for cid, _, parent in category_records(product) or []:
            if parent:
                parents.setdefault(cid, parent)
        pairs = category_pairs(product)
        if pairs is None:
            unpaired += bool(category_ids(product))
            continue
        for cid, name in pairs:
            if name:
                names.setdefault(cid, name)
    if unpaired:
        print(f"Warning: {unpaired} products have category names that do not pair with their "
              "category_ids (a name holding the separator?); their names are not used in "
              f"{CATEGORIES_FILE}. Re-export with this db_export.py (category_pairs).",
              file=_sys.stderr)
    unnamed = sum(1 for cid in counts if cid not in names)
    if unnamed:
        print(f"Warning: {unnamed} categories have no name in {CATEGORIES_FILE}.", file=_sys.stderr)
    return [{"id": cid, "name": names.get(cid, ""), "products": counts[cid],
             **({"parent": parents[cid]} if cid in parents else {})}
            for cid in sorted(counts)]


def to_server_row(
    product: dict[str, Any], desc_index_chars: int = 0, hints: list[str] | None = None
) -> dict[str, Any]:
    title = f"{product.get('title_fa') or ''} {product.get('title_en') or ''}".strip()
    description = str(product.get("desc") or "")
    sku = str(product.get("sku") or "")
    normalized_sku = normalize_sku(sku)
    tags = clean_tags(product.get("tags"))
    category = category_text(product)
    return {
        "product_id": int(product["id"]),
        "title": title,
        "description": description,
        # The SKU joins the title-weighted text so a partial code still finds
        # the product through FULLTEXT; exact/prefix hits rank first separately.
        "normalized_title": f"{normalize(title)} {normalized_sku}".strip(),
        "normalized_desc": normalize(index_description(description, desc_index_chars)),
        # Not capped like the description: specs are the high-signal text.
        "normalized_specs": normalize(compose_specs(product)),
        # M21: tags, brand and category are searchable fields of their own.
        "normalized_tags": normalize(tags),
        "normalized_brand": normalize(str(product.get("brand") or "")),
        # Each name normalized, joined by " / " (the normalizer keeps the separator).
        "normalized_category": CATEGORY_DISPLAY_SEPARATOR.join(
            normalize(name) for name in category_names(product)
        ),
        "normalized_collapsed": collapsed_identity(
            title, str(product.get("brand") or ""), tags
        ),
        # Cleaned, not normalized: feeds the spellcheck dictionary only (not a column).
        "tags": tags,
        "brand": str(product.get("brand") or ""),
        "category": category,
        "model": str(product.get("model") or ""),
        "sku": sku,
        "normalized_sku": normalized_sku,
        "price": float(product.get("price") or 0),
        "stock": int(product.get("stock") or 0),
        "url": str(product.get("url") or ""),
        "image": str(product.get("image") or ""),
        "popularity": int(product.get("popularity") or 0),
        # M50: sorted, comma separated, no spaces ("" for an export without the column).
        "category_ids": ",".join(str(cid) for cid in sorted(set(category_ids(product)))),
        # M51: enrich.py's hints, normalized ("" without --enrich). Searched by the keyword tier
        # at search.hint_weight; never in the spellcheck dictionary or token_df.json.
        "normalized_hints": HINT_SEPARATOR.join(
            dict.fromkeys(h for h in (normalize(x) for x in hints or []) if h)
        ),
    }


def staging_ddl(schema_sql: str, products_table: str, staging_table: str) -> str:
    """DROP + CREATE for the staging table, copied from the live table's
    definition in db/schema.sql. Comment lines are dropped so the statement can
    be split on ";" line ends without tracking comment syntax."""
    code = "\n".join(
        line for line in schema_sql.splitlines() if not line.strip().startswith("--")
    )
    match = re.search(
        rf"CREATE TABLE IF NOT EXISTS `?{re.escape(products_table)}`?\s*(\(.*?;)",
        code,
        re.DOTALL,
    )
    if match is None:
        raise ValueError(f"no CREATE TABLE for {products_table!r} in the schema")
    return (
        f"DROP TABLE IF EXISTS `{staging_table}`;\n"
        f"CREATE TABLE `{staging_table}` {match.group(1)}\n"
    )


def build_products_sql(
    server_rows: list[dict[str, Any]],
    staging_table: str,
    max_statement_bytes: int,
    ddl: str = "",
) -> str:
    """REPLACE statements for the staging table, each at most max_statement_bytes
    (a single oversized row still gets its own statement). One statement for a
    whole catalog exceeds a shared host's max_allowed_packet and fails the load.
    `ddl` (see staging_ddl) is emitted first, so the file recreates the table."""
    def quote(value: Any) -> str:
        if isinstance(value, (int, float)):
            return str(value)
        # MySQL treats backslash as an escape inside string literals by default.
        return "'" + str(value).replace("\\", "\\\\").replace("'", "''") + "'"

    header = (
        f"REPLACE INTO `{staging_table}`\n"
        "    (" + ", ".join(_SERVER_COLUMNS) + ")\nVALUES\n"
    )
    statements: list[str] = []
    batch: list[str] = []
    size = len(header.encode("utf-8"))
    for row in server_rows:
        tup = "    (" + ", ".join(quote(row[col]) for col in _SERVER_COLUMNS) + ")"
        tup_size = len(tup.encode("utf-8")) + 2  # ",\n" or ";\n"
        if batch and size + tup_size > max_statement_bytes:
            statements.append(header + ",\n".join(batch) + ";\n")
            batch, size = [], len(header.encode("utf-8"))
        batch.append(tup)
        size += tup_size
    if batch:
        statements.append(header + ",\n".join(batch) + ";\n")
    return "SET NAMES utf8mb4;\n\n" + (ddl + "\n" if ddl else "") + "\n".join(statements)


# --- Orchestration ---------------------------------------------------------

def warn_malformed_features(products: list[dict[str, Any]]) -> int:
    """Report (stderr) and return how many `feature` fields failed to parse.
    Those products are still indexed, just without their feature titles."""
    malformed = [str(p.get("id")) for p in products if feature_titles(p.get("feature")) is None]
    if malformed:
        print(f"Warning: {len(malformed)} products have a malformed `feature` field "
              f"(ids {', '.join(malformed[:10])}{', ...' if len(malformed) > 10 else ''}); "
              "their feature titles are not indexed.", file=_sys.stderr)
    return len(malformed)


def build_bundle(
    products: list[dict[str, Any]],
    out_dir: str | Path,
    config: dict[str, Any],
    hints: dict[int, list[str]] | None = None,
) -> dict[str, Any]:
    out = Path(out_dir)
    out.mkdir(parents=True, exist_ok=True)
    # Read first: a malformed intent map fails the build before anything is written.
    intent_map = _keyword.load_intent_map(config["build"].get("intent_map_file", ""))

    products_table = config["build"]["products_table"]
    staging_table = f"{products_table}_new"

    desc_index_chars = int(config["build"].get("desc_index_chars", 0))
    hints = hints or {}
    server_rows = [to_server_row(p, desc_index_chars, hints.get(int(p["id"]))) for p in products]
    (out / "products.load.sql").write_text(
        build_products_sql(
            server_rows,
            staging_table,
            int(config["build"]["max_statement_bytes"]),
            staging_ddl(SCHEMA_PATH.read_text(encoding="utf-8"), products_table, staging_table),
        ),
        encoding="utf-8",
    )
    (out / "synonyms.json").write_text(
        json.dumps(_keyword.build_synonyms(server_rows), ensure_ascii=False, indent=2) + "\n",
        encoding="utf-8",
    )
    (out / "intent_map.json").write_text(
        json.dumps(intent_map, ensure_ascii=False, indent=2) + "\n", encoding="utf-8"
    )
    spellcheck = _keyword.build_spellcheck(server_rows)
    (out / "spellcheck.txt").write_text(
        "\n".join(_keyword.spellcheck_lines(spellcheck)) + "\n", encoding="utf-8"
    )
    (out / "keymap.json").write_text(
        json.dumps(_keyword.build_keymap(), ensure_ascii=False, indent=2) + "\n",
        encoding="utf-8",
    )
    # M50: the categories the panel's category priority page lists (empty without category_ids).
    (out / CATEGORIES_FILE).write_text(
        json.dumps(build_categories(products), ensure_ascii=False, indent=2) + "\n",
        encoding="utf-8",
    )

    # M44: query-side statistics (token weights, brand / platform lexicons). Both are optional on
    # the server; meta.json versions them so /reload can check the files against the code.
    token_df = _keyword.build_token_df(server_rows)
    (out / "token_df.json").write_text(
        json.dumps(token_df, ensure_ascii=False, separators=(",", ":")) + "\n", encoding="utf-8"
    )
    (out / "entities.json").write_text(
        json.dumps(_keyword.build_entities(server_rows), ensure_ascii=False, indent=2) + "\n",
        encoding="utf-8",
    )

    meta = {
        "normalization_version": int(config["model"]["normalization_version"]),
        "count": len(products),
        "built_at": datetime.now(UTC).isoformat(),
        "token_df_version": _keyword.TOKEN_DF_VERSION,
        "entities_version": _keyword.ENTITIES_VERSION,
    }
    (out / "meta.json").write_text(
        json.dumps(meta, ensure_ascii=False, indent=2) + "\n", encoding="utf-8"
    )
    return meta


def build_vps_vectors(
    products: list[dict[str, Any]],
    out_dir: str | Path,
    config: dict[str, Any],
    hints: dict[int, list[str]] | None = None,
) -> dict[str, Any]:
    """Product vectors for the VPS vector service (vps/README.md): vectors.bin,
    vectors.idx and meta.json in the bundle's format, embedded with
    config['vps_model']. meta.json carries the pooling and query prefix so the
    VPS can refuse vectors its query model would not match (contract 2)."""
    model = config["vps_model"]
    dim = int(model["dim"])
    passages = [
        compose_passage(
            p,
            int(config["build"]["desc_char_limit"]),
            int(config["build"].get("passage_char_limit", 0)),
            (hints or {}).get(int(p["id"])),
        )
        for p in products
    ]
    embedder = create_embedder(config, model)
    vectors = embed_passages(embedder, passages, model["passage_prefix"]).astype("<f4")
    if vectors.shape != (len(products), dim):
        raise ValueError(f"vectors shape {vectors.shape} != ({len(products)}, {dim})")

    out = Path(out_dir)
    out.mkdir(parents=True, exist_ok=True)
    vector_bytes = vectors.tobytes()
    (out / "vectors.bin").write_bytes(vector_bytes)
    (out / "vectors.idx").write_text(
        "".join(f"{int(p['id'])}\n" for p in products), encoding="utf-8"
    )
    meta = {
        "model": model["name"],
        "revision": model["revision"],
        "dim": dim,
        "pooling": model["pooling"],
        "query_prefix": model["query_prefix"],
        "passage_prefix": model["passage_prefix"],
        "count": len(products),
        "built_at": datetime.now(UTC).isoformat(),
        "checksum": hashlib.sha256(vector_bytes).hexdigest(),
        "embedder": config["embedder"],
    }
    min_products = int(config["build"].get("centroid_min_products", 20))
    centroid_ids, centroids = category_centroids(products, vectors, min_products)
    for name in (CENTROIDS_BIN, CENTROIDS_IDX):
        # A directory reused from an older build must not keep centroids meta.json does not list.
        (out / name).unlink(missing_ok=True)
    if centroid_ids:
        centroid_bytes = centroids.astype("<f4").tobytes()
        (out / CENTROIDS_BIN).write_bytes(centroid_bytes)
        (out / CENTROIDS_IDX).write_text("".join(f"{cid}\n" for cid in centroid_ids),
                                         encoding="utf-8")
        meta["centroids"] = {
            "count": len(centroid_ids),
            "min_products": min_products,
            "checksum": hashlib.sha256(centroid_bytes).hexdigest(),
        }
    (out / "meta.json").write_text(
        json.dumps(meta, ensure_ascii=False, indent=2) + "\n", encoding="utf-8"
    )
    return meta


def category_centroids(
    products: list[dict[str, Any]], vectors: np.ndarray, min_products: int
) -> tuple[list[int], np.ndarray]:
    """Category centroids (M52): for every category id holding at least `min_products` products, the
    L2-normalized mean of their product vectors (the same rows vectors.bin holds: no second
    embedding pass). Returns the ids, ascending, and a (len(ids), dim) float32 array; a catalog
    without `category_ids` gives no centroid. A mean of exactly zero (vectors cancelling) is
    skipped."""
    rows: dict[int, list[int]] = {}
    for row, product in enumerate(products):
        for cid in dict.fromkeys(category_ids(product)):
            rows.setdefault(cid, []).append(row)
    ids: list[int] = []
    means: list[np.ndarray] = []
    for cid in sorted(rows):
        if len(rows[cid]) < max(1, min_products):
            continue
        mean = vectors[rows[cid]].astype(np.float64).mean(axis=0)
        norm = float(np.linalg.norm(mean))
        if norm == 0.0 or not np.isfinite(norm):
            continue
        ids.append(cid)
        means.append((mean / norm).astype(np.float32))
    dim = vectors.shape[1] if vectors.ndim == 2 else 0
    return ids, (np.vstack(means) if means else np.zeros((0, dim), dtype=np.float32))


def read_hints(cache: str | None, products: list[dict[str, Any]]) -> dict[int, list[str]]:
    """The --enrich cache's hints of these products ({} without --enrich); a missing cache is an
    error, not a silent build without hints."""
    if not cache:
        return {}
    if not Path(cache).is_file():
        raise ValueError(f"enrichment cache not found: {cache}")
    hints = _enrich.load_hints(cache, products)
    print(f"Enrichment: hints for {len(hints)} of {len(products)} products from {cache}")
    return hints


def main(argv: list[str] | None = None) -> int:
    parser = argparse.ArgumentParser(description="Build the search index bundle.")
    source = parser.add_mutually_exclusive_group(required=True)
    source.add_argument("--sql", help="Path to a SQL export (INSERT statements).")
    source.add_argument("--csv", help="Path to a CSV export with the documented columns.")
    parser.add_argument("--out", help="Output bundle directory (cPanel).")
    parser.add_argument("--vps-out", help="Output directory for the VPS product vectors "
                                          "(vps/README.md).")
    parser.add_argument("--intent-map", help="Intent map file (default SEARCH_INTENT_MAP_FILE, "
                                             "else pipeline/intent_map.json).")
    parser.add_argument("--enrich", metavar="CACHE",
                        help="Enrichment cache of enrich.py (M51): its hints go into the "
                             "normalized_hints column and the VPS passage.")
    args = parser.parse_args(argv)
    if not (args.out or args.vps_out):
        parser.error("give --out, --vps-out, or both")

    config = pipeline_config.load()
    config["model"]["normalization_version"] = NORMALIZATION_VERSION
    if args.intent_map:
        if not Path(args.intent_map).is_file():
            parser.error(f"intent map file not found: {args.intent_map}")
        config["build"]["intent_map_file"] = args.intent_map
    try:
        _keyword.load_intent_map(config["build"]["intent_map_file"])
    except ValueError as exc:
        parser.error(str(exc))
    products = read_products(args.sql or args.csv)
    if not products:
        parser.error("no products found in the input")

    warn_malformed_features(products)
    try:
        hints = read_hints(args.enrich, products)
    except (OSError, ValueError) as exc:
        parser.error(str(exc))
    if args.out:
        meta = build_bundle(products, args.out, config, hints)
        print(f"Built bundle: {meta['count']} products")
    if args.vps_out:
        meta = build_vps_vectors(products, args.vps_out, config, hints)
        print(f"Built VPS vectors: {meta['count']} products, {meta['model']}, "
              f"dim {meta['dim']}, embedder {meta['embedder']}, "
              f"{meta.get('centroids', {}).get('count', 0)} category centroids")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
