"""Inpainting /v1/inpaint & /v1/pipeline/detect-and-mask (T-16).

Inti: hasil hanya boleh mengubah piksel di dalam masker yang sudah di-feather; di luar itu selisih
harus tepat 0.
LaMa asli diuji di test bertanda `models`; test lain memakai LaMa palsu (mengembalikan warna tetap).
"""

from __future__ import annotations

import base64
import io
import json
import threading
from pathlib import Path

import cv2
import numpy as np
import pytest
from fastapi.testclient import TestClient
from PIL import Image, ImageDraw, ImageFont

from menimpa_vision.core.inpaint import (
    LAMA_SIZE,
    LamaEngine,
    composite,
    feather_alpha,
    groups,
    inpaint,
    merge_crops,
    ring_color,
)
from menimpa_vision.core.ocr import Line, OcrResult, Word
from menimpa_vision.main import create_app
from menimpa_vision.runtime.limiter import HeavyLimiter
from tests.conftest import TEST_TOKEN, make_settings

AUTH = {"X-Vision-Token": TEST_TOKEN}
W, H = 640, 240


def _scene(seed: int = 3) -> tuple[np.ndarray, np.ndarray]:
    """Latar gradien berderau + teks putih; masker = piksel teks dilebarkan 2 px."""
    rng = np.random.default_rng(seed)
    bg = np.zeros((H, W, 3), np.float32)
    bg[..., 0] = np.linspace(30, 180, W)[None, :]
    bg[..., 1] = np.linspace(90, 40, H)[:, None]
    bg[..., 2] = 120
    bg = np.clip(bg + rng.normal(0, 3, bg.shape), 0, 255).astype(np.uint8)
    img = Image.fromarray(bg)
    layer = Image.new("L", (W, H), 0)
    ImageDraw.Draw(layer).text(
        (W / 2, H / 2), "HAPUS SAYA", font=ImageFont.load_default(size=64), fill=255, anchor="mm"
    )
    img.paste((255, 255, 255), mask=layer)
    mask = cv2.dilate((np.asarray(layer) > 0).astype(np.uint8) * 255, np.ones((5, 5), np.uint8))
    return np.asarray(img).copy(), mask


def _fake_lama(rgb: np.ndarray, mask: np.ndarray) -> np.ndarray:
    assert rgb.shape == (LAMA_SIZE, LAMA_SIZE, 3)
    assert mask.shape == (LAMA_SIZE, LAMA_SIZE)
    out = rgb.copy()
    out[mask > 0] = (10, 200, 30)
    return out


# ------------------------------------------------------------------ inti


@pytest.mark.parametrize("method", ["cv_ns", "cv_telea", "flat", "lama"])
@pytest.mark.parametrize("feather", [0, 2, 4])
def test_zero_diff_outside_feathered_mask(method: str, feather: int) -> None:
    rgb, mask = _scene()
    res = inpaint(rgb, mask, method, feather=feather, lama=_fake_lama)  # type: ignore[arg-type]
    out = composite(rgb, res.patches)
    allowed = (
        cv2.dilate(
            (mask > 0).astype(np.uint8), cv2.getStructuringElement(cv2.MORPH_ELLIPSE, (2 * feather + 1,) * 2)
        )
        > 0
    )
    assert np.array_equal(out[~allowed], rgb[~allowed])
    # Teks benar-benar berubah di dalam masker.
    assert np.abs(out[mask > 0].astype(int) - rgb[mask > 0].astype(int)).mean() > 20


def test_feather_alpha_is_full_inside_and_zero_beyond_radius() -> None:
    m = np.zeros((40, 40), np.uint8)
    m[15:25, 15:25] = 255
    a = feather_alpha(m, 3)
    assert (a[m > 0] == 1).all()
    dist = cv2.distanceTransform((m == 0).astype(np.uint8), cv2.DIST_L2, cv2.DIST_MASK_PRECISE)
    assert (a[dist > 3] == 0).all()
    assert 0 < a[20, 13] < 1  # 2 px di luar: setengah jalan


def test_cv_removes_text_close_to_background() -> None:
    rgb, mask = _scene()
    rng = np.random.default_rng(3)
    bg = np.zeros((H, W, 3), np.float32)
    bg[..., 0] = np.linspace(30, 180, W)[None, :]
    bg[..., 1] = np.linspace(90, 40, H)[:, None]
    bg[..., 2] = 120
    bg = np.clip(bg + rng.normal(0, 3, bg.shape), 0, 255).astype(np.uint8)
    out = composite(rgb, inpaint(rgb, mask, "cv_ns").patches)
    sel = mask > 0
    assert np.abs(out[sel].astype(float) - bg[sel].astype(float)).mean() < 8


def test_adjacent_components_merge_into_one_patch() -> None:
    rgb, mask = _scene()
    assert len(groups(mask)) == 1  # huruf-huruf satu baris = satu kelompok
    res = inpaint(rgb, mask, "cv_ns")
    assert len(res.patches) == 1


def test_distant_areas_stay_separate() -> None:
    m = np.zeros((300, 600), np.uint8)
    m[20:40, 20:120] = 255
    m[22:38, 130:200] = 255  # 10 px dari kotak pertama → digabung
    m[240:270, 400:560] = 255  # jauh → terpisah
    assert groups(m) == [(20, 20, 200, 40), (400, 240, 560, 270)]
    rgb = np.full((300, 600, 3), 128, np.uint8)
    res = inpaint(rgb, m, "flat", feather=2)
    assert [(p.x, p.y) for p in res.patches] == [(18, 18), (398, 238)]
    assert sum(p.pixels for p in res.patches) == int((m > 0).sum())


def test_flat_uses_given_color_or_ring_median() -> None:
    rgb = np.full((60, 60, 3), (40, 80, 120), np.uint8)
    rgb[20:40, 20:40] = 255
    m = np.zeros((60, 60), np.uint8)
    m[20:40, 20:40] = 255
    assert tuple(ring_color(rgb, m)) == (40, 80, 120)
    auto = inpaint(rgb, m, "flat", feather=0).patches[0]
    assert tuple(auto.rgba[5, 5]) == (40, 80, 120, 255)
    fixed = inpaint(rgb, m, "flat", color="#ff0010", feather=0).patches[0]
    assert tuple(fixed.rgba[5, 5]) == (255, 0, 16, 255)


@pytest.mark.parametrize("strategy", ["square", "resize", "tiles"])
def test_lama_strategies_fill_wide_band(strategy: str) -> None:
    rgb = np.full((400, 1600, 3), 90, np.uint8)
    m = np.zeros((400, 1600), np.uint8)
    m[180:220, 100:1500] = 255
    calls: list[int] = []

    def runner(img: np.ndarray, mk: np.ndarray) -> np.ndarray:
        calls.append(1)
        return _fake_lama(img, mk)

    res = inpaint(
        rgb,
        m,
        "lama",
        lama=runner,
        strategy=strategy,  # type: ignore[arg-type]
        harmonize_colors=False,
    )
    out = composite(rgb, res.patches)
    assert (out[200, 110:1490, 1] > 150).all()  # warna LaMa palsu di sepanjang pita
    assert res.lama_runs == len(calls)
    assert res.lama_runs >= (3 if strategy == "tiles" else 1)


def test_square_runs_lama_once_for_meme_top_and_bottom_bands() -> None:
    # Pita atas & bawah meme 1080p: persegi konteks keduanya terpotong setinggi gambar -> satu panggilan LaMa.
    rgb = np.full((1080, 1920, 3), 90, np.uint8)
    m = np.zeros((1080, 1920), np.uint8)
    m[60:170, 200:1700] = 255
    m[910:1020, 300:1600] = 255
    calls: list[int] = []

    def runner(img: np.ndarray, mk: np.ndarray) -> np.ndarray:
        calls.append(int(mk.sum()))
        return _fake_lama(img, mk)

    res = inpaint(rgb, m, "lama", lama=runner, harmonize_colors=False)
    assert (res.lama_runs, len(calls), len(res.patches)) == (1, 1, 2)
    out = composite(rgb, res.patches)
    assert (out[115, 210:1690, 1] > 150).all() and (out[965, 310:1590, 1] > 150).all()
    assert np.array_equal(out[400:700], rgb[400:700])


def test_merge_crops_keeps_distant_small_crops_apart() -> None:
    assert merge_crops([(0, 0, 100, 100), (500, 500, 600, 600)]) == [
        ((0, 0, 100, 100), [0]),
        ((500, 500, 600, 600), [1]),
    ]
    assert merge_crops([(0, 0, 1000, 1000), (20, 10, 1010, 1000)]) == [((0, 0, 1010, 1000), [0, 1])]


def test_lama_engine_zeroes_masked_pixels() -> None:
    seen: dict[str, np.ndarray] = {}

    class Session:
        def get_inputs(self) -> list[object]:
            class Inp:
                def __init__(self, name: str) -> None:
                    self.name = name

            return [Inp("image"), Inp("mask")]

        def run(self, _: object, feeds: dict[str, np.ndarray]) -> list[np.ndarray]:
            seen.update(feeds)
            return [np.full((1, 3, LAMA_SIZE, LAMA_SIZE), 300.0, np.float32)]

    rgb = np.full((LAMA_SIZE, LAMA_SIZE, 3), 255, np.uint8)
    m = np.zeros((LAMA_SIZE, LAMA_SIZE), np.uint8)
    m[:10] = 1
    out = LamaEngine(Session()).run(rgb, m)
    assert out.max() == 255  # dipotong ke 0..255
    assert seen["image"][0, :, :10].max() == 0 and seen["image"][0, :, 10:].min() == 1.0
    assert seen["mask"].shape == (1, 1, LAMA_SIZE, LAMA_SIZE)


# ------------------------------------------------------------------ endpoint


def _png(arr: np.ndarray) -> bytes:
    buf = io.BytesIO()
    Image.fromarray(arr).save(buf, format="PNG")
    return buf.getvalue()


class FakeLama:
    def run(self, rgb: np.ndarray, mask: np.ndarray) -> np.ndarray:
        return _fake_lama(rgb, mask)


def _client() -> TestClient:
    app = create_app(make_settings())
    app.state.models._loaders["lama"] = FakeLama
    return TestClient(app)


def _post(client: TestClient, rgb: np.ndarray, mask: np.ndarray, params: dict[str, object]) -> object:
    return client.post(
        "/v1/inpaint",
        headers=AUTH,
        files={"image": ("i.png", _png(rgb), "image/png"), "mask": ("m.png", _png(mask), "image/png")},
        data={"params": json.dumps(params)},
    )


@pytest.mark.parametrize("method", ["cv_ns", "flat", "lama"])
def test_endpoint_returns_rgba_patches(method: str) -> None:
    rgb, mask = _scene()
    res = _post(_client(), rgb, mask, {"method": method, "feather": 2})
    assert res.status_code == 200  # type: ignore[attr-defined]
    data = res.json()  # type: ignore[attr-defined]
    assert (data["width"], data["height"], data["method"]) == (W, H, method)
    assert data["strategy"] == ("square" if method == "lama" else None)
    assert {"decode_ms", "inpaint_ms", "encode_ms", "lama_runs"} <= set(data["timings"])
    out = rgb.astype(np.float32)
    for p in data["patches"]:
        patch = np.asarray(Image.open(io.BytesIO(base64.b64decode(p["png"]))).convert("RGBA"))
        assert patch.shape == (p["height"], p["width"], 4)
        a = patch[..., 3:4] / 255.0
        region = out[p["y"] : p["y"] + p["height"], p["x"] : p["x"] + p["width"]]
        region[:] = region * (1 - a) + patch[..., :3] * a
    out8 = np.clip(np.round(out), 0, 255).astype(np.uint8)
    allowed = (
        cv2.dilate((mask > 0).astype(np.uint8), cv2.getStructuringElement(cv2.MORPH_ELLIPSE, (5, 5))) > 0
    )
    assert np.array_equal(out8[~allowed], rgb[~allowed])


def test_endpoint_requires_token() -> None:
    res = _client().post("/v1/inpaint", files={"image": ("i", b"x"), "mask": ("m", b"x")})
    assert res.status_code == 401


@pytest.mark.parametrize(
    "params",
    [
        {},
        {"method": "blur"},
        {"method": "flat", "color": "merah"},
        {"method": "cv_ns", "feather": 9},
        {"method": "lama", "strategy": "x"},
    ],
)
def test_endpoint_rejects_bad_params(params: dict[str, object]) -> None:
    rgb, mask = _scene()
    res = _post(_client(), rgb, mask, params)
    assert res.status_code == 422  # type: ignore[attr-defined]
    assert res.json()["error"]["code"] == "invalid_params"  # type: ignore[attr-defined]


def test_endpoint_rejects_mask_size_mismatch() -> None:
    rgb, mask = _scene()
    res = _post(_client(), rgb, mask[:100], {"method": "cv_ns"})
    assert res.status_code == 422  # type: ignore[attr-defined]
    assert res.json()["error"]["code"] == "invalid_params"  # type: ignore[attr-defined]


def test_endpoint_rejects_corrupt_image() -> None:
    _, mask = _scene()
    res = _client().post(
        "/v1/inpaint",
        headers=AUTH,
        files={"image": ("i.png", b"rusak", "image/png"), "mask": ("m.png", _png(mask), "image/png")},
        data={"params": json.dumps({"method": "cv_ns"})},
    )
    assert res.status_code == 422
    assert res.json()["error"]["code"] == "corrupt_image"


def test_endpoint_reports_missing_lama(tmp_path: Path) -> None:
    (tmp_path / "models.toml").write_text(
        'schema_version = 1\n[[model]]\nname = "lama"\nfile = "lama/x.onnx"\nurls = ["https://example.org/x.onnx"]\n'
        'sha256 = "' + "0" * 64 + '"\nbytes = 1\nlicense = "Apache-2.0"\nsource = "uji"\npurpose = "uji"\n',
        encoding="utf-8",
    )
    client = TestClient(create_app(make_settings(models_dir=tmp_path)))
    rgb, mask = _scene()
    res = _post(client, rgb, mask, {"method": "lama"})
    assert res.status_code == 422  # type: ignore[attr-defined]
    assert res.json()["error"]["code"] == "model_missing"  # type: ignore[attr-defined]


def test_endpoint_busy_returns_503() -> None:
    app = create_app(make_settings())
    app.state.heavy = HeavyLimiter(1, wait_seconds=0.05)
    rgb, mask = _scene()
    hold, release = threading.Event(), threading.Event()

    def occupy() -> None:
        with app.state.heavy.slot():
            hold.set()
            release.wait(5)

    t = threading.Thread(target=occupy)
    t.start()
    hold.wait(5)
    try:
        res = _post(TestClient(app), rgb, mask, {"method": "cv_ns"})
        assert res.status_code == 503  # type: ignore[attr-defined]
    finally:
        release.set()
        t.join()


# ------------------------------------------------------------------ pipeline


class FakeOcr:
    def run(self, rgb: np.ndarray) -> OcrResult:
        quad = [(150.0, 90.0), (490.0, 90.0), (490.0, 150.0), (150.0, 150.0)]
        return OcrResult(
            [Line(quad, "HAPUS SAYA", 0.9, [Word(quad, "HAPUS", 0.9)])], {"det_ms": 1, "rec_ms": 2}
        )


def test_pipeline_detect_and_mask() -> None:
    app = create_app(make_settings())
    app.state.models._loaders["ocr"] = FakeOcr
    rgb, key = _scene()
    res = TestClient(app).post(
        "/v1/pipeline/detect-and-mask",
        headers=AUTH,
        files={"image": ("i.png", _png(rgb), "image/png")},
        data={"params": json.dumps({"dilate": 2})},
    )
    assert res.status_code == 200
    meta = json.loads(res.headers["X-Result"])
    assert (meta["width"], meta["height"], meta["dilate"]) == (W, H, 2)
    assert meta["lines"][0]["text"] == "HAPUS SAYA"
    assert [r["id"] for r in meta["regions"]] == [1]
    assert {"decode_ms", "det_ms", "rec_ms", "mask_ms"} <= set(meta["timings"])
    m = np.asarray(Image.open(io.BytesIO(res.content)).convert("L"))
    assert m.shape == (H, W)
    text = cv2.erode(key, np.ones((5, 5), np.uint8)) > 0  # kunci = teks sebelum dilebarkan 2 px
    assert (m[text] > 0).mean() > 0.95


def test_pipeline_rejects_bad_params() -> None:
    res = _client().post(
        "/v1/pipeline/detect-and-mask",
        headers=AUTH,
        files={"image": ("i.png", b"x", "image/png")},
        data={"params": json.dumps({"dilate": 99})},
    )
    assert res.status_code == 422
    assert res.json()["error"]["code"] == "invalid_params"


# ------------------------------------------------------------------ model asli


@pytest.mark.models
def test_real_lama_removes_text() -> None:
    from menimpa_vision.runtime.onnx import create_session

    settings = make_settings(models_dir=Path(__file__).resolve().parent.parent / "models")
    path = settings.models_dir / "lama" / "lama_fp32.onnx"
    if not path.exists():
        pytest.skip("model LaMa belum diunduh")
    engine = LamaEngine(create_session(path, settings))
    rgb, mask = _scene()
    out = composite(rgb, inpaint(rgb, mask, "lama", lama=engine.run).patches)
    sel = mask > 0
    assert out[sel].mean() < 200  # teks putih (255) hilang
