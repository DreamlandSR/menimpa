"""Test segmentasi objek MobileSAM: cache LRU 2, .npy, titik +/-, kotak, dan cache miss (T-27)."""

from __future__ import annotations

import hashlib
import io
import json
from pathlib import Path

import numpy as np
import pytest
from fastapi.testclient import TestClient
from PIL import Image
from pydantic import SecretStr

from menimpa_vision.config import Settings
from menimpa_vision.core.sam import EMBEDDING_SHAPE, EmbeddingCache, SamEngine, decode_npy, encode_npy
from menimpa_vision.main import create_app


class _FakeEncoder:
    def __init__(self) -> None:
        self.calls = 0

    def run(self, _outputs: object, feeds: dict[str, np.ndarray]) -> list[np.ndarray]:
        self.calls += 1
        img = feeds["input_image"]
        val = float(np.mean(img))
        return [np.full(EMBEDDING_SHAPE, val, dtype=np.float32)]


class _FakeDecoder:
    def __init__(self) -> None:
        self.calls = 0
        self.last_feeds: dict[str, np.ndarray] = {}

    def run(self, _outputs: object, feeds: dict[str, np.ndarray]) -> list[np.ndarray]:
        self.calls += 1
        self.last_feeds = feeds
        h, w = int(feeds["orig_im_size"][0]), int(feeds["orig_im_size"][1])
        masks = np.full((1, 4, h, w), -5.0, dtype=np.float32)
        # Buat kotak positif di tengah pada kandidat ke-2.
        masks[0, 2, h // 4 : (3 * h) // 4, w // 4 : (3 * w) // 4] = 5.0
        iou = np.array([[0.5, 0.6, 0.95, 0.7]], dtype=np.float32)
        low_res = np.zeros((1, 4, 256, 256), dtype=np.float32)
        return [masks, iou, low_res]


def _png_bytes(w: int = 120, h: int = 80, color: tuple[int, int, int] = (100, 150, 200)) -> bytes:
    buf = io.BytesIO()
    Image.new("RGB", (w, h), color).save(buf, format="PNG")
    return buf.getvalue()


def _client_with_fake_sam(tmp_path: Path) -> tuple[TestClient, _FakeEncoder, _FakeDecoder, SamEngine]:
    settings = Settings(token=SecretStr("test-token"), models_dir=tmp_path / "models")
    app = create_app(settings)
    enc = _FakeEncoder()
    dec = _FakeDecoder()
    engine = SamEngine(enc, dec, cache_size=2)
    app.state.models._loaders["sam"] = lambda: engine
    return TestClient(app), enc, dec, engine


def test_embedding_cache_lru_2() -> None:
    cache = EmbeddingCache(max_items=2)
    a = np.ones(EMBEDDING_SHAPE, dtype=np.float32)
    b = np.full(EMBEDDING_SHAPE, 2.0, dtype=np.float32)
    c = np.full(EMBEDDING_SHAPE, 3.0, dtype=np.float32)

    cache.put("a", a)
    cache.put("b", b)
    assert cache.get("a") is not None  # 'a' jadi terbaru, 'b' jadi tertua
    cache.put("c", c)
    assert cache.get("b") is None
    assert cache.get("a") is not None
    assert cache.get("c") is not None


def test_segment_embed_cache_and_predict_with_miss_recovery(tmp_path: Path) -> None:
    client, enc, dec, engine = _client_with_fake_sam(tmp_path)
    img1 = _png_bytes(120, 80, (10, 20, 30))
    sha1 = hashlib.sha256(img1).hexdigest()

    # 1. Embed pertama -> cache miss, jalankan encoder, kembalikan .npy
    r1 = client.post(
        "/v1/segment/embed",
        headers={"X-Vision-Token": "test-token"},
        files={"image": ("img1.png", img1, "image/png")},
    )
    assert r1.status_code == 200
    meta1 = json.loads(r1.headers["x-result"])
    assert meta1["sha256"] == sha1
    assert meta1["cached"] is False
    assert enc.calls == 1
    arr = decode_npy(r1.content)
    assert arr.shape == EMBEDDING_SHAPE

    # 2. Embed ulang gambar sama -> cache hit
    r2 = client.post(
        "/v1/segment/embed",
        headers={"X-Vision-Token": "test-token"},
        files={"image": ("img1.png", img1, "image/png")},
    )
    assert r2.status_code == 200
    assert json.loads(r2.headers["x-result"])["cached"] is True
    assert enc.calls == 1

    # 3. Predict memakai cache (tanpa kirim ulang .npy)
    pred_params = {
        "sha256": sha1,
        "width": 120,
        "height": 80,
        "points": [{"x": 60, "y": 40, "label": 1}, {"x": 5, "y": 5, "label": 0}],
        "box": [20, 15, 100, 65],
    }
    p1 = client.post(
        "/v1/segment/predict",
        headers={"X-Vision-Token": "test-token"},
        data={"params": json.dumps(pred_params)},
    )
    assert p1.status_code == 200
    assert p1.headers["content-type"] == "image/png"
    pmeta = json.loads(p1.headers["x-result"])
    assert pmeta["iou"] == pytest.approx(0.95, abs=1e-3)
    assert pmeta["area_px"] == 40 * 60
    assert dec.calls == 1
    # 2 titik + 2 sudut kotak = 4 titik
    assert dec.last_feeds["point_coords"].shape == (1, 4, 2)

    # 4. Kosongkan cache -> predict tanpa .npy mengembalikan 409 embedding_cache_miss
    engine.cache.clear()
    p_miss = client.post(
        "/v1/segment/predict",
        headers={"X-Vision-Token": "test-token"},
        data={"params": json.dumps(pred_params)},
    )
    assert p_miss.status_code == 409
    assert p_miss.json()["error"]["code"] == "embedding_cache_miss"

    # 5. Kirim ulang .npy -> sukses dan mengisi cache kembali
    p_recover = client.post(
        "/v1/segment/predict",
        headers={"X-Vision-Token": "test-token"},
        data={"params": json.dumps(pred_params)},
        files={"embedding": ("emb.npy", encode_npy(arr), "application/octet-stream")},
    )
    assert p_recover.status_code == 200
    assert engine.cache.get(sha1) is not None


@pytest.mark.models
def test_segment_real_mobilesam_models() -> None:
    models_dir = Path(__file__).resolve().parents[1] / "models"
    if not (models_dir / "sam" / "mobile_sam_image_encoder.onnx").is_file():
        pytest.skip("Model MobileSAM tidak tersedia")
    settings = Settings(token=SecretStr("test-token"), models_dir=models_dir)
    client = TestClient(create_app(settings))

    img = np.full((300, 400, 3), 240, dtype=np.uint8)
    img[100:200, 150:250] = (20, 40, 200)
    buf = io.BytesIO()
    Image.fromarray(img, mode="RGB").save(buf, format="PNG")
    raw = buf.getvalue()

    emb_resp = client.post(
        "/v1/segment/embed",
        headers={"X-Vision-Token": "test-token"},
        files={"image": ("scene.png", raw, "image/png")},
    )
    assert emb_resp.status_code == 200
    sha = json.loads(emb_resp.headers["x-result"])["sha256"]

    pred_resp = client.post(
        "/v1/segment/predict",
        headers={"X-Vision-Token": "test-token"},
        data={
            "params": json.dumps(
                {
                    "sha256": sha,
                    "width": 400,
                    "height": 300,
                    "points": [{"x": 200, "y": 150, "label": 1}],
                }
            )
        },
    )
    assert pred_resp.status_code == 200
    mask = np.asarray(Image.open(io.BytesIO(pred_resp.content)).convert("L"))
    assert mask.shape == (300, 400)
    assert np.count_nonzero(mask[100:200, 150:250]) > 5000
