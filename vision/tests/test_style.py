"""Estimasi gaya teks (/v1/style/estimate, T-20) pada gambar sintetis berkunci.

Gaya sebenarnya diketahui karena gambar dirender oleh tests/style_synth.py dengan font pustaka (OFL, fonts/).
Kriteria TASKS T-20: warna ΔE < 5, tebal outline ±1 px, rotasi ±2°, perataan benar.
"""

from __future__ import annotations

import io
import json
import math

import cv2
import numpy as np
import pytest
from fastapi.testclient import TestClient
from PIL import Image

from menimpa_vision.core.style_estimate import GroupStyle, StyleGroup, StyleLine, estimate_styles
from tests.conftest import TEST_TOKEN
from tests.style_synth import TINOS, Rendered, Synth, render

AUTH = {"X-Vision-Token": TEST_TOKEN}

YELLOW = (200, 180, 60)
BLUE = (40, 90, 160)


def _estimate(spec: Synth, rendered: Rendered | None = None) -> GroupStyle:
    r = rendered or render(spec)
    lines = [StyleLine(i + 1, p, t) for i, (p, t) in enumerate(zip(r.polygons, spec.lines, strict=True))]
    return estimate_styles(r.image, [StyleGroup(1, lines)], avoid=r.polygons).groups[0]


def _delta_e(hex_color: str, rgb: tuple[int, int, int]) -> float:
    a = np.array([[[int(hex_color[i : i + 2], 16) for i in (1, 3, 5)]]], np.float32) / 255
    b = np.array([[rgb]], np.float32) / 255
    la = cv2.cvtColor(a, cv2.COLOR_RGB2Lab)[0, 0]
    lb = cv2.cvtColor(b, cv2.COLOR_RGB2Lab)[0, 0]
    return float(np.linalg.norm(la - lb))


def _angle_diff(a: float, b: float) -> float:
    return abs((a - b + 90) % 180 - 90)


# ------------------------------------------------------------------ warna


@pytest.mark.parametrize(
    "spec",
    [
        Synth(["HALO DUNIA"], fill=(255, 255, 255), background=BLUE),
        Synth(["MERAH PUTIH"], fill=(220, 30, 40), stroke=((255, 255, 255), 4), background=(40, 40, 40)),
        Synth(["KUNING"], fill=(250, 220, 30), stroke=((30, 30, 30), 3), background=(70, 120, 200), jpeg=80),
        Synth(["HIJAU MUDA"], fill=(120, 230, 120), stroke=((10, 60, 10), 5), background=(240, 240, 240)),
        Synth(["MIRING"], fill=(255, 255, 255), stroke=((0, 0, 0), 3), background=YELLOW, angle=-9),
        Synth(["GRADIEN"], fill=(255, 255, 255), stroke=((0, 0, 0), 3), background=BLUE, gradient=True),
        Synth(["huruf kecil biasa"], font=TINOS, size=56, fill=(25, 25, 25), background=(240, 238, 230)),
    ],
    ids=["putih", "merah+outline", "jpeg80", "hijau", "miring", "gradien", "tinos-gelap"],
)
def test_warna_isi_dan_outline_delta_e_kurang_dari_5(spec: Synth) -> None:
    style = _estimate(spec)
    assert not style.low_confidence
    assert _delta_e(style.fill, spec.fill) < 5
    if spec.stroke:
        assert style.stroke is not None
        # JPEG 4:2:0 meluberkan kroma isi ke outline tipis: warna pikselnya sendiri sudah bergeser.
        assert _delta_e(style.stroke.color, spec.stroke[0]) < (12 if spec.jpeg else 5)
    else:
        assert style.stroke is None


# ------------------------------------------------------------------ outline


@pytest.mark.parametrize("width", [2, 3, 4, 6])
@pytest.mark.parametrize("angle", [0.0, 5.0, -12.0, 20.0])
def test_tebal_outline_plus_minus_1px(width: int, angle: float) -> None:
    spec = Synth(["SAAT KAMU SADAR"], stroke=((0, 0, 0), width), background=YELLOW, angle=angle)
    style = _estimate(spec)
    assert style.stroke is not None
    assert abs(style.stroke.width - width) <= 1.0


def test_tanpa_outline_tidak_mengarang_outline() -> None:
    for spec in (
        Synth(["POLOS SAJA"]),
        Synth(["KOMPRESI"], background=YELLOW, jpeg=40),
        Synth(["KECIL"], size=22, background=YELLOW),
    ):
        assert _estimate(spec).stroke is None


# ------------------------------------------------------------------ bayangan


def test_bayangan_jatuh_warna_dan_offset() -> None:
    style = _estimate(Synth(["BAYANGAN"], shadow=((0, 0, 0), 5, 4, 0.0), background=(230, 200, 90)))
    assert style.stroke is None
    assert style.shadow is not None
    assert _delta_e(style.shadow.color, (0, 0, 0)) < 5
    assert abs(style.shadow.dx - 5) <= 1 and abs(style.shadow.dy - 4) <= 1
    assert style.shadow.blur <= 1.5


def test_bayangan_kabur_diperkirakan_blur_nya() -> None:
    # Pillow GaussianBlur(radius) = sigma; shadowBlur kanvas ≈ 2sigma.
    style = _estimate(Synth(["BAYANGAN"], shadow=((0, 0, 0), 4, 4, 2.0), background=(230, 200, 90)))
    assert style.stroke is None
    assert style.shadow is not None
    assert abs(style.shadow.dx - 4) <= 1.5 and abs(style.shadow.dy - 4) <= 1.5
    assert 2.0 <= style.shadow.blur <= 6.0


def test_outline_dan_bayangan_sekaligus() -> None:
    style = _estimate(
        Synth(["DUA EFEK"], stroke=((0, 0, 0), 3), shadow=((0, 0, 0), 6, 6, 0.0), background=YELLOW)
    )
    assert style.stroke is not None and abs(style.stroke.width - 3) <= 1
    assert style.shadow is not None
    assert abs(style.shadow.dx - 6) <= 2 and abs(style.shadow.dy - 6) <= 2


def test_glow_bukan_outline() -> None:
    style = _estimate(Synth(["BERSINAR"], shadow=((255, 40, 40), 0, 0, 4.0), background=(20, 20, 60)))
    assert style.stroke is None
    assert style.shadow is not None
    assert (style.shadow.dx, style.shadow.dy) == (0.0, 0.0)
    assert style.shadow.blur >= 3


# ------------------------------------------------------------------ geometri


@pytest.mark.parametrize("angle", [-25.0, -12.0, -5.0, 0.0, 3.0, 7.0, 15.0, 25.0])
def test_rotasi_plus_minus_2_derajat(angle: float) -> None:
    spec = Synth(["TEKS BERPUTAR"], angle=angle, stroke=((0, 0, 0), 3), background=YELLOW)
    rendered = render(spec)
    style = _estimate(spec, rendered)
    assert _angle_diff(style.rotation, angle) <= 2.0
    # Quad membatasi isi huruf: setiap sudut dekat sudut sebenarnya.
    err = max(math.dist(a, b) for a, b in zip(style.quad, rendered.quad, strict=True))
    assert err <= 0.1 * spec.size


@pytest.mark.parametrize("angle", [-8.0, 10.0])
def test_rotasi_dari_masker_bila_poligon_tidak_miring(angle: float) -> None:
    # Sebagian OCR/area manual memberi kotak sejajar sumbu: rotasi harus tetap terbaca dari huruf.
    spec = Synth(["POLIGON LONGGAR"], angle=angle, background=BLUE)
    r = render(spec)
    pts = np.array(r.polygons[0])
    x0, y0 = pts.min(axis=0)
    x1, y1 = pts.max(axis=0)
    box = [(float(x0), float(y0)), (float(x1), float(y0)), (float(x1), float(y1)), (float(x0), float(y1))]
    style = estimate_styles(r.image, [StyleGroup(1, [StyleLine(1, box, spec.lines[0])])]).groups[0]
    assert _angle_diff(style.rotation, angle) <= 2.0


def test_perspektif_keystone_menjadi_trapesium() -> None:
    style = _estimate(Synth(["PERSPEKTIF JAUH"], perspective=0.75, stroke=((0, 0, 0), 3), background=YELLOW))
    q = np.array(style.quad)
    top = np.linalg.norm(q[1] - q[0])
    bottom = np.linalg.norm(q[2] - q[3])
    assert top / bottom < 0.92


def test_tanpa_perspektif_quad_persegi_panjang() -> None:
    style = _estimate(Synth(["LURUS SAJA"], angle=6, background=BLUE))
    q = np.array(style.quad)
    assert abs(np.linalg.norm(q[1] - q[0]) / np.linalg.norm(q[2] - q[3]) - 1) < 0.03
    assert abs(np.linalg.norm(q[3] - q[0]) / np.linalg.norm(q[2] - q[1]) - 1) < 0.05


# ------------------------------------------------------------------ blok: perataan & line-height

BLOCK = ["SATU BARIS", "DUA", "TIGA TIGA TIGA"]


@pytest.mark.parametrize("align", ["left", "center", "right"])
@pytest.mark.parametrize("angle", [0.0, 8.0])
def test_perataan_blok_benar(align: str, angle: float) -> None:
    style = _estimate(Synth(BLOCK, align=align, size=48, angle=angle))
    assert style.align == align
    assert style.lines == 3
    assert _angle_diff(style.rotation, angle) <= 2.0


def test_satu_baris_rata_tengah_dan_tanpa_line_height() -> None:
    style = _estimate(Synth(["SATU BARIS SAJA"]))
    assert style.align == "center"
    assert style.line_height is None


def test_line_height_konsisten_dengan_ukuran_font() -> None:
    spec = Synth(["BARIS SATU", "BARIS DUA"], size=50, spacing=1.4)
    style = _estimate(spec)
    assert style.line_height is not None
    # Jarak garis dasar sebenarnya = spacing x ukuran; dinyatakan relatif terhadap ukuran font perkiraan.
    assert abs(style.line_height * style.font_size - spec.spacing * spec.size) <= 3


# ------------------------------------------------------------------ teks & ukuran


def test_kapitalisasi_dan_tinggi_huruf() -> None:
    upper = _estimate(Synth(["SEMUA KAPITAL"], size=64))
    lower = _estimate(
        Synth(["huruf kecil biasa"], font=TINOS, size=56, fill=(25, 25, 25), background=(240, 238, 230))
    )
    assert upper.uppercase is True
    assert lower.uppercase is False
    assert 50 <= upper.letter_height <= 60  # tinggi huruf kapital Anton ±0,86 em
    assert 40 <= lower.font_size <= 70


def test_tanpa_teks_kapitalisasi_tidak_diketahui() -> None:
    spec = Synth(["TANPA OCR"])
    r = render(spec)
    style = estimate_styles(r.image, [StyleGroup(1, [StyleLine(1, r.polygons[0], None)])]).groups[0]
    assert style.uppercase is None
    assert style.tracking == 0.0


def test_area_tanpa_teks_keyakinan_rendah_dengan_quad_poligon() -> None:
    flat = np.full((300, 600, 3), 128, np.uint8)
    poly = [(100.0, 100.0), (400.0, 100.0), (400.0, 160.0), (100.0, 160.0)]
    style = estimate_styles(flat, [StyleGroup(7, [StyleLine(3, poly, "HILANG")])]).groups[0]
    assert style.id == 7
    assert style.low_confidence
    assert style.reason is not None
    assert style.fill in ("#ffffff", "#000000")
    assert style.stroke is None and style.shadow is None
    assert np.allclose(style.quad, poly, atol=1.0)


def test_baris_gagal_dalam_blok_tidak_merusak_line_height() -> None:
    spec = Synth(BLOCK, align="center", size=48)
    r = render(spec)
    lines = [StyleLine(i + 1, p, t) for i, (p, t) in enumerate(zip(r.polygons, spec.lines, strict=True))]
    lines[1] = StyleLine(2, [(0.0, 0.0), (4.0, 0.0), (4.0, 2.0), (0.0, 2.0)], "DUA")  # di luar huruf
    style = estimate_styles(r.image, [StyleGroup(1, lines)], avoid=r.polygons).groups[0]
    assert style.low_confidence
    assert style.line_height is not None


def test_deterministik() -> None:
    spec = Synth(["SAMA PERSIS"], stroke=((0, 0, 0), 3), background=YELLOW, angle=4)
    assert _estimate(spec) == _estimate(spec)


# ------------------------------------------------------------------ API


def _png(rgb: np.ndarray) -> bytes:
    buf = io.BytesIO()
    Image.fromarray(rgb).save(buf, "PNG")
    return buf.getvalue()


def _post(client: TestClient, image: bytes, params: object):
    return client.post(
        "/v1/style/estimate",
        headers=AUTH,
        files={"image": ("original.png", image, "image/png")},
        data={"params": json.dumps(params)},
    )


def test_endpoint_mengembalikan_gaya_per_kelompok(client: TestClient) -> None:
    spec = Synth(["ATAS", "BAWAH"], stroke=((0, 0, 0), 3), background=YELLOW, size=48)
    r = render(spec)
    params = {
        "groups": [
            {"id": 5, "lines": [{"id": 1, "polygon": r.polygons[0], "text": "ATAS"}]},
            {
                "id": 9,
                "lines": [
                    {"id": 1, "polygon": r.polygons[0]},
                    {"id": 2, "polygon": r.polygons[1], "text": "BAWAH"},
                ],
            },
        ],
        "avoid": r.polygons,
    }
    res = _post(client, _png(r.image), params)
    assert res.status_code == 200
    body = res.json()
    assert (body["width"], body["height"]) == spec.canvas
    assert [g["id"] for g in body["groups"]] == [5, 9]
    first = body["groups"][0]
    assert set(first) >= {
        "fill", "stroke", "shadow", "letter_height", "font_size", "tracking", "line_height",
        "rotation", "quad", "align", "uppercase", "low_confidence", "reason", "background", "lines",
    }  # fmt: skip
    assert first["stroke"]["width"] == pytest.approx(3, abs=1)
    assert len(first["quad"]) == 4
    assert body["groups"][1]["lines"] == 2
    assert body["groups"][1]["line_height"] is not None
    assert body["timings"]["style_ms"] >= 0


@pytest.mark.parametrize(
    "params",
    [
        {},
        {"groups": []},
        {"groups": [{"id": 1, "lines": []}]},
        {"groups": [{"id": 0, "lines": [{"id": 1, "polygon": [[0, 0], [1, 0], [1, 1], [0, 1]]}]}]},
        {"groups": [{"id": 1, "lines": [{"id": 1, "polygon": [[0, 0], [1, 0], [1, 1]]}]}]},
        {
            "groups": [
                {
                    "id": 1,
                    "lines": [{"id": 1, "polygon": [[0, 0], [1, 0], [1, 1], [0, 1]], "text": "x" * 501}],
                }
            ]
        },
        {
            "groups": [
                {
                    "id": g,
                    "lines": [{"id": i, "polygon": [[0, 0], [9, 0], [9, 9], [0, 9]]} for i in range(1, 30)],
                }
                for g in range(1, 5)
            ]
        },
    ],
    ids=[
        "kosong",
        "tanpa-kelompok",
        "tanpa-baris",
        "id-0",
        "poligon-3-titik",
        "teks-panjang",
        "terlalu-banyak-baris",
    ],
)
def test_endpoint_menolak_parameter_buruk(client: TestClient, params: object) -> None:
    res = _post(client, _png(np.zeros((20, 20, 3), np.uint8)), params)
    assert res.status_code == 422
    assert res.json()["error"]["code"] == "invalid_params"


def test_endpoint_menolak_gambar_rusak(client: TestClient) -> None:
    params = {"groups": [{"id": 1, "lines": [{"id": 1, "polygon": [[0, 0], [9, 0], [9, 9], [0, 9]]}]}]}
    res = _post(client, b"bukan gambar", params)
    assert res.status_code == 422
    assert res.json()["error"]["code"] == "corrupt_image"


def test_endpoint_butuh_token(client: TestClient) -> None:
    res = client.post(
        "/v1/style/estimate", files={"image": ("a.png", b"x", "image/png")}, data={"params": "{}"}
    )
    assert res.status_code == 401
