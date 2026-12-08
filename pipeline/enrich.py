"""Offline product enrichment (M51): short Persian shopper keywords per product.

    python pipeline/enrich.py --csv export.csv --cache enrich_cache.json [--limit N] [--dry-run]

Asks an LLM (the ALIAS_LLM_* settings of gen_aliases.py) for
up to ENRICH_MAX_HINTS short Persian words a shopper might type for each product
that are not already in its text ("کامیونی" for a truck simulator). The answers
go to a JSON cache, written after every batch, so a crash or a rerun never asks
for a product twice: an entry is reused while its key (product id + sha1 of
title_fa, title_en, category, brand) is unchanged. build.py / release.py
--enrich CACHE read the cache into the bundle's `normalized_hints` column
(docs/PIPELINE.md). It runs at prep time only; search never calls it. Stdlib only.
"""

from __future__ import annotations

# Same stdlib `keyword` shadowing guard as build.py (this directory is
# sys.path[0] when run as a script).
import os as _os
import sys as _sys

_HERE = _os.path.dirname(_os.path.abspath(__file__))
if _sys.path and _os.path.abspath(_sys.path[0]) == _HERE:
    _sys.path.pop(0)
    import importlib

    importlib.import_module("keyword")
    _sys.path.insert(0, _HERE)

import argparse
import hashlib
import json
import re
import tempfile
import time
from collections.abc import Callable
from pathlib import Path
from typing import Any

import config as pipeline_config
from gen_aliases import FatalLLMError, usage_line
from normalize import normalize

PROMPT_PATH = Path(__file__).with_name("enrich_prompt.txt")
CACHE_VERSION = 1
_PERSIAN = re.compile(r"[آ-ی]")
_LATIN = re.compile(r"[A-Za-z]")
_TOKEN = re.compile(r"[^\W_]+")

# A chat client: (system prompt, user prompt) -> the model's text reply.
LLMClient = Callable[[str, str], str]


# --- Product text ------------------------------------------------------------


def _category(product: dict[str, Any]) -> str:
    # db_export.py joins several category names with " | " (build.CATEGORY_SEPARATOR).
    return " / ".join(
        part.strip() for part in str(product.get("category") or "").split(" | ") if part.strip()
    )


def product_key(product: dict[str, Any]) -> str:
    """The cache key: product id + sha1 of the fields the answer depends on."""
    fields = [str(product.get(name) or "").strip() for name in ("title_fa", "title_en", "brand")]
    fields.insert(2, _category(product))
    digest = hashlib.sha1("\x1f".join(fields).encode("utf-8")).hexdigest()
    return f"{int(product['id'])}:{digest}"


def product_words(product: dict[str, Any]) -> set[str]:
    """Normalized words already in the product text: a hint made only of these adds nothing."""
    fields = ("title_fa", "title_en", "brand", "category", "tags", "model", "desc",
              "attributes", "feature")
    text = " ".join(str(product.get(name) or "") for name in fields)
    return set(_TOKEN.findall(normalize(text)))


def prompt_item(product: dict[str, Any]) -> dict[str, str]:
    return {
        "id": str(int(product["id"])),
        "title_fa": str(product.get("title_fa") or "").strip(),
        "title_en": str(product.get("title_en") or "").strip(),
        "brand": str(product.get("brand") or "").strip(),
        "category": _category(product),
    }


# --- Validation --------------------------------------------------------------


def clean_hints(
    raw: Any, product: dict[str, Any], settings: dict[str, Any]
) -> list[str]:
    """The model's hints for one product that pass: Persian script, no Latin, at most
    max_words words and max_chars characters, not a generic word, adding at least one word
    the product's text does not hold, distinct after normalization; at most max_hints."""
    if not isinstance(raw, list):
        return []
    blocked = {normalize(word) for word in settings["blocklist"]}
    known = product_words(product)
    kept: list[str] = []
    seen: set[str] = set()
    for value in raw:
        if not isinstance(value, str):
            continue
        hint = " ".join(value.split())
        key = normalize(hint)
        words = _TOKEN.findall(key)
        if (
            not hint or len(hint) > settings["max_chars"] or not words
            or len(words) > settings["max_words"] or not _PERSIAN.search(hint)
            or _LATIN.search(hint) or key in seen or key in blocked
            or all(word in known or word in blocked for word in words)
        ):
            continue
        seen.add(key)
        kept.append(hint)
        if len(kept) >= settings["max_hints"]:
            break
    return kept


def parse_reply(text: str) -> dict[str, Any]:
    """The JSON object {id: [hint, ...]} out of a reply (code fences tolerated)."""
    match = re.search(r"\{.*\}", text, re.DOTALL)
    if not match:
        raise ValueError("no JSON object in the reply")
    try:
        data = json.loads(match.group(0))
    except json.JSONDecodeError as exc:
        raise ValueError(f"invalid JSON in the reply: {exc}") from exc
    if not isinstance(data, dict):
        raise ValueError("reply is not a JSON object")
    return data


# --- Cache -------------------------------------------------------------------


def read_cache(path: str | Path) -> dict[str, list[str]]:
    """key -> hints. A missing file is an empty cache; a corrupt one raises ValueError
    (never silently overwritten: it holds paid answers)."""
    path = Path(path)
    if not path.is_file():
        return {}
    try:
        data = json.loads(path.read_text(encoding="utf-8"))
    except json.JSONDecodeError as exc:
        raise ValueError(f"{path}: invalid JSON: {exc}") from exc
    entries = data.get("entries") if isinstance(data, dict) else None
    if not isinstance(entries, dict):
        raise ValueError(f"{path}: not an enrichment cache")
    return {
        str(key): [h for h in hints if isinstance(h, str)]
        for key, hints in entries.items() if isinstance(hints, list)
    }


def write_cache(path: str | Path, entries: dict[str, list[str]]) -> None:
    """Atomic: a temporary file in the same folder renamed over the cache."""
    path = Path(path)
    path.parent.mkdir(parents=True, exist_ok=True)
    body = json.dumps(
        {"version": CACHE_VERSION, "entries": dict(sorted(entries.items()))},
        ensure_ascii=False, indent=1,
    ) + "\n"
    handle, temp = tempfile.mkstemp(prefix=".enrich-", suffix=".tmp", dir=path.parent)
    try:
        with _os.fdopen(handle, "w", encoding="utf-8") as out:
            out.write(body)
        _os.replace(temp, path)
    except BaseException:
        Path(temp).unlink(missing_ok=True)
        raise


def load_hints(path: str | Path, products: list[dict[str, Any]]) -> dict[int, list[str]]:
    """The cached hints of these products (build.py --enrich): an entry whose key no longer
    matches the product (its title, brand or category changed) is ignored."""
    cache = read_cache(path)
    hints: dict[int, list[str]] = {}
    for product in products:
        found = cache.get(product_key(product))
        if found:
            hints[int(product["id"])] = found
    return hints


# --- Run ---------------------------------------------------------------------


def enrich(
    products: list[dict[str, Any]],
    cache_path: str | Path,
    client: LLMClient,
    settings: dict[str, Any],
    sleep: Callable[[float], None] = time.sleep,
    log: Callable[[str], None] = print,
    prices: tuple[float | None, float | None] = (None, None),
) -> dict[str, Any]:
    """Ask for every product not in the cache, a batch at a time, the cache written after
    each batch. A batch that still fails after `retries` attempts (backoff 2, 4, 8.. s) is
    counted as failed and asked again on the next run. A FatalLLMError (bad key, model,
    request, credit or spend limit) stops the run at once: stats["fatal"] holds the message,
    stats["not_asked"] the products left; everything answered so far is in the cache."""
    cache = read_cache(cache_path)
    todo = [p for p in products if product_key(p) not in cache]
    stats: dict[str, Any] = {"products": len(products), "cached": len(products) - len(todo),
                             "enriched": 0, "empty": 0, "failed": 0, "not_asked": 0,
                             "fatal": ""}

    def spent() -> str:
        line = usage_line(client, *prices)
        return f"; {line}" if line else ""

    system = PROMPT_PATH.read_text(encoding="utf-8")
    size = max(1, int(settings["batch_size"]))
    total = (len(todo) + size - 1) // size
    for number, start in enumerate(range(0, len(todo), size), start=1):
        batch = todo[start:start + size]
        reply = None
        for attempt in range(int(settings["retries"]) + 1):
            try:
                reply = parse_reply(client(system, json.dumps(
                    [prompt_item(p) for p in batch], ensure_ascii=False)))
                break
            except FatalLLMError as exc:
                stats["fatal"] = str(exc)
                stats["not_asked"] = len(todo) - start
                log(f"batch {number}/{total}: stopped ({exc}){spent()}")
                return stats
            except (ValueError, OSError, KeyError) as exc:
                log(f"batch {number}/{total}: attempt {attempt + 1} failed ({exc})")
                if attempt < int(settings["retries"]):
                    sleep(float(settings["backoff_seconds"]) * (2 ** attempt))
        if reply is None:
            stats["failed"] += len(batch)
            log(f"batch {number}/{total}: failed, asked again on the next run{spent()}")
            continue
        found = 0
        for product in batch:
            answer = reply.get(str(int(product["id"])))
            if answer is None:
                stats["failed"] += 1  # not answered: asked again next run
                continue
            hints = clean_hints(answer, product, settings)
            cache[product_key(product)] = hints
            found += bool(hints)
            stats["enriched" if hints else "empty"] += 1
        write_cache(cache_path, cache)
        log(f"batch {number}/{total}: {len(batch)} products, {found} with hints{spent()}")
    return stats


def main(
    argv: list[str] | None = None,
    client: LLMClient | None = None,
    sleep: Callable[[float], None] = time.sleep,
) -> int:
    config = pipeline_config.load()
    llm, settings = config["alias_llm"], config["enrich"]
    parser = argparse.ArgumentParser(description="Ask an LLM for Persian shopper keywords.")
    parser.add_argument("--csv", required=True, help="export.csv (pipeline/db_export.py).")
    parser.add_argument("--cache", required=True, help="Enrichment cache (JSON), read and updated.")
    parser.add_argument("--limit", type=int, default=0,
                        help="Only the first N products not yet cached (0 = all).")
    parser.add_argument("--dry-run", action="store_true",
                        help="Count what would be asked; call nothing, write nothing.")
    args = parser.parse_args(argv)

    import build  # heavy import, only needed to read the export

    products = build.read_products(args.csv)
    try:
        cache = read_cache(args.cache)
    except ValueError as exc:
        parser.error(str(exc))
    todo = [p for p in products if product_key(p) not in cache]
    if args.limit:
        todo = todo[:args.limit]
    if args.dry_run:
        batches = (len(todo) + settings["batch_size"] - 1) // max(1, settings["batch_size"])
        print(f"dry run: {len(products)} products, {len(products) - len(todo)} cached "
              f"(limit applied: {len(todo)} to ask) in {batches} batches; nothing written")
        return 0
    if client is None:
        import gen_aliases

        try:
            client = gen_aliases.client_from_settings(llm)
        except ValueError as exc:
            parser.error(str(exc))
    stats = enrich(todo, args.cache, client, settings, sleep,
                   prices=(llm.get("price_in"), llm.get("price_out")))
    cached = len(products) - len([p for p in products if product_key(p) not in cache])
    spent = usage_line(client, llm.get("price_in"), llm.get("price_out"))
    print(f"{'stopped' if stats['fatal'] else 'done'}: {stats['enriched']} products enriched, "
          f"{stats['empty'] + cached} skipped ({cached} already cached, {stats['empty']} without "
          f"a hint), {stats['failed']} failed, {stats['not_asked']} not asked; cache {args.cache}")
    if spent:
        print(f"usage: {spent}")
    if stats["fatal"]:
        print(f"error: run stopped, the cache keeps every answer so far; fix this and rerun the "
              f"same command to resume: {stats['fatal']}", file=_sys.stderr)
        return 1
    return 1 if stats["failed"] else 0


if __name__ == "__main__":
    raise SystemExit(main())
