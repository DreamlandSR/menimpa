"""Segmentasi objek interaktif dengan MobileSAM ONNX (ARSITEKTUR §4.3, T-27)."""

from __future__ import annotations

import io
import threading
import time
from collections import OrderedDict
from dataclasses import dataclass
from typing import Any

import numpy as np

EMBEDDING_SHAPE = (1, 256, 64, 64)
SAM_INPUT_SIZE = 1024


@dataclass(frozen=True)
class EmbedResult:
    npy: bytes
    width: int
    height: int
    cached: bool
    embed_ms: float


@dataclass(frozen=True)
class PredictResult:
    mask: np.ndarray  # uint8 (H, W), 0 atau 255
    iou: float
    area_px: int
    predict_ms: float


class EmbeddingCache:
    """Cache LRU berkapasitas tetap (maks. 2 gambar) untuk embedding SAM di memori."""

    def __init__(self, max_items: int = 2) -> None:
        self._max = max(1, max_items)
        self._lock = threading.Lock()
        self._items: OrderedDict[str, np.ndarray] = OrderedDict()

    def get(self, key: str) -> np.ndarray | None:
        with self._lock:
            val = self._items.get(key)
            if val is not None:
                self._items.move_to_end(key)
            return val

    def put(self, key: str, embedding: np.ndarray) -> None:
        with self._lock:
            self._items[key] = embedding
            self._items.move_to_end(key)
            while len(self._items) > self._max:
                self._items.popitem(last=False)

    def clear(self) -> None:
        with self._lock:
            self._items.clear()

    def __len__(self) -> int:
        with self._lock:
            return len(self._items)


def encode_npy(embedding: np.ndarray) -> bytes:
    buf = io.BytesIO()
    np.save(buf, np.asarray(embedding, dtype=np.float32), allow_pickle=False)
    return buf.getvalue()


def decode_npy(raw: bytes) -> np.ndarray:
    arr = np.load(io.BytesIO(raw), allow_pickle=False)
    if not isinstance(arr, np.ndarray) or arr.shape != EMBEDDING_SHAPE:
        raise ValueError("Bentuk embedding SAM tidak valid.")
    return np.asarray(arr, dtype=np.float32)


class SamEngine:
    """Pembungkus encoder + decoder MobileSAM ONNX dengan cache LRU."""

    def __init__(self, encoder: Any, decoder: Any, *, cache_size: int = 2) -> None:
        self.encoder = encoder
        self.decoder = decoder
        self.cache = EmbeddingCache(cache_size)

    def embed(self, rgb: np.ndarray, key: str) -> EmbedResult:
        t0 = time.perf_counter()
        h, w = rgb.shape[:2]
        cached = self.cache.get(key)
        if cached is not None:
            return EmbedResult(
                npy=encode_npy(cached),
                width=w,
                height=h,
                cached=True,
                embed_ms=round((time.perf_counter() - t0) * 1000, 1),
            )

        inp = np.asarray(rgb, dtype=np.float32)
        out = self.encoder.run(None, {"input_image": inp})[0]
        emb = np.asarray(out, dtype=np.float32)
        self.cache.put(key, emb)
        return EmbedResult(
            npy=encode_npy(emb),
            width=w,
            height=h,
            cached=False,
            embed_ms=round((time.perf_counter() - t0) * 1000, 1),
        )

    def predict(
        self,
        embedding: np.ndarray,
        width: int,
        height: int,
        *,
        points: list[tuple[float, float, int]],
        box: tuple[float, float, float, float] | None = None,
    ) -> PredictResult:
        t0 = time.perf_counter()
        scale = SAM_INPUT_SIZE / float(max(width, height))

        coords: list[list[float]] = []
        labels: list[float] = []
        for x, y, lbl in points:
            coords.append([float(x) * scale, float(y) * scale])
            labels.append(float(lbl))

        if box is not None:
            x1, y1, x2, y2 = box
            coords.append([float(min(x1, x2)) * scale, float(min(y1, y2)) * scale])
            labels.append(2.0)
            coords.append([float(max(x1, x2)) * scale, float(max(y1, y2)) * scale])
            labels.append(3.0)
        else:
            # SAM membutuhkan titik padding bila tidak ada kotak pembatas.
            coords.append([0.0, 0.0])
            labels.append(-1.0)

        point_coords = np.asarray([coords], dtype=np.float32)
        point_labels = np.asarray([labels], dtype=np.float32)
        mask_input = np.zeros((1, 1, 256, 256), dtype=np.float32)
        has_mask = np.zeros((1,), dtype=np.float32)
        orig_im_size = np.asarray([height, width], dtype=np.float32)

        masks, iou_preds, _ = self.decoder.run(
            None,
            {
                "image_embeddings": np.asarray(embedding, dtype=np.float32),
                "point_coords": point_coords,
                "point_labels": point_labels,
                "mask_input": mask_input,
                "has_mask_input": has_mask,
                "orig_im_size": orig_im_size,
            },
        )
        iou_row = np.asarray(iou_preds[0], dtype=np.float32)
        best = int(np.argmax(iou_row))
        mask = (np.asarray(masks[0, best]) > 0.0).astype(np.uint8) * 255
        return PredictResult(
            mask=mask,
            iou=round(float(iou_row[best]), 4),
            area_px=int(np.count_nonzero(mask)),
            predict_ms=round((time.perf_counter() - t0) * 1000, 1),
        )
