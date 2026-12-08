"""Tests for enrich.py (M51) and build.py --enrich with a mocked LLM client (no network)."""

from __future__ import annotations

import json
from pathlib import Path

import pytest

import build
import enrich
from normalize import normalize

REPO_ROOT = Path(__file__).resolve().parents[2]
INPUT_SQL = REPO_ROOT / "fixtures" / "products.input.sql"
SETTINGS = {
    "batch_size": 2, "max_hints": 3, "max_words": 3, "max_chars": 40, "retries": 2,
    "backoff_seconds": 1.0, "blocklist": ["بازی", "خرید", "اورجینال"],
}


def _products() -> list[dict]:
    return [
        {"id": 1, "title_fa": "یورو تراک", "title_en": "Euro Truck Simulator 2", "brand": "SCS",
         "category": "بازی | بازی کامپیوتر"},
        {"id": 2, "title_fa": "فرمان لاجیتک", "title_en": "Logitech G29", "brand": "Logitech",
         "category": "لوازم جانبی"},
        {"id": 3, "title_fa": "کنسول", "title_en": "PS5", "brand": "Sony", "category": "کنسول"},
    ]


def fake_client(answers: dict[str, list], fail: int = 0):
    calls: list[list[str]] = []

    def client(system: str, user: str) -> str:
        ids = [item["id"] for item in json.loads(user)]
        calls.append(ids)
        if len(calls) <= fail:
            raise OSError("connection reset")
        return "```json\n" + json.dumps(
            {i: answers[i] for i in ids if i in answers}, ensure_ascii=False) + "\n```"

    client.calls = calls  # type: ignore[attr-defined]
    return client


def test_the_key_changes_with_the_answered_fields_only() -> None:
    product = _products()[0]
    key = enrich.product_key(product)
    assert key.startswith("1:")
    assert enrich.product_key({**product, "price": 9, "desc": "x"}) == key
    assert enrich.product_key({**product, "title_fa": "یورو تراک ۲"}) != key
    assert enrich.product_key({**product, "category": "بازی"}) != key


def test_clean_hints_keeps_short_persian_new_words_only() -> None:
    hints = enrich.clean_hints(
        ["کامیونی", "کامیونی", "بازی", "truck", "شبیه ساز رانندگی", "یورو تراک", 5,
         "یک دو سه چهار", "رانندگی", "جاده"],
        _products()[0], SETTINGS,
    )
    # The duplicate, the generic word, Latin text, a phrase already in the title, a non-string
    # and a four-word phrase are dropped; at most max_hints are kept.
    assert hints == ["کامیونی", "شبیه ساز رانندگی", "رانندگی"]
    assert enrich.clean_hints("کامیونی", _products()[0], SETTINGS) == []


def test_enrich_writes_the_cache_after_every_batch_and_reuses_it(tmp_path: Path) -> None:
    cache = tmp_path / "cache.json"
    answers = {"1": ["کامیونی"], "2": ["فرمون"], "3": []}
    client = fake_client(answers)
    logs: list[str] = []

    stats = enrich.enrich(_products(), cache, client, SETTINGS, lambda s: None, logs.append)

    assert stats == {"products": 3, "cached": 0, "enriched": 2, "empty": 1, "failed": 0,
                     "not_asked": 0, "fatal": ""}
    assert client.calls == [["1", "2"], ["3"]]
    assert logs == ["batch 1/2: 2 products, 2 with hints", "batch 2/2: 1 products, 0 with hints"]
    stored = json.loads(cache.read_text(encoding="utf-8"))
    assert stored["version"] == enrich.CACHE_VERSION
    assert stored["entries"][enrich.product_key(_products()[0])] == ["کامیونی"]

    again = fake_client(answers)
    stats = enrich.enrich(_products(), cache, again, SETTINGS, lambda s: None, logs.append)
    assert again.calls == [], "every product is cached: nothing is asked"
    assert stats["cached"] == 3

    changed = [{**_products()[0], "title_fa": "یورو تراک ۲"}, *_products()[1:]]
    third = fake_client(answers)
    enrich.enrich(changed, cache, third, SETTINGS, lambda s: None, logs.append)
    assert third.calls == [["1"]], "only the product whose title changed is asked again"


def test_a_crash_keeps_the_finished_batches(tmp_path: Path) -> None:
    cache = tmp_path / "cache.json"
    calls = 0

    def crashing(system: str, user: str) -> str:
        nonlocal calls
        calls += 1
        if calls == 2:
            raise KeyboardInterrupt
        ids = [item["id"] for item in json.loads(user)]
        return json.dumps({i: ["کامیونی"] for i in ids})

    with pytest.raises(KeyboardInterrupt):
        enrich.enrich(_products(), cache, crashing, SETTINGS, lambda s: None, lambda m: None)

    entries = enrich.read_cache(cache)
    assert sorted(k.split(":")[0] for k in entries) == ["1", "2"]
    assert not list(tmp_path.glob(".enrich-*")), "no temporary file is left behind"
    resumed = fake_client({"3": ["کنسول بازی"]})
    stats = enrich.enrich(_products(), cache, resumed, SETTINGS, lambda s: None, lambda m: None)
    assert resumed.calls == [["3"]]
    assert stats["cached"] == 2


def test_a_failing_batch_is_retried_with_backoff_then_counted(tmp_path: Path) -> None:
    sleeps: list[float] = []
    client = fake_client({"1": ["کامیونی"], "2": [], "3": []}, fail=1)
    stats = enrich.enrich(_products()[:2], tmp_path / "c.json", client, SETTINGS,
                          sleeps.append, lambda m: None)
    assert stats["enriched"] == 1 and stats["failed"] == 0
    assert sleeps == [1.0]

    always = fake_client({}, fail=99)
    sleeps.clear()
    stats = enrich.enrich(_products()[2:], tmp_path / "d.json", always, SETTINGS,
                          sleeps.append, lambda m: None)
    assert stats["failed"] == 1
    assert sleeps == [1.0, 2.0]
    assert not (tmp_path / "d.json").exists(), "a failed batch writes nothing"


def test_a_corrupt_cache_is_never_overwritten(tmp_path: Path) -> None:
    cache = tmp_path / "cache.json"
    cache.write_text("{not json", encoding="utf-8")
    with pytest.raises(ValueError):
        enrich.enrich(_products(), cache, fake_client({}), SETTINGS, lambda s: None, print)
    assert cache.read_text(encoding="utf-8") == "{not json"


def test_main_dry_run_calls_nothing(tmp_path: Path, capsys: pytest.CaptureFixture[str]) -> None:
    def never(system: str, user: str) -> str:
        raise AssertionError("called")

    assert enrich.main(["--csv", str(INPUT_SQL), "--cache", str(tmp_path / "c.json"),
                        "--dry-run"], client=never) == 0
    assert "6 products, 0 cached" in capsys.readouterr().out
    assert not (tmp_path / "c.json").exists()


def test_main_limit_and_summary(tmp_path: Path, capsys: pytest.CaptureFixture[str]) -> None:
    client = fake_client({"2001": ["موبایل"], "2002": ["هدست"]})
    assert enrich.main(["--csv", str(INPUT_SQL), "--cache", str(tmp_path / "c.json"),
                        "--limit", "2"], client=client, sleep=lambda s: None) == 0
    out = capsys.readouterr().out
    assert "done: 2 products enriched" in out
    assert len(enrich.read_cache(tmp_path / "c.json")) == 2


def _config() -> dict:
    return {
        "embedder": "mock",
        "model": {"normalization_version": 4},
        "vps_model": {"name": "mock", "revision": "x", "dim": 8, "pooling": "cls",
                      "query_prefix": "", "passage_prefix": ""},
        "build": {"products_table": "products", "desc_char_limit": 300, "passage_char_limit": 1000,
                  "desc_index_chars": 400, "max_statement_bytes": 1_000_000},
    }


def test_build_with_and_without_enrich(tmp_path: Path) -> None:
    products = build.read_products(INPUT_SQL)
    build.build_bundle(products, tmp_path / "plain", _config())
    plain = (tmp_path / "plain" / "products.load.sql").read_text(encoding="utf-8")
    assert "normalized_hints" in plain  # the column exists, empty for every row

    cache = tmp_path / "cache.json"
    first = next(p for p in products if int(p["id"]) == 2002)
    stale = {**first, "title_en": "renamed"}
    enrich.write_cache(cache, {
        enrich.product_key(first): ["هدست بی سیم", "هدفون نویز کنسلینگ"],
        enrich.product_key(stale): ["کهنه"],
    })
    hints = build.read_hints(str(cache), products)
    assert hints == {2002: ["هدست بی سیم", "هدفون نویز کنسلینگ"]}

    build.build_bundle(products, tmp_path / "rich", _config(), hints)
    rich = (tmp_path / "rich" / "products.load.sql").read_text(encoding="utf-8")
    assert normalize("هدست بی سیم") + " | " + normalize("هدفون نویز کنسلینگ") in rich
    assert "کهنه" not in rich
    # Hints never reach the spellcheck dictionary or token_df.json.
    for name in ("spellcheck.txt", "token_df.json"):
        assert "هدست" not in (tmp_path / "rich" / name).read_text(encoding="utf-8")
    assert plain.replace("''", "") != rich.replace("''", "")

    passage = build.compose_passage(first, 300, 1000, hints[2002])
    assert "هدست بی سیم" in passage
    assert passage.index("هدست") < passage.rindex(first["model"]) < passage.index("noise")
    assert "هدست" not in build.compose_passage(first, 300, 1000)

    with pytest.raises(ValueError):
        build.read_hints(str(tmp_path / "absent.json"), products)
    assert build.read_hints(None, products) == {}


def test_build_main_enrich_flag(tmp_path: Path, capsys: pytest.CaptureFixture[str]) -> None:
    cache = tmp_path / "cache.json"
    products = build.read_products(INPUT_SQL)
    enrich.write_cache(cache, {enrich.product_key(products[0]): ["گوشی پرچمدار"]})
    assert build.main(["--sql", str(INPUT_SQL), "--out", str(tmp_path / "b"),
                       "--enrich", str(cache)]) == 0
    assert "hints for 1 of 6 products" in capsys.readouterr().out
    assert normalize("گوشی پرچمدار") in (tmp_path / "b" / "products.load.sql").read_text(
        encoding="utf-8")

    with pytest.raises(SystemExit):
        build.main(["--sql", str(INPUT_SQL), "--out", str(tmp_path / "c"),
                    "--enrich", str(tmp_path / "missing.json")])
