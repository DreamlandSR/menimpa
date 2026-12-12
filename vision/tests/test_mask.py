"""Masker teks per huruf (/v1/mask/text, T-15) pada gambar sintetis berkunci.

Kunci = piksel yang tertutup lapisan teks (isi, outline, bayangan) ≥ 25 %, yaitu bekas yang masih terlihat
bila tidak ikut dihapus. Gambar dibuat dari font bawaan Pillow di atas latar gradien berderau, jadi lisensinya
jelas dan tidak ada berkas uji yang di-commit.
"""

from __future__ import annotations

import io
import json
import threading

import cv2
import numpy as np
import pytest
from fastapi.testclient import TestClient
from PIL import Image, ImageDraw, ImageFilter, ImageFont

from menimpa_vision.core.text_mask import MaskRequest, build_mask, text_height
from menimpa_vision.main import create_app
from menimpa_vision.runtime.limiter import HeavyLimiter
from tests.conftest import TEST_TOKEN, make_settings

AUTH = {"X-Vision-Token": TEST_TOKEN}
W, H = 900, 300
KEY_ALPHA = 0.25
TEXT = "GAJIAN TIGA"

Quad = list[tuple[float, float]]


def _background(seed: int = 0) -> np.ndarray:
    rng = np.random.default_rng(seed)
    bg = np.zeros((H, W, 3), np.float32)
    bg[..., 0] = np.linspace(40, 160, H)[:, None]
    bg[..., 1] = np.linspace(60, 20, W)[None, :]
    bg[..., 2] = np.linspace(150, 70, H)[:, None]
    return bg + rng.normal(0, 4, bg.shape)


def _layer(
    text: str = TEXT,
    size: int = 80,
    stroke: int = 0,
    blur: float = 0,
    shift: tuple[int, int] = (0, 0),
    angle: float = 0,
) -> np.ndarray:
    """Alfa 0..1 satu lapisan teks (isi, atau isi + stroke bila `stroke` > 0)."""
    layer = Image.new("L", (W, H), 0)
    ImageDraw.Draw(layer).text(
        (W / 2 + shift[0], H / 2 + shift[1]),
        text,
        font=ImageFont.load_default(size=size),
        fill=255,
        stroke_width=stroke,
        stroke_fill=255,
        anchor="mm",
    )
    if angle:
        layer = layer.rotate(angle, center=(W / 2, H / 2), resample=Image.Resampling.BICUBIC)
    if blur:
        layer = layer.filter(ImageFilter.GaussianBlur(blur))
    return np.asarray(layer, np.float32) / 255.0


def _over(base: np.ndarray, alpha: np.ndarray, color: tuple[int, int, int]) -> np.ndarray:
    return base * (1 - alpha[..., None]) + np.array(color, np.float32) * alpha[..., None]


def _ocr_quad(fill: np.ndarray, pad: float = 3) -> Quad:
    """Poligon ala OCR: persegi berotasi terkecil di sekitar ISI huruf (OCR tidak melihat bayangan)."""
    ys, xs = np.nonzero(fill > 0.5)
    rect = cv2.minAreaRect(np.stack([xs, ys], 1).astype(np.float32))
    box = cv2.boxPoints(rect)
    center = box.mean(axis=0)
    box = center + (box - center) * (1 + 2 * pad / float(np.linalg.norm(box[0] - box[2])))
    return [(float(x), float(y)) for x, y in box]


def _scene(
    stroke: int = 0,
    shadow: bool = False,
    fill_color: tuple[int, int, int] = (255, 255, 255),
    angle: float = 0,
) -> tuple[np.ndarray, np.ndarray, Quad]:
    """(rgb, kunci, poligon OCR)."""
    img = _background()
    fill = _layer(angle=angle)
    key = fill >= KEY_ALPHA
    if shadow:
        shade = _layer(stroke=stroke, blur=2, shift=(6, 6), angle=angle) * 0.85
        img = _over(img, shade, (10, 10, 10))
        key |= shade >= KEY_ALPHA
    if stroke:
        outline = _layer(stroke=stroke, angle=angle)
        img = _over(img, outline, (0, 0, 0))
        key |= outline >= KEY_ALPHA
    img = _over(img, fill, fill_color)
    return np.clip(img, 0, 255).astype(np.uint8), key, _ocr_quad(fill)


def _iou(mask: np.ndarray, key: np.ndarray) -> float:
    m = mask > 0
    return float((m & key).sum()) / float((m | key).sum())


def _png(rgb: np.ndarray) -> bytes:
    out = io.BytesIO()
    Image.fromarray(rgb).save(out, "PNG")
    return out.getvalue()


# ------------------------------------------------------------------ inti (fungsi murni)


@pytest.mark.parametrize(
    ("name", "stroke", "shadow", "fill_color", "parts"),
    [
        ("putih bergaris hitam", 4, False, (255, 255, 255), {"fill", "outline"}),
        ("berbayangan", 0, True, (255, 240, 80), {"fill"}),
        ("polos", 0, False, (255, 255, 255), {"fill"}),
        ("polos gelap", 0, False, (20, 20, 20), {"fill"}),
        ("bergaris & berbayangan", 4, True, (255, 255, 255), {"fill", "outline", "shadow"}),
    ],
)
def test_mask_matches_key(
    name: str, stroke: int, shadow: bool, fill_color: tuple[int, int, int], parts: set[str]
) -> None:
    rgb, key, quad = _scene(stroke=stroke, shadow=shadow, fill_color=fill_color)
    result = build_mask(rgb, [MaskRequest(7, quad)])

    region = result.regions[0]
    assert region.id == 7
    assert not region.low_confidence, name
    assert _iou(result.mask, key) >= 0.85, name
    assert parts <= set(region.parts), name
    assert result.mask.shape == (H, W)
    assert set(np.unique(result.mask)) <= {0, 255}


def test_mask_is_per_letter_not_box() -> None:
    rgb, key, quad = _scene(stroke=4)
    result = build_mask(rgb, [MaskRequest(1, quad)])
    box = np.zeros((H, W), np.uint8)
    cv2.fillPoly(box, [np.round(np.array(quad)).astype(np.int32)], 255)
    # Masker kotak penuh jauh lebih besar dari huruf; masker per huruf tidak.
    assert (result.mask > 0).sum() < 0.8 * (box > 0).sum()
    assert _iou(box, key) < 0.85 <= _iou(result.mask, key)


def test_rotated_text() -> None:
    rgb, key, quad = _scene(stroke=4, angle=12)
    result = build_mask(rgb, [MaskRequest(1, quad)])
    assert not result.regions[0].low_confidence
    assert _iou(result.mask, key) >= 0.85


def test_dilation_grows_mask_and_bbox() -> None:
    rgb, _, quad = _scene(stroke=4)
    sizes = []
    for dilate in (0, 3, 8):
        result = build_mask(rgb, [MaskRequest(1, quad)], dilate=dilate)
        sizes.append(int((result.mask > 0).sum()))
        region = result.regions[0]
        assert region.pixels == sizes[-1]
    assert sizes[0] < sizes[1] < sizes[2]
    base = build_mask(rgb, [MaskRequest(1, quad)]).mask > 0
    grown = build_mask(rgb, [MaskRequest(1, quad)], dilate=3).mask > 0
    assert not (base & ~grown).any()  # pelebaran hanya menambah


def test_bbox_matches_mask() -> None:
    rgb, _, quad = _scene(stroke=4)
    result = build_mask(rgb, [MaskRequest(1, quad)], dilate=2)
    ys, xs = np.nonzero(result.mask)
    assert result.regions[0].bbox == (int(xs.min()), int(ys.min()), int(xs.max()) + 1, int(ys.max()) + 1)


def test_mask_never_leaves_its_neighbourhood() -> None:
    rgb, _, quad = _scene(stroke=4)
    result = build_mask(rgb, [MaskRequest(1, quad)], dilate=4)
    x0, y0, x1, y1 = result.regions[0].bbox
    pts = np.array(quad)
    reach = text_height(quad) * 0.25 + 2 + 4 + 1
    assert x0 >= pts[:, 0].min() - reach and x1 <= pts[:, 0].max() + reach + 1
    assert y0 >= pts[:, 1].min() - reach and y1 <= pts[:, 1].max() + reach + 1


def test_word_inside_line_uses_avoid_polygons() -> None:
    """Satu kata di tengah baris: huruf kata tetangga bukan latar dan tidak ikut dimasker."""
    font = ImageFont.load_default(size=80)
    line_text = "SAYA KETIKA GAJIAN"
    fill = _layer(text=line_text)
    outline = _layer(text=line_text, stroke=4)
    rgb = np.clip(_over(_over(_background(), outline, (0, 0, 0)), fill, (255, 255, 255)), 0, 255).astype(
        np.uint8
    )

    probe = ImageDraw.Draw(Image.new("L", (1, 1)))
    x0 = W / 2 - probe.textlength(line_text, font=font) / 2 + probe.textlength("SAYA ", font=font)
    x1 = x0 + probe.textlength("KETIKA", font=font)
    rows = np.nonzero(fill.max(axis=1) > 0.5)[0]
    word = [
        (x0 - 2, rows.min() - 3.0),
        (x1 + 2, rows.min() - 3.0),
        (x1 + 2, rows.max() + 3.0),
        (x0 - 2, rows.max() + 3.0),
    ]
    key = np.zeros((H, W), bool)
    key[:, int(x0) - 6 : int(x1) + 6] = True
    key &= outline >= KEY_ALPHA

    result = build_mask(rgb, [MaskRequest(3, word)], avoid=[_ocr_quad(fill)])
    assert not result.regions[0].low_confidence
    assert _iou(result.mask, key) >= 0.85
    assert not result.mask[:, : int(x0) - 8].any() and not result.mask[:, int(x1) + 8 :].any()


def test_low_contrast_falls_back_to_box() -> None:
    rng = np.random.default_rng(1)
    base = np.full((H, W, 3), 120, np.float32) + rng.normal(0, 3, (H, W, 3))
    fill = _layer()
    rgb = np.clip(_over(base, fill, (128, 128, 128)), 0, 255).astype(np.uint8)
    quad = _ocr_quad(fill)

    result = build_mask(rgb, [MaskRequest(1, quad)], dilate=2)
    region = result.regions[0]
    assert region.low_confidence and region.reason == "no_contrast"
    assert region.parts == []
    box = np.zeros((H, W), np.uint8)
    cv2.fillPoly(box, [np.round(np.array(quad)).astype(np.int32)], 1)
    assert (result.mask[box > 0] == 255).all()  # kotak penuh (+ pelebaran)
    assert region.background.startswith("#") and len(region.background) == 7


def test_tiny_text_falls_back_to_box() -> None:
    rgb = np.clip(_background(), 0, 255).astype(np.uint8)
    quad = [(100.0, 100.0), (160.0, 100.0), (160.0, 108.0), (100.0, 108.0)]
    region = build_mask(rgb, [MaskRequest(1, quad)]).regions[0]
    assert region.low_confidence and region.reason == "too_small"


def test_background_color_is_dominant_band_color() -> None:
    rgb = np.full((H, W, 3), (200, 30, 40), np.uint8)
    fill = _layer()
    rgb = np.clip(_over(rgb.astype(np.float32), fill, (255, 255, 255)), 0, 255).astype(np.uint8)
    region = build_mask(rgb, [MaskRequest(1, _ocr_quad(fill))]).regions[0]
    assert region.background == "#c81e28"


def test_several_regions_and_outside_untouched() -> None:
    rgb, _, quad = _scene(stroke=4)
    far = [(10.0, 10.0), (40.0, 10.0), (40.0, 30.0), (10.0, 30.0)]  # latar polos → kotak (tidak ada teks)
    result = build_mask(rgb, [MaskRequest(1, quad), MaskRequest(2, far)])
    assert [r.id for r in result.regions] == [1, 2]
    assert result.regions[1].low_confidence
    # Di luar kedua area (dengan jangkauan pad), masker kosong.
    outside = np.ones((H, W), bool)
    outside[0:60, 0:70] = False
    x0, y0, x1, y1 = result.regions[0].bbox
    outside[y0:y1, x0:x1] = False
    assert not result.mask[outside].any()


def test_region_outside_image_is_empty() -> None:
    rgb, _, _ = _scene()
    result = build_mask(
        rgb, [MaskRequest(1, [(5000.0, 5000.0), (5100.0, 5000.0), (5100.0, 5050.0), (5000.0, 5050.0)])]
    )
    assert result.regions[0].pixels == 0 and result.regions[0].low_confidence
    assert not result.mask.any()


def test_deterministic() -> None:
    rgb, _, quad = _scene(stroke=4, shadow=True)
    a = build_mask(rgb, [MaskRequest(1, quad)], dilate=2).mask
    b = build_mask(rgb, [MaskRequest(1, quad)], dilate=2).mask
    assert np.array_equal(a, b)


# ------------------------------------------------------------------ endpoint


def _post(client: TestClient, rgb: np.ndarray, params: object) -> object:
    return client.post(
        "/v1/mask/text",
        headers=AUTH,
        files={"image": ("image", _png(rgb), "image/png")},
        data={"params": json.dumps(params)},
    )


def test_endpoint_returns_png_and_summary(client: TestClient) -> None:
    rgb, key, quad = _scene(stroke=4)
    res = _post(client, rgb, {"regions": [{"id": 11, "polygon": quad}], "avoid": [quad], "dilate": 0})
    assert res.status_code == 200  # type: ignore[attr-defined]
    assert res.headers["content-type"] == "image/png"  # type: ignore[attr-defined]
    meta = json.loads(res.headers["x-result"])  # type: ignore[attr-defined]
    assert meta["width"] == W and meta["height"] == H and meta["dilate"] == 0
    region = meta["regions"][0]
    assert region["id"] == 11 and region["low_confidence"] is False and region["reason"] is None
    assert {"fill", "outline"} <= set(region["parts"])
    assert len(region["bbox"]) == 4 and region["pixels"] > 0
    assert {"decode_ms", "mask_ms", "encode_ms"} <= set(meta["timings"])

    mask = np.asarray(Image.open(io.BytesIO(res.content)))  # type: ignore[attr-defined]
    assert mask.shape == (H, W) and mask.dtype == np.uint8
    assert _iou(mask, key) >= 0.85


@pytest.mark.parametrize(
    "params",
    [
        {},
        {"regions": []},
        {"regions": [{"id": 1, "polygon": [[0, 0], [1, 0], [1, 1]]}]},
        {"regions": [{"id": 0, "polygon": [[0, 0], [9, 0], [9, 9], [0, 9]]}]},
        {"regions": [{"id": 1, "polygon": [[0, 0], [9, 0], [9, 9], [0, "x"]]}]},
        {"regions": [{"id": 1, "polygon": [[0, 0], [9, 0], [9, 9], [0, 1e9]]}]},
        {"regions": [{"id": 1, "polygon": [[0, 0], [9, 0], [9, 9], [0, 9]]}], "dilate": 99},
        {"regions": [{"id": 1, "polygon": [[0, 0], [9, 0], [9, 9], [0, 9]]}], "avoid": [[[0, 0]]]},
        {"regions": [{"id": i + 1, "polygon": [[0, 0], [9, 0], [9, 9], [0, 9]]} for i in range(101)]},
    ],
)
def test_endpoint_rejects_bad_params(client: TestClient, params: object) -> None:
    rgb, _, _ = _scene()
    res = _post(client, rgb, params)
    assert res.status_code == 422  # type: ignore[attr-defined]
    assert res.json()["error"]["code"] == "invalid_params"  # type: ignore[attr-defined]


def test_endpoint_rejects_non_json_params(client: TestClient) -> None:
    res = client.post(
        "/v1/mask/text",
        headers=AUTH,
        files={"image": ("i", b"x", "image/png")},
        data={"params": "{bukan json"},
    )
    assert res.status_code == 422 and res.json()["error"]["code"] == "invalid_params"


def test_endpoint_rejects_corrupt_image(client: TestClient) -> None:
    params = {"regions": [{"id": 1, "polygon": [[0, 0], [9, 0], [9, 9], [0, 9]]}]}
    res = client.post(
        "/v1/mask/text",
        headers=AUTH,
        files={"image": ("i", b"bukan gambar", "image/png")},
        data={"params": json.dumps(params)},
    )
    assert res.status_code == 422 and res.json()["error"]["code"] == "corrupt_image"


def test_endpoint_requires_token(client: TestClient) -> None:
    res = client.post("/v1/mask/text", files={"image": ("i", b"x", "image/png")}, data={"params": "{}"})
    assert res.status_code == 401


def test_endpoint_busy_returns_503() -> None:
    app = create_app(make_settings())
    app.state.heavy = HeavyLimiter(1, wait_seconds=0.05)
    client = TestClient(app)
    rgb, _, quad = _scene()
    hold = threading.Event()
    release = threading.Event()

    def occupy() -> None:
        with app.state.heavy.slot():
            hold.set()
            release.wait(5)

    t = threading.Thread(target=occupy)
    t.start()
    hold.wait(5)
    try:
        res = _post(client, rgb, {"regions": [{"id": 1, "polygon": quad}]})
        assert res.status_code == 503  # type: ignore[attr-defined]
        assert res.json()["error"]["code"] == "busy"  # type: ignore[attr-defined]
    finally:
        release.set()
        t.join()
