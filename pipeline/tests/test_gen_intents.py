"""Tests for gen_intents.py (M51) with a mocked LLM client (no network, no key)."""

from __future__ import annotations

import json
from pathlib import Path

import gen_intents as gi

CATEGORIES = {8: "بازی کامپیوتر", 10: "لوازم جانبی"}
TAGS = {"truck simulator": "Truck Simulator", "فرمان بازی": "فرمان بازی"}


def fake_client(reply: dict):
    seen: list[dict] = []

    def client(system: str, user: str) -> str:
        seen.append(json.loads(user))
        return "```json\n" + json.dumps(reply, ensure_ascii=False) + "\n```"

    client.seen = seen  # type: ignore[attr-defined]
    return client


def test_only_given_ids_and_tags_survive() -> None:
    entry = gi.filter_entry(
        {"category_ids": [8, 99, "10", True, 8], "tags": ["Truck  Simulator", "made up", 5]},
        CATEGORIES, TAGS,
    )
    assert entry == {"category_ids": [8], "tags": ["truck simulator"]}
    assert gi.filter_entry({"category_ids": [99], "tags": ["x"]}, CATEGORIES, TAGS) == {}
    assert gi.filter_entry(["x"], CATEGORIES, TAGS) == {}


def test_generate_keys_by_the_normalized_query_and_drops_the_rest() -> None:
    client = fake_client({
        "كاميوني": {"category_ids": [8], "tags": ["truck simulator"]},
        "فرمون": {"category_ids": [42]},
        "یک دو سه چهار پنج": {"category_ids": [8]},
        "invented": {"tags": ["made up"]},
    })
    out = gi.generate(["كاميوني", "فرمون", "یک دو سه چهار پنج", "invented"], CATEGORIES, TAGS,
                      client, 40)
    assert out == {"کامیونی": {"category_ids": [8], "tags": ["truck simulator"]}}
    sent = client.seen[0]
    assert [c["id"] for c in sent["categories"]] == [8, 10]
    assert "Truck Simulator" in sent["tags"]


def test_a_bad_reply_skips_the_batch() -> None:
    def broken(system: str, user: str) -> str:
        return "no json here"

    assert gi.generate(["کامیونی"], CATEGORIES, TAGS, broken, 40) == {}


def test_main_writes_candidates_for_the_import_box(tmp_path: Path) -> None:
    queries = tmp_path / "zero.csv"
    queries.write_text("normalized_q,searches\nکامیونی,12\nفرمون,3\n", encoding="utf-8")
    categories = tmp_path / "categories.json"
    categories.write_text(json.dumps([
        {"id": 8, "name": "بازی کامپیوتر", "products": 3},
        {"id": 10, "name": "لوازم جانبی", "products": 1},
    ], ensure_ascii=False), encoding="utf-8")
    tags = tmp_path / "tags.txt"
    tags.write_text("Truck Simulator\n\nفرمان بازی\n", encoding="utf-8")
    out = tmp_path / "intent_map.generated.json"
    client = fake_client({"کامیونی": {"category_ids": [8], "tags": ["Truck Simulator"]},
                          "فرمون": {"category_ids": [10], "tags": ["فرمان بازی"]}})

    assert gi.main(["--queries-file", str(queries), "--categories", str(categories),
                    "--tags", str(tags), "--out", str(out), "--limit", "1"], client=client) == 0

    written = json.loads(out.read_text(encoding="utf-8"))
    assert written == {"کامیونی": {"category_ids": [8], "tags": ["truck simulator"]}}
    assert len(client.seen[0]["queries"]) == 1
