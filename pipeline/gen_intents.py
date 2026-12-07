"""Offline intent-map candidate generator (M51).

    python pipeline/gen_intents.py --queries-file zero.csv --categories categories.json
        [--tags tags.txt] [--out intent_map.generated.json] [--limit N]

Asks an OpenAI-compatible LLM (the ALIAS_LLM_* settings of gen_aliases.py) which
of the shop's categories and tags each zero- or low-result query means, and
writes CANDIDATES in the intent map format ({"<key>": {"category_ids": [..],
"tags": [..]}}) for the admin panel's intent page ("Import candidates"), where
the owner reviews and accepts them. Only ids of --categories (the bundle's
categories.json) and tags of --tags (one per line) survive; anything else the
model answers is dropped. It never writes a live file; search never calls it.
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
import json
from pathlib import Path
from typing import Any

import config as pipeline_config
import gen_aliases
from normalize import normalize

PROMPT_PATH = Path(__file__).with_name("gen_intents_prompt.txt")
# The server's IntentMap::MAX_KEY_WORDS: a longer key is refused by the panel.
MAX_KEY_WORDS = 4
MAX_IDS = 3
MAX_TAGS = 5


def intent_key(text: str) -> str:
    """The normalized key form the server matches (IntentMap::key)."""
    return " ".join(gen_aliases._keyword.tokenize(normalize(text)))


def read_categories(path: str | Path) -> dict[int, str]:
    """id -> name from the bundle's categories.json ([{"id", "name", "products"}, ...])."""
    data = json.loads(Path(path).read_text(encoding="utf-8"))
    if not isinstance(data, list):
        raise ValueError(f"{path}: expected the bundle's categories.json (a list)")
    out: dict[int, str] = {}
    for item in data:
        if isinstance(item, dict) and isinstance(item.get("id"), int) and item.get("name"):
            out[int(item["id"])] = str(item["name"])
    return out


def read_tags(path: str | Path | None) -> dict[str, str]:
    """normalized tag -> the tag as written, one per line (blank lines ignored)."""
    if not path:
        return {}
    tags: dict[str, str] = {}
    for line in Path(path).read_text(encoding="utf-8-sig").splitlines():
        name = " ".join(line.split())
        key = intent_key(name)
        if key and key not in tags:
            tags[key] = name
    return tags


def filter_entry(
    raw: Any, categories: dict[int, str], tags: dict[str, str]
) -> dict[str, list[Any]]:
    """Only known category ids and known tags (normalized); {} when nothing is left."""
    if not isinstance(raw, dict):
        return {}
    ids = [v for v in raw.get("category_ids") or [] if isinstance(v, int)
           and not isinstance(v, bool) and v in categories]
    names = [intent_key(v) for v in raw.get("tags") or [] if isinstance(v, str)]
    entry: dict[str, list[Any]] = {}
    if ids:
        entry["category_ids"] = sorted(dict.fromkeys(ids))[:MAX_IDS]
    known = [n for n in dict.fromkeys(names) if n in tags][:MAX_TAGS]
    if known:
        entry["tags"] = known
    return entry


def generate(
    queries: list[str],
    categories: dict[int, str],
    tags: dict[str, str],
    client: gen_aliases.LLMClient,
    batch_size: int,
) -> dict[str, dict[str, list[Any]]]:
    """Candidates keyed by the normalized query. A bad batch reply is skipped (stderr)."""
    system = PROMPT_PATH.read_text(encoding="utf-8")
    context = {
        "categories": [{"id": cid, "name": name} for cid, name in sorted(categories.items())],
        "tags": sorted(tags.values()),
    }
    out: dict[str, dict[str, list[Any]]] = {}
    for number, batch in enumerate(gen_aliases.batches(queries, batch_size), start=1):
        try:
            reply = gen_aliases.parse_reply(client(system, json.dumps(
                {**context, "queries": batch}, ensure_ascii=False)))
        except (ValueError, OSError, KeyError) as exc:
            print(f"batch {number}: skipped ({exc})", file=_sys.stderr)
            continue
        for query in batch:
            key = intent_key(query)
            entry = filter_entry(reply.get(query), categories, tags)
            if key and entry and len(key.split()) <= MAX_KEY_WORDS and key not in out:
                out[key] = entry
    return out


def main(argv: list[str] | None = None, client: gen_aliases.LLMClient | None = None) -> int:
    settings = pipeline_config.load()["alias_llm"]
    parser = argparse.ArgumentParser(description="Generate intent map candidates.")
    parser.add_argument("--queries-file", required=True, metavar="CSV",
                        help="Zero-result export of server/tools/logs-export.php --grouped.")
    parser.add_argument("--categories", required=True,
                        help="The bundle's categories.json (ids and names).")
    parser.add_argument("--tags", help="Tags the model may use, one per line.")
    parser.add_argument("--out", default="intent_map.generated.json", help="Candidate file.")
    parser.add_argument("--limit", type=int, default=0, help="Only the first N queries (0 = all).")
    args = parser.parse_args(argv)

    try:
        queries = gen_aliases.read_queries_file(args.queries_file, settings["max_name_chars"])
        categories = read_categories(args.categories)
        tags = read_tags(args.tags)
    except (OSError, ValueError) as exc:
        parser.error(str(exc))
    if args.limit:
        queries = queries[:args.limit]
    if client is None:
        if not all(settings[k] for k in ("base_url", "model", "api_key")):
            parser.error("set ALIAS_LLM_BASE_URL, ALIAS_LLM_MODEL and ALIAS_LLM_API_KEY")
        client = gen_aliases.openai_client(settings["base_url"], settings["model"],
                                           settings["api_key"])
    candidates = generate(queries, categories, tags, client, settings["batch_size"])
    Path(args.out).write_text(
        json.dumps(candidates, ensure_ascii=False, indent=2) + "\n", encoding="utf-8"
    )
    print(f"{len(queries)} queries -> {len(candidates)} candidates in {args.out}; paste them "
          "into the admin panel's intent page (Import candidates)")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
