"""OCR /v1/detect. Gambar uji dibuat sintetis (font bawaan Pillow); test bertanda `models` butuh ONNX asli."""

from __future__ import annotations

import io
import threading
from pathlib import Path

import numpy as np
import pytest
from fastapi.testclient import TestClient
from PIL import Image, ImageDraw, ImageFont

from menimpa_vision.core.ocr import (
    DecodedChar,
    Line,
    OcrResult,
    Word,
    char_pitch,
    ctc_decode,
    is_text,
    order_quad,
    split_words,
    sub_quad,
    to_points,
    word_bounds,
)
from menimpa_vision.main import create_app
from menimpa_vision.runtime.limiter import BusyError, HeavyLimiter
from tests.conftest import TEST_TOKEN, make_settings

AUTH = {"X-Vision-Token": TEST_TOKEN}


def _png(img: Image.Image) -> bytes:
    out = io.BytesIO()
    img.save(out, "PNG")
    return out.getvalue()


def _meme(lines: list[str], size: tuple[int, int] = (1280, 720)) -> bytes:
    """Latar gradien + teks putih bergaris hitam ala meme."""
    w, h = size
    arr = np.zeros((h, w, 3), np.uint8)
    arr[..., 0] = np.linspace(30, 90, h, dtype=np.uint8)[:, None]
    arr[..., 2] = np.linspace(120, 60, h, dtype=np.uint8)[:, None]
    img = Image.fromarray(arr, "RGB")
    draw = ImageDraw.Draw(img)
    font = ImageFont.load_default(size=72)
    for i, text in enumerate(lines):
        y = 90 + i * (h - 180) // max(1, len(lines) - 1)
        draw.text((w / 2, y), text, font=font, fill="white", stroke_width=4, stroke_fill="black", anchor="mm")
    return _png(img)


# ------------------------------------------------------------------ fungsi murni


def test_order_quad_returns_tl_tr_br_bl() -> None:
    pts = np.array([[10, 50], [10, 10], [90, 10], [90, 50]], np.float32)
    assert order_quad(pts).tolist() == [[10, 10], [90, 10], [90, 50], [10, 50]]


def test_ctc_decode_drops_blank_and_repeats() -> None:
    charset = ["", "A", "B", " "]
    steps = [1, 1, 0, 1, 2, 2, 3, 2]
    probs = np.full((len(steps), 4), 0.01, np.float32)
    for i, k in enumerate(steps):
        probs[i, k] = 0.9
    decoded = ctc_decode(probs, charset)
    assert decoded.text == "AAB B"
    assert [c.step for c in decoded.chars] == [0, 3, 4, 6, 7]
    assert decoded.score == pytest.approx(0.9)


def test_split_words_on_space_and_wide_gap() -> None:
    chars = [
        DecodedChar(c, s, 0.8)
        for c, s in [("H", 0), ("I", 2), (" ", 4), ("Y", 6), ("O", 8), ("U", 30), ("X", 32)]
    ]
    words = split_words(chars)
    assert [w.text for w in words] == ["HI", "YO", "UX"]
    assert (words[1].first_step, words[1].last_step) == (6, 8)


def test_word_bounds_pad_half_pitch() -> None:
    chars = [DecodedChar(c, s, 0.8) for c, s in [("A", 10), ("B", 14), (" ", 18), ("C", 22), ("D", 26)]]
    assert char_pitch(chars) == 4.0
    first = split_words(chars)[0]
    assert word_bounds(first, char_pitch(chars)) == (8.5, 16.5)
    assert word_bounds(first, 0.0) == (9.5, 15.5)  # satu huruf/tanpa info jarak: bantalan minimal


def test_is_text_drops_lone_symbols_and_low_scores() -> None:
    assert is_text("HALO", 0.9)
    assert is_text("3!", 0.6)
    assert not is_text("©", 0.72)  # lingkaran besar terbaca sebagai simbol
    assert not is_text("  ", 0.99)
    assert not is_text("HALO", 0.3)


def test_split_words_empty() -> None:
    assert split_words([DecodedChar(" ", 0, 0.9)]) == []


def test_sub_quad_interpolates_along_line() -> None:
    quad = np.array([[0, 0], [100, 0], [100, 20], [0, 20]], np.float32)
    assert sub_quad(quad, 0.25, 0.5).tolist() == [[25, 0], [50, 0], [50, 20], [25, 20]]
    assert sub_quad(quad, -1, 2).tolist() == quad.tolist()


def test_to_points_clamps_to_image() -> None:
    quad = np.array([[-5, -2], [120.04, 0], [120, 30], [0, 30]], np.float32)
    assert to_points(quad, 100, 25) == [(0.0, 0.0), (100.0, 0.0), (100.0, 25.0), (0.0, 25.0)]


def test_limiter_times_out_when_full() -> None:
    limiter = HeavyLimiter(1, wait_seconds=0.05)
    with limiter.slot(), pytest.raises(BusyError), limiter.slot():
        pass
    with limiter.slot():  # slot dilepas kembali
        pass


# ------------------------------------------------------------------ endpoint (mesin palsu)


class FakeEngine:
    def __init__(self) -> None:
        self.calls = 0

    def run(self, rgb: np.ndarray) -> OcrResult:
        self.calls += 1
        w = rgb.shape[1]
        word = Word([(1.0, 2.0), (5.0, 2.0), (5.0, 6.0), (1.0, 6.0)], "HAI", 0.9)
        line = Line([(1.0, 2.0), (float(w), 2.0), (float(w), 6.0), (1.0, 6.0)], "HAI", 0.9, [word])
        return OcrResult([line], {"det_ms": 1, "rec_ms": 2})


def _client(engine: object | None = None, **settings: object) -> TestClient:
    app = create_app(make_settings(**settings))
    registry = app.state.models
    registry._loaders["ocr"] = lambda: engine if engine is not None else FakeEngine()
    return TestClient(app)


def test_detect_requires_token() -> None:
    client = _client()
    r = client.post("/v1/detect", files={"image": ("i.png", _png(Image.new("RGB", (8, 8))), "image/png")})
    assert r.status_code == 401


def test_detect_returns_lines_words_and_timings() -> None:
    client = _client()
    body = _png(Image.new("RGB", (40, 20), "white"))
    r = client.post("/v1/detect", headers=AUTH, files={"image": ("i.png", body, "image/png")})
    assert r.status_code == 200
    data = r.json()
    assert (data["width"], data["height"]) == (40, 20)
    assert data["lines"][0]["polygon"] == [[1.0, 2.0], [40.0, 2.0], [40.0, 6.0], [1.0, 6.0]]
    assert data["lines"][0]["words"][0]["text"] == "HAI"
    assert set(data["timings"]) == {"decode_ms", "det_ms", "rec_ms"}


def test_detect_rejects_corrupt_image() -> None:
    r = _client().post("/v1/detect", headers=AUTH, files={"image": ("i.png", b"bukan gambar", "image/png")})
    assert r.status_code == 422
    assert r.json()["error"]["code"] == "corrupt_image"


def test_detect_reports_missing_model(tmp_path: Path) -> None:
    (tmp_path / "models.toml").write_text(
        'schema_version = 1\n[[model]]\nname = "ocr_det"\nfile = "ocr/det.onnx"\nurls = ["https://example.org/det.onnx"]\n'
        'sha256 = "' + "0" * 64 + '"\nbytes = 1\nlicense = "Apache-2.0"\nsource = "uji"\npurpose = "uji"\n',
        encoding="utf-8",
    )
    client = TestClient(create_app(make_settings(models_dir=tmp_path)))
    r = client.post(
        "/v1/detect", headers=AUTH, files={"image": ("i.png", _png(Image.new("RGB", (8, 8))), "image/png")}
    )
    assert r.status_code == 422
    assert r.json()["error"]["code"] == "model_missing"


def test_detect_busy_when_slot_taken() -> None:
    app = create_app(make_settings())
    app.state.models._loaders["ocr"] = FakeEngine
    app.state.heavy = HeavyLimiter(1, wait_seconds=0.05)
    taken = threading.Event()
    release = threading.Event()

    def hold() -> None:
        with app.state.heavy.slot():
            taken.set()
            release.wait(2)

    t = threading.Thread(target=hold)
    t.start()
    taken.wait(1)
    try:
        r = TestClient(app).post(
            "/v1/detect",
            headers=AUTH,
            files={"image": ("i.png", _png(Image.new("RGB", (8, 8))), "image/png")},
        )
    finally:
        release.set()
        t.join()
    assert r.status_code == 503
    assert r.json()["error"]["code"] == "busy"


# ------------------------------------------------------------------ model asli


@pytest.mark.models
def test_detect_real_models_on_synthetic_meme() -> None:
    client = TestClient(create_app(make_settings()))
    body = _meme(["SAYA KETIKA GAJIAN", "TIGA HARI KEMUDIAN"])
    r = client.post("/v1/detect", headers=AUTH, files={"image": ("meme.png", body, "image/png")})
    assert r.status_code == 200, r.text
    lines = r.json()["lines"]
    texts = [ln["text"].upper() for ln in lines]
    assert texts == ["SAYA KETIKA GAJIAN", "TIGA HARI KEMUDIAN"], texts
    top = lines[0]
    assert [w["text"].upper() for w in top["words"]] == ["SAYA", "KETIKA", "GAJIAN"]
    assert top["score"] > 0.8
    ys = [p[1] for p in top["polygon"]]
    assert min(ys) < 90 < max(ys)
    # Kata berurutan kiri→kanan dan berada di dalam baris.
    lefts = [w["polygon"][0][0] for w in top["words"]]
    assert lefts == sorted(lefts)
    line_x = [p[0] for p in top["polygon"]]
    for w in top["words"]:
        assert min(line_x) - 2 <= w["polygon"][0][0] and w["polygon"][1][0] <= max(line_x) + 2


@pytest.mark.models
def test_detect_real_models_no_text() -> None:
    client = TestClient(create_app(make_settings()))
    img = Image.open(io.BytesIO(_meme([])))
    ImageDraw.Draw(img).ellipse((490, 210, 790, 510), fill=(250, 200, 60))  # bentuk besar tanpa teks
    r = client.post("/v1/detect", headers=AUTH, files={"image": ("k.png", _png(img), "image/png")})
    assert r.status_code == 200
    assert r.json()["lines"] == []
