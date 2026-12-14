"""Pencocokan font top-5 (/v1/fonts/index & /v1/fonts/match, T-21) pada gambar sintetis berkunci.

Kriteria TASKS T-21:
- /v1/fonts/index & /v1/fonts/match (prafilter 30 -> render & bandingkan -> top-5 + skor + low_confidence)
- <= 2 dtk per area di mesin acuan
- Font yang dipakai membuat gambar ada di top-5 pada >= 80 % kasus set sintetis
"""

from __future__ import annotations

import io
import json
import time
from pathlib import Path

import pytest
from fastapi.testclient import TestClient
from PIL import Image

from menimpa_vision.core.font_match import (
    FontIndex,
    MatchGroup,
    MatchLine,
    build_font_index,
    match_fonts,
)
from tests.conftest import TEST_TOKEN
from tests.style_synth import FONTS, Synth, render

AUTH = {"X-Vision-Token": TEST_TOKEN}
FONTS_ROOT = Path(__file__).resolve().parents[2] / "fonts"


@pytest.fixture(scope="module")
def font_index() -> FontIndex:
    return build_font_index(FONTS_ROOT)


def _png_bytes(rgb) -> bytes:
    buf = io.BytesIO()
    Image.fromarray(rgb, "RGB").save(buf, format="PNG")
    return buf.getvalue()


# Set sintetis beragam: 5 kategori, ukuran, rotasi, outline, bayangan, kompresi JPEG, banyak baris.
SYNTH_CASES: list[tuple[str, Synth]] = [
    ("anton-regular", Synth(["SAAT KAMU SADAR"], font=FONTS / "anton" / "anton-regular.ttf", size=68)),
    (
        "anton-regular",
        Synth(
            ["MEME KLASIK"],
            font=FONTS / "anton" / "anton-regular.ttf",
            size=64,
            stroke=((0, 0, 0), 4),
            angle=-6.0,
            jpeg=75,
        ),
    ),
    (
        "bebas-neue-regular",
        Synth(["JUDUL BESAR"], font=FONTS / "bebas-neue" / "bebas-neue-regular.ttf", size=72),
    ),
    ("oswald-regular", Synth(["BERITA UTAMA"], font=FONTS / "oswald" / "oswald-regular.ttf", size=64)),
    ("bangers-regular", Synth(["KOMIK SERU!"], font=FONTS / "bangers" / "bangers-regular.ttf", size=68)),
    (
        "tinos-regular",
        Synth(
            ["Koran Pagi Ini"],
            font=FONTS / "tinos" / "tinos-regular.ttf",
            size=58,
            fill=(25, 25, 25),
            background=(240, 238, 230),
        ),
    ),
    (
        "gelasio-regular",
        Synth(["Artikel Sejarah"], font=FONTS / "gelasio" / "gelasio-regular.ttf", size=56, angle=5.0),
    ),
    (
        "playfair-display-regular",
        Synth(["Edisi Spesial"], font=FONTS / "playfair-display" / "playfair-display-regular.ttf", size=56),
    ),
    ("arimo-regular", Synth(["Pesan Singkat"], font=FONTS / "arimo" / "arimo-regular.ttf", size=56)),
    (
        "inter-regular",
        Synth(
            ["Antarmuka Bersih", "Dua Baris"],
            font=FONTS / "inter" / "inter-regular.ttf",
            size=52,
            shadow=((0, 0, 0), 4, 4, 2.0),
        ),
    ),
    (
        "comic-neue-regular",
        Synth(["Santai Saja"], font=FONTS / "comic-neue" / "comic-neue-regular.ttf", size=58),
    ),
    (
        "courier-prime-regular",
        Synth(["Kode Sumber 01"], font=FONTS / "courier-prime" / "courier-prime-regular.ttf", size=54),
    ),
    (
        "roboto-mono-regular",
        Synth(["Terminal 2026"], font=FONTS / "roboto-mono" / "roboto-mono-regular.ttf", size=52),
    ),
    ("caveat-regular", Synth(["Catatan Tangan"], font=FONTS / "caveat" / "caveat-regular.ttf", size=66)),
    (
        "pacifico-regular",
        Synth(["Liburan Pantai"], font=FONTS / "pacifico" / "pacifico-regular.ttf", size=62),
    ),
]


def test_indeks_font_mencakup_semua_pustaka(font_index: FontIndex) -> None:
    manifest = json.loads((FONTS_ROOT / "manifest.json").read_text(encoding="utf-8"))
    assert len(font_index.fonts) == len(manifest["fonts"])
    assert "anton-regular" in font_index.by_id
    assert "tinos-regular" in font_index.by_id


def test_akurasi_top5_set_sintetis_minimal_80_persen_dan_cepat(font_index: FontIndex) -> None:
    hits = 0
    total_ms = 0.0
    misses: list[tuple[str, list[str]]] = []

    for expected_id, spec in SYNTH_CASES:
        rendered = render(spec)
        lines = [
            MatchLine(i + 1, p, t)
            for i, (p, t) in enumerate(zip(rendered.polygons, spec.lines, strict=True))
        ]
        t0 = time.perf_counter()
        res = match_fonts(rendered.image, [MatchGroup(1, lines)], font_index, avoid=rendered.polygons)
        elapsed_ms = (time.perf_counter() - t0) * 1000
        total_ms += elapsed_ms

        group = res.groups[0]
        assert 1 <= len(group.candidates) <= 5
        scores = [c.score for c in group.candidates]
        assert scores == sorted(scores, reverse=True)
        top_ids = [c.id for c in group.candidates]
        if expected_id in top_ids:
            hits += 1
        else:
            misses.append((expected_id, top_ids))

    accuracy = hits / len(SYNTH_CASES)
    avg_ms = total_ms / len(SYNTH_CASES)
    assert accuracy >= 0.80, f"Akurasi top-5 {accuracy:.1%} < 80%; meleset: {misses}"
    assert avg_ms <= 2000.0, f"Rata-rata {avg_ms:.0f} ms/area > 2000 ms"


def test_area_tanpa_teks_menghasilkan_low_confidence(font_index: FontIndex) -> None:
    rendered = render(Synth(["HALO"], font=FONTS / "anton" / "anton-regular.ttf"))
    res = match_fonts(
        rendered.image,
        [MatchGroup(1, [MatchLine(1, rendered.polygons[0], None)])],
        font_index,
        avoid=rendered.polygons,
    )
    assert res.groups[0].low_confidence is True
    assert res.groups[0].reason == "no_text"
    assert len(res.groups[0].candidates) == 5


def test_endpoint_index_dan_match_api(client: TestClient) -> None:
    idx_resp = client.post("/v1/fonts/index", headers=AUTH, data={"params": "{}"})
    assert idx_resp.status_code == 200
    idx_body = idx_resp.json()
    assert idx_body["count"] >= 200
    assert idx_body["timings"]["index_ms"] >= 0

    spec = Synth(["HALO DUNIA"], font=FONTS / "anton" / "anton-regular.ttf", size=64)
    rendered = render(spec)
    params = {
        "groups": [{"id": 1, "lines": [{"id": 1, "polygon": rendered.polygons[0], "text": "HALO DUNIA"}]}],
        "avoid": rendered.polygons,
    }
    resp = client.post(
        "/v1/fonts/match",
        headers=AUTH,
        files={"image": ("img.png", _png_bytes(rendered.image), "image/png")},
        data={"params": json.dumps(params)},
    )
    assert resp.status_code == 200
    body = resp.json()
    assert body["width"] == spec.canvas[0]
    assert body["height"] == spec.canvas[1]
    assert len(body["groups"]) == 1
    candidates = body["groups"][0]["candidates"]
    assert 3 <= len(candidates) <= 5
    assert any(c["id"] == "anton-regular" for c in candidates)
    assert "match_ms" in body["timings"]


def test_endpoint_match_menolak_parameter_tidak_valid(client: TestClient) -> None:
    rendered = render(Synth(["TES"]))
    resp = client.post(
        "/v1/fonts/match",
        headers=AUTH,
        files={"image": ("img.png", _png_bytes(rendered.image), "image/png")},
        data={"params": "{}"},
    )
    assert resp.status_code == 422
    assert resp.json()["error"]["code"] == "invalid_params"
