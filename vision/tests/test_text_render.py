"""Render teks server (/v1/render/text, T-23) + kontrak auto-fit bersama klien."""

from __future__ import annotations

import io
import json
from pathlib import Path

import numpy as np
import pytest
from fastapi.testclient import TestClient
from PIL import Image

from menimpa_vision.core.text_render import fit_text
from tests.conftest import TEST_TOKEN

AUTH = {"X-Vision-Token": TEST_TOKEN}
CONTRACT_PATH = Path(__file__).resolve().parents[2] / "tests" / "fixtures" / "fit_text_contract.json"


def _fixed_measure(line: str, font_size: float, tracking: float) -> float:
    return (len(line) * 0.6 + max(0, len(line) - 1) * tracking) * font_size


@pytest.mark.parametrize(
    "case",
    json.loads(CONTRACT_PATH.read_text(encoding="utf-8"))["cases"],
    ids=lambda c: c["name"],
)
def test_kontrak_fit_text_sama_dengan_klien(case: dict) -> None:
    res = fit_text(
        case["text"],
        case["width"],
        case["height"],
        mode=case["mode"],
        size=case["size"],
        min_size=case["minSize"],
        line_height=case["lineHeight"],
        tracking=case["tracking"],
        uppercase=case["uppercase"],
        measure_width=_fixed_measure,
    )
    assert res.overflow is case["expectedOverflow"]
    assert res.size == pytest.approx(case["expectedSize"], abs=0.2)
    if "expectedLines" in case:
        assert res.lines == case["expectedLines"]


def _render_api(client: TestClient, params: dict) -> tuple[bytes, dict]:
    resp = client.post("/v1/render/text", headers=AUTH, data={"params": json.dumps(params)})
    assert resp.status_code == 200
    assert resp.headers["content-type"] == "image/png"
    meta = json.loads(resp.headers["x-result"])
    return resp.content, meta


def test_render_diakritik_stroke_bayangan_dan_warp(client: TestClient) -> None:
    png, meta = _render_api(
        client,
        {
            "text": "SAAT KAMU ÉNÄK",
            "quad": [[10, 20], [310, 10], [320, 110], [5, 100]],
            "font_id": "anton-regular",
            "fill": "#ffffff",
            "stroke": {"color": "#000000", "width": 4},
            "shadow": {"color": "#101010", "dx": 3, "dy": 4, "blur": 2},
            "align": "center",
            "uppercase": False,
            "tracking": 0.0,
            "line_height": 1.1,
            "fit": {"mode": "auto", "min_size": 12, "size": 32},
        },
    )
    assert meta["overflow"] is False
    assert meta["missing_glyphs"] == []
    assert meta["font_size"] >= 12.0
    img = Image.open(io.BytesIO(png))
    assert img.mode == "RGBA"
    arr = np.asarray(img)
    assert arr.shape[0] == meta["height"]
    assert arr.shape[1] == meta["width"]
    assert np.any(arr[:, :, 3] > 200)


@pytest.mark.parametrize("align", ["left", "center", "right"])
def test_render_banyak_baris_dan_perataan(client: TestClient, align: str) -> None:
    png, meta = _render_api(
        client,
        {
            "text": "SATU\nDUA BARIS LEBIH PANJANG",
            "quad": [[0, 0], [300, 0], [300, 120], [0, 120]],
            "font_id": "arimo-regular",
            "fill": "#111111",
            "align": align,
            "fit": {"mode": "auto", "min_size": 12, "size": 32},
        },
    )
    assert len(meta["lines"]) >= 2
    arr = np.asarray(Image.open(io.BytesIO(png)))
    alpha = arr[:, :, 3] > 20
    top_xs = np.where(alpha[:45, :])[1]
    assert top_xs.size > 0
    center_x = float(np.mean(top_xs))
    if align == "left":
        assert center_x < 120
    elif align == "right":
        assert center_x > 180
    else:
        assert 100 < center_x < 200


def test_render_teks_tak_muat_menandai_overflow(client: TestClient) -> None:
    _png, meta = _render_api(
        client,
        {
            "text": "TEKS SANGAT PANJANG YANG TIDAK AKAN MUAT DI KOTAK KECIL",
            "quad": [[0, 0], [50, 0], [50, 24], [0, 24]],
            "font_id": "anton-regular",
            "fill": "#ffffff",
            "fit": {"mode": "auto", "min_size": 16, "size": 16},
        },
    )
    assert meta["overflow"] is True
    assert meta["font_size"] == 16.0


def test_render_menolak_font_asing_dan_param_rusak(client: TestClient) -> None:
    resp = client.post(
        "/v1/render/text",
        headers=AUTH,
        data={
            "params": json.dumps(
                {
                    "text": "TES",
                    "quad": [[0, 0], [100, 0], [100, 40], [0, 40]],
                    "font_id": "tidak-ada",
                    "fill": "#ffffff",
                }
            )
        },
    )
    assert resp.status_code == 422
    assert resp.json()["error"]["code"] == "invalid_params"

