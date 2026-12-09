"""M50: category ids from the export to the bundle (products.load.sql column, categories.json)."""

from __future__ import annotations

import json
from pathlib import Path
from typing import Any

import build
import config as pipeline_config


def _product(pid: int, category: str, ids: str | None, **extra: Any) -> dict[str, Any]:
    row = {"id": str(pid), "title_fa": f"محصول {pid}", "title_en": "", "desc": "", "brand": "",
           "category": category, "model": "", "sku": "", "price": "1", "stock": "1", "url": "",
           "image": "", "popularity": "0", "attributes": "", "feature": "", "tags": ""}
    if ids is not None:
        row["category_ids"] = ids
    row.update(extra)
    return row


def test_server_row_carries_ids_and_names_joined_for_display() -> None:
    row = build.to_server_row(_product(1, "بازی | بازی کامپیوتر", "40,12"))
    assert row["category_ids"] == "12,40"  # sorted, no spaces
    assert row["category"] == "بازی / بازی کامپیوتر"
    assert row["normalized_category"] == "بازی / بازی کامپیوتر"


def test_export_without_category_ids_builds_unchanged() -> None:
    row = build.to_server_row(_product(1, "بازی / کنسول", None))
    assert row["category_ids"] == ""
    assert row["category"] == "بازی / کنسول"  # one text, as before M50
    assert build.build_categories([_product(1, "بازی / کنسول", None)]) == []


def test_long_category_list_is_not_cut() -> None:
    names = [f"دسته شماره {i}" for i in range(40)]
    ids = ",".join(str(i) for i in range(1, 41))
    row = build.to_server_row(_product(1, " | ".join(names), ids))
    assert len(row["category"]) > 255
    assert row["category"].endswith("دسته شماره 39")
    assert row["category_ids"].endswith(",40")


def test_categories_json_counts_products_and_pairs_names(capsys: Any) -> None:
    products = [
        _product(1, "بازی | بازی کامپیوتر", "12,40"),
        _product(2, "بازی", "12"),
        _product(3, "گیفت کارت", "7"),
        # A name holding the separator does not pair: its ids still count, names come from others.
        _product(4, "بازی | x | y", "12,40"),
    ]
    assert build.build_categories(products) == [
        {"id": 7, "name": "گیفت کارت", "products": 1},
        {"id": 12, "name": "بازی", "products": 3},
        {"id": 40, "name": "بازی کامپیوتر", "products": 2},
    ]
    assert "do not pair" in capsys.readouterr().err


def test_bundle_writes_categories_json_and_the_column(tmp_path: Path) -> None:
    config = pipeline_config.load()
    config["model"]["normalization_version"] = 4
    config["build"]["intent_map_file"] = ""
    products = [build._clean_row(p) for p in (
        _product(1, "بازی | بازی کامپیوتر", "12,40"), _product(2, "کنسول", "9"),
    )]
    build.build_bundle(products, tmp_path, config)
    categories = json.loads((tmp_path / "categories.json").read_text(encoding="utf-8"))
    assert [c["id"] for c in categories] == [9, 12, 40]
    sql = (tmp_path / "products.load.sql").read_text(encoding="utf-8")
    assert "category_ids     VARCHAR(1024)" in sql  # the staging table is created from the schema
    assert "popularity, category_ids, normalized_hints)" in sql
    assert "'12,40', '')" in sql


def test_bundle_from_old_export_has_empty_categories_json(tmp_path: Path) -> None:
    config = pipeline_config.load()
    config["model"]["normalization_version"] = 4
    config["build"]["intent_map_file"] = ""
    build.build_bundle([build._clean_row(_product(1, "بازی", None))], tmp_path, config)
    assert json.loads((tmp_path / "categories.json").read_text(encoding="utf-8")) == []
    assert "'')" in (tmp_path / "products.load.sql").read_text(encoding="utf-8")


def test_passage_uses_the_display_names() -> None:
    passage = build.compose_passage(_product(1, "بازی | کنسول", "1,2"), 100)
    assert "بازی / کنسول" in passage and "|" not in passage


def _pairs(*records: tuple[int, str, str]) -> str:
    return build.PAIR_RECORD_SEPARATOR.join(
        build.PAIR_FIELD_SEPARATOR.join((str(cid), name, parent)) for cid, name, parent in records
    )


def test_category_pairs_name_every_id_with_its_parent(capsys: Any) -> None:
    """M53: two categories named alike (71 / 104), a name holding " | " and the `category` /
    `category_ids` columns out of step (the production warning): the pairs column wins and pairs."""
    products = [
        _product(1, "لوازم جانبی", "71,104", category_pairs=_pairs(
            (71, "لوازم جانبی", "PS5"), (104, "لوازم جانبی", "PS4"))),
        _product(2, "A | B", "200", category_pairs=_pairs((200, "A | B", ""), (200, "dup", ""))),
        _product(3, "&amp;x", "7", category_pairs=_pairs((7, "&amp;x", "<b>p</b>"))),
    ]
    assert build.build_categories([build._clean_row(p) for p in products]) == [
        {"id": 7, "name": "&x", "products": 1, "parent": "p"},
        {"id": 71, "name": "لوازم جانبی", "products": 1, "parent": "PS5"},
        {"id": 104, "name": "لوازم جانبی", "products": 1, "parent": "PS4"},
        {"id": 200, "name": "A | B", "products": 1},
    ]
    assert capsys.readouterr().err == ""
    row = build.to_server_row(build._clean_row(products[0]))
    assert row["category_ids"] == "71,104"
    assert row["category"] == "لوازم جانبی / لوازم جانبی"


def test_old_export_with_an_empty_name_still_pairs_by_position(capsys: Any) -> None:
    products = [_product(1, "بازی |  | کنسول", "1,2,3")]
    assert build.category_pairs(products[0]) == [(1, "بازی"), (2, ""), (3, "کنسول")]
    assert build.category_names(products[0]) == ["بازی", "کنسول"]
    assert build.build_categories(products) == [
        {"id": 1, "name": "بازی", "products": 1},
        {"id": 2, "name": "", "products": 1},
        {"id": 3, "name": "کنسول", "products": 1},
    ]
    err = capsys.readouterr().err
    assert "do not pair" not in err and "1 categories have no name" in err
