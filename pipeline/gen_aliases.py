"""Offline alias generator (M25): English catalog names -> Persian spellings.

    python pipeline/gen_aliases.py --csv export.csv [--queries zero_results.txt]
        [--out aliases.generated.json] [--limit N]
    python pipeline/gen_aliases.py --queries-file zero.csv [--csv export.csv]
    python pipeline/gen_aliases.py --merge [aliases.generated.json]

Step 1 asks an LLM (an OpenAI-compatible endpoint or the Claude API, chosen by
ALIAS_LLM_PROVIDER) for the Persian spellings shoppers type for each distinct
English brand / title_en (and optional zero-result queries) and writes
CANDIDATES to aliases.generated.json for human review. With
--queries-file (M36) it also takes the zero-result queries exported by
server/tools/logs-export.php (--grouped CSV, a normalized_q column) and asks the
model for the other forms of each (official English name, other Persian
spellings): the loop that closes real gaps. Step 2
(--merge) folds the reviewed file into aliases.json. It runs at prep time only;
search never calls it. aliases.json is never written without --merge.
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
import csv
import importlib.util
import json
import re
import time
import urllib.error
import urllib.request
from collections.abc import Callable, Iterable
from pathlib import Path
from typing import Any

import config as pipeline_config
from normalize import normalize

_kw_spec = importlib.util.spec_from_file_location(
    "catalog_keyword", Path(__file__).with_name("keyword.py")
)
assert _kw_spec is not None and _kw_spec.loader is not None
_keyword = importlib.util.module_from_spec(_kw_spec)
_kw_spec.loader.exec_module(_keyword)

PROMPT_PATH = Path(__file__).with_name("gen_aliases_prompt.txt")
QUERIES_PROMPT_PATH = Path(__file__).with_name("gen_aliases_queries_prompt.txt")
_PERSIAN = re.compile(r"[؀-ۿ]")
_LATIN = re.compile(r"[a-z]")
_LETTER = re.compile(r"[^\W\d_]")

# A chat client: (system prompt, user prompt) -> the model's text reply.
LLMClient = Callable[[str, str], str]


# --- Input -------------------------------------------------------------------


def clean_name(raw: str | None, max_chars: int) -> str:
    """Whitespace-collapsed name, or "" for noise: too short or long, no Latin
    letters (pure numbers, Persian-only text) or a single character."""
    name = " ".join((raw or "").split())
    if not 2 <= len(name) <= max_chars or not _LATIN.search(name.lower()):
        return ""
    return name


def collect_names(
    rows: Iterable[dict[str, Any]], queries: Iterable[str], max_chars: int
) -> list[str]:
    """Distinct brand / title_en names, then queries, de-duplicated by their
    normalized form (first spelling wins), noise dropped, order kept."""
    seen: set[str] = set()
    names: list[str] = []

    def add(raw: str | None) -> None:
        name = clean_name(raw, max_chars)
        key = normalize(name)
        if name and key and key not in seen:
            seen.add(key)
            names.append(name)

    for row in rows:
        add(row.get("brand"))
        add(row.get("title_en"))
    for query in queries:
        add(query)
    return names


def read_queries_file(path: str | Path, max_chars: int) -> list[str]:
    """Queries from a logs-export.php CSV: the `normalized_q` column (as the
    --grouped export has it, most searched first) or, for a raw export, `raw_q`.
    UTF-8 with or without a BOM. Distinct after normalization, empty and
    over-long ones dropped, file order kept. Unlike clean_name this keeps
    Persian-only queries: they are exactly the gaps."""
    with open(path, encoding="utf-8-sig", newline="") as handle:
        reader = csv.DictReader(handle)
        fields = reader.fieldnames or []
        column = next((c for c in ("normalized_q", "raw_q") if c in fields), None)
        if column is None:
            raise ValueError(f"{path}: expected a normalized_q (or raw_q) column")
        seen: set[str] = set()
        queries: list[str] = []
        for row in reader:
            text = " ".join((row.get(column) or "").split())
            key = normalize(text)
            if key and len(text) <= max_chars and key not in seen:
                seen.add(key)
                queries.append(text)
    return queries


def batches(names: list[str], size: int) -> list[list[str]]:
    return [names[i:i + size] for i in range(0, len(names), size)]


# --- LLM ---------------------------------------------------------------------


def openai_client(base_url: str, model: str, api_key: str, timeout: int = 120) -> LLMClient:
    """Minimal OpenAI-compatible /chat/completions client (no extra dependency)."""
    url = base_url.rstrip("/") + "/chat/completions"

    def call(system: str, user: str) -> str:
        body = json.dumps({
            "model": model,
            "temperature": 0,
            "messages": [
                {"role": "system", "content": system},
                {"role": "user", "content": user},
            ],
        }).encode("utf-8")
        request = urllib.request.Request(url, data=body, headers={
            "Content-Type": "application/json",
            "Authorization": f"Bearer {api_key}",
        })
        with urllib.request.urlopen(request, timeout=timeout) as response:  # noqa: S310
            data = json.loads(response.read().decode("utf-8"))
        return str(data["choices"][0]["message"]["content"])

    return call


ANTHROPIC_URL = "https://api.anthropic.com/v1/messages"
ANTHROPIC_VERSION = "2023-06-01"
# 429 rate limited, 529 overloaded: worth waiting for; anything else is raised at once.
_RETRY_STATUS = (429, 529)
_MAX_RETRY_WAIT = 120.0


def _retry_wait(error: urllib.error.HTTPError, attempt: int) -> float:
    """The server's retry-after (seconds) when it sends one, else 2, 4, 8.. s."""
    header = error.headers.get("retry-after") if error.headers else None
    try:
        wait = float(header) if header is not None else 2.0 ** (attempt + 1)
    except ValueError:  # an HTTP date: not worth parsing for a prep-time script
        wait = 2.0 ** (attempt + 1)
    return min(max(wait, 0.0), _MAX_RETRY_WAIT)


def anthropic_client(
    model: str,
    api_key: str,
    max_tokens: int = 2048,
    timeout: int = 120,
    retries: int = 4,
    sleep: Callable[[float], None] = time.sleep,
) -> LLMClient:
    """Minimal Claude Messages API client (stdlib only, fixed endpoint). No temperature,
    top_p or thinking setting is sent: the model's defaults apply. Retries HTTP 429 / 529
    up to `retries` times, honouring retry-after; returns the first text block."""

    def call(system: str, user: str) -> str:
        body = json.dumps({
            "model": model,
            "max_tokens": max_tokens,
            "system": system,
            "messages": [{"role": "user", "content": user}],
        }).encode("utf-8")
        headers = {
            "x-api-key": api_key,
            "anthropic-version": ANTHROPIC_VERSION,
            "content-type": "application/json",
        }
        for attempt in range(retries + 1):
            request = urllib.request.Request(ANTHROPIC_URL, data=body, headers=headers)
            try:
                with urllib.request.urlopen(request, timeout=timeout) as response:  # noqa: S310
                    data = json.loads(response.read().decode("utf-8"))
                break
            except urllib.error.HTTPError as error:
                if error.code not in _RETRY_STATUS or attempt >= retries:
                    raise
                sleep(_retry_wait(error, attempt))
        for block in data.get("content") or []:
            if isinstance(block, dict) and block.get("type") == "text":
                return str(block.get("text", ""))
        raise ValueError(f"no text in the reply (stop_reason {data.get('stop_reason')})")

    return call


def client_from_settings(settings: dict[str, Any]) -> LLMClient:
    """The client the ALIAS_LLM_* settings name; ValueError says which variable is missing."""
    provider = str(settings.get("provider") or "openai").strip().lower()
    if provider == "anthropic":
        if not (settings["model"] and settings["api_key"]):
            raise ValueError("set ALIAS_LLM_MODEL and ALIAS_LLM_API_KEY "
                             "(ALIAS_LLM_PROVIDER=anthropic)")
        return anthropic_client(settings["model"], settings["api_key"],
                                int(settings.get("max_tokens") or 2048))
    if provider != "openai":
        raise ValueError(f"ALIAS_LLM_PROVIDER must be openai or anthropic, not {provider!r}")
    if not all(settings[k] for k in ("base_url", "model", "api_key")):
        raise ValueError("set ALIAS_LLM_BASE_URL, ALIAS_LLM_MODEL and ALIAS_LLM_API_KEY")
    return openai_client(settings["base_url"], settings["model"], settings["api_key"])


def parse_reply(text: str) -> dict[str, list[Any]]:
    """The JSON object {english: [persian, ...]} out of a reply (code fences
    tolerated). Anything else raises ValueError."""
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


def validate_variants(
    english: str, variants: Any, max_variants: int, max_chars: int
) -> list[str]:
    """Persian spellings worth keeping: strings with Persian letters, within the
    length cap, distinct after normalization from each other and the English
    name; at most max_variants."""
    if not isinstance(variants, list):
        return []
    seen = {normalize(english)}
    kept: list[str] = []
    for variant in variants:
        if not isinstance(variant, str):
            continue
        text = " ".join(variant.split())
        key = normalize(text)
        if not text or len(text) > max_chars or not _PERSIAN.search(text) or key in seen:
            continue
        seen.add(key)
        kept.append(text)
        if len(kept) >= max_variants:
            break
    return kept


def validate_alternatives(
    query: str, variants: Any, max_variants: int, max_chars: int
) -> list[str]:
    """Other forms of a zero-result query worth keeping: strings with letters in
    either script, within the length cap, distinct after normalization from each
    other and the query; at most max_variants."""
    if not isinstance(variants, list):
        return []
    seen = {normalize(query)}
    kept: list[str] = []
    for variant in variants:
        if not isinstance(variant, str):
            continue
        text = " ".join(variant.split())
        key = normalize(text)
        if not text or len(text) > max_chars or not _LETTER.search(text) or key in seen:
            continue
        seen.add(key)
        kept.append(text)
        if len(kept) >= max_variants:
            break
    return kept


def generate(
    names: list[str],
    client: LLMClient,
    settings: dict[str, Any],
    prompt_path: Path = PROMPT_PATH,
    validate: Callable[[str, Any, int, int], list[str]] = validate_variants,
) -> list[list[str]]:
    """Candidate groups [name, *variants] for every name the model answered
    validly. A bad batch reply is skipped (reported on stderr), not fatal."""
    system = prompt_path.read_text(encoding="utf-8")
    groups: list[list[str]] = []
    for number, batch in enumerate(batches(names, settings["batch_size"]), start=1):
        try:
            reply = parse_reply(client(system, json.dumps(batch, ensure_ascii=False)))
        except (ValueError, OSError, KeyError) as exc:
            print(f"batch {number}: skipped ({exc})", file=_sys.stderr)
            continue
        for name in batch:
            variants = validate(
                name, reply.get(name), settings["max_variants"], settings["max_variant_chars"]
            )
            if variants:
                groups.append([name, *variants])
    return groups


# --- Merge -------------------------------------------------------------------


def merge_groups(existing: list[list[str]], candidates: list[list[str]]) -> list[list[str]]:
    """Fold candidate groups into the existing ones. A candidate whose
    normalized terms are all known to one group adds nothing; one that shares a
    term with an existing group extends that group with its new terms; the rest
    are appended. Existing groups and their spelling are never reordered."""
    merged = [list(group) for group in existing]
    index: dict[str, int] = {}
    for position, group in enumerate(merged):
        for term in group:
            index.setdefault(_term_key(term), position)

    for candidate in candidates:
        terms = [t for t in candidate if _term_key(t)]
        target = next((index[_term_key(t)] for t in terms if _term_key(t) in index), None)
        if target is None:
            merged.append([])
            target = len(merged) - 1
        for term in terms:
            key = _term_key(term)
            if key not in index:
                index[key] = target
                merged[target].append(term)
    return [group for group in merged if len(group) > 1]


def _term_key(term: str) -> str:
    return " ".join(_keyword.tokenize(normalize(term)))


# --- CLI ---------------------------------------------------------------------


def _read_json_groups(path: Path) -> list[list[str]]:
    data = json.loads(path.read_text(encoding="utf-8")) if path.is_file() else []
    if not isinstance(data, list) or not all(
        isinstance(g, list) and all(isinstance(t, str) for t in g) for g in data
    ):
        raise ValueError(f"{path}: expected a list of groups of strings")
    return data


def _write_groups(path: Path, groups: list[list[str]]) -> None:
    lines = [json.dumps(group, ensure_ascii=False) for group in groups]
    path.write_text("[\n  " + ",\n  ".join(lines) + "\n]\n" if lines else "[]\n", encoding="utf-8")


def _read_queries(path: str | None) -> list[str]:
    if not path:
        return []
    return [ln.strip() for ln in Path(path).read_text(encoding="utf-8").splitlines() if ln.strip()]


def main(argv: list[str] | None = None, client: LLMClient | None = None) -> int:
    settings = pipeline_config.load()["alias_llm"]
    default_out = Path(__file__).with_name("aliases.generated.json")
    parser = argparse.ArgumentParser(description="Generate Persian alias candidates.")
    parser.add_argument("--csv", help="export.csv (columns brand, title_en).")
    parser.add_argument("--queries", help="Text file, one zero-result query per line.")
    parser.add_argument("--queries-file", metavar="CSV",
                        help="Zero-result export of server/tools/logs-export.php --grouped "
                             "(a normalized_q column); asks for the other forms of each query.")
    parser.add_argument("--out", default=str(default_out), help="Candidate file.")
    parser.add_argument("--limit", type=int, default=0, help="Only the first N names (0 = all).")
    parser.add_argument("--merge", nargs="?", const=str(default_out), metavar="CANDIDATES",
                        help="Fold a reviewed candidate file into the alias file.")
    parser.add_argument("--aliases", default=pipeline_config.load()["build"]["aliases_file"],
                        help="Alias file --merge updates (default SEARCH_ALIASES_FILE).")
    args = parser.parse_args(argv)

    if args.merge:
        aliases = Path(args.aliases)
        existing = _read_json_groups(aliases)
        merged = merge_groups(existing, _read_json_groups(Path(args.merge)))
        _write_groups(aliases, merged)
        _keyword.load_aliases(aliases)  # fail now, not at the next build
        print(f"merged into {aliases}: {len(existing)} -> {len(merged)} groups")
        return 0

    if not args.csv and not args.queries_file:
        parser.error("--csv or --queries-file is required unless --merge is given")
    if client is None:
        try:
            client = client_from_settings(settings)
        except ValueError as exc:
            parser.error(str(exc))

    names: list[str] = []
    groups: list[list[str]] = []
    if args.csv:
        import build  # heavy import, only needed to read the export

        names = collect_names(build.read_products(args.csv), _read_queries(args.queries),
                              settings["max_name_chars"])
        if args.limit:
            names = names[:args.limit]
        groups = generate(names, client, settings)

    gaps: list[str] = []
    if args.queries_file:
        try:
            gaps = read_queries_file(args.queries_file, settings["max_name_chars"])
        except (OSError, ValueError) as exc:
            parser.error(str(exc))
        if args.limit:
            gaps = gaps[:args.limit]
        groups += generate(gaps, client, settings, QUERIES_PROMPT_PATH, validate_alternatives)

    _write_groups(Path(args.out), groups)
    print(f"{len(names) + len(gaps)} names -> {len(groups)} candidate groups in {args.out}; "
          "review, then run with --merge")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
