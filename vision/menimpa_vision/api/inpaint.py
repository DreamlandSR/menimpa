"""POST /v1/inpaint — isi area bermasker (dipanggil run `erase` dan `refine` Laravel).

Masukan multipart: `image` (original.png), `mask` (PNG grayscale seukuran gambar, > 0 = isi) dan `params` JSON
`{method: lama|cv_telea|cv_ns|flat, color?: "#rrggbb", feather?: 0..4, strategy?: square|resize|tiles}`.
Keluaran JSON: `{width, height, method, strategy, patches: [{x, y, width, height, pixels, png}], timings}`
dengan `png` = PNG RGBA base64 (alfa 0 di luar masker yang sudah di-feather).

Hapus ulang (T-17): bagian `previous` (boleh berulang, 1..MAX_PREVIOUS PNG seukuran gambar) = masker yang
sudah diterapkan; gabungannya dibandingkan dengan `mask`. Hanya kelompok di dekat piksel yang berubah yang
diisi, dan jawaban mendapat `restores: [{x, y, width, height, pixels, png}]` (PNG grayscale, 255 = tampilkan
gambar asli) serta `changed: {added, removed}` (jumlah piksel).
"""

from __future__ import annotations

import base64
import io
import json
import time
from typing import Annotated, Any

import cv2
import numpy as np
from fastapi import APIRouter, File, Form, Request, UploadFile
from fastapi.concurrency import run_in_threadpool
from fastapi.responses import JSONResponse
from PIL import Image, UnidentifiedImageError
from pydantic import BaseModel, Field, ValidationError

from menimpa_vision.core.inpaint import (
    DEFAULT_STRATEGY,
    MAX_FEATHER,
    InpaintResult,
    LamaEngine,
    Method,
    RestoreMask,
    Strategy,
    changes,
    inpaint,
    restore_masks,
)
from menimpa_vision.core.texture import apply_texture, estimate_texture
from menimpa_vision.runtime.limiter import BusyError, HeavyLimiter
from menimpa_vision.runtime.onnx import ModelUnavailableError

router = APIRouter()

MAX_UPLOAD_BYTES = 25 * 1024 * 1024
MAX_PIXELS = 40_000_000
MAX_PATCHES = 200
MAX_PREVIOUS = 100


class InpaintParams(BaseModel):
    method: Method
    color: str | None = Field(default=None, pattern=r"^#[0-9a-fA-F]{6}$")
    feather: int = Field(default=2, ge=0, le=MAX_FEATHER)
    strategy: Strategy = DEFAULT_STRATEGY
    texture_enabled: bool = True
    texture_strength: float = Field(default=0.8, ge=0.0, le=1.0)


class MaskMismatchError(ValueError):
    pass


def _error(status: int, code: str, message: str) -> JSONResponse:
    return JSONResponse(status_code=status, content={"error": {"code": code, "message": message}})


def _decode(data: bytes, mode: str) -> np.ndarray:
    Image.MAX_IMAGE_PIXELS = MAX_PIXELS
    with Image.open(io.BytesIO(data)) as img:
        return np.asarray(img.convert(mode))


def _png_b64(rgba: np.ndarray) -> str:
    ok, buf = cv2.imencode(".png", cv2.cvtColor(rgba, cv2.COLOR_RGBA2BGRA), [cv2.IMWRITE_PNG_COMPRESSION, 6])
    if not ok:
        raise ValueError("encode")
    return base64.b64encode(buf.tobytes()).decode("ascii")


def _png_gray_b64(mask: np.ndarray) -> str:
    ok, buf = cv2.imencode(".png", mask, [cv2.IMWRITE_PNG_COMPRESSION, 6])
    if not ok:
        raise ValueError("encode")
    return base64.b64encode(buf.tobytes()).decode("ascii")


def serialize_restores(restores: list[RestoreMask]) -> list[dict[str, Any]]:
    return [
        {
            "x": r.x,
            "y": r.y,
            "width": int(r.mask.shape[1]),
            "height": int(r.mask.shape[0]),
            "pixels": r.pixels,
            "png": _png_gray_b64(r.mask),
        }
        for r in restores
    ]


def union(masks: list[np.ndarray]) -> np.ndarray:
    out = np.zeros_like(masks[0])
    for m in masks:
        if m.shape != out.shape:
            raise MaskMismatchError
        np.maximum(out, np.where(m > 0, 255, 0).astype(np.uint8), out=out)
    return out


def serialize(result: InpaintResult) -> list[dict[str, Any]]:
    return [
        {
            "x": p.x,
            "y": p.y,
            "width": int(p.rgba.shape[1]),
            "height": int(p.rgba.shape[0]),
            "pixels": p.pixels,
            "png": _png_b64(p.rgba),
        }
        for p in result.patches
    ]


@router.post("/v1/inpaint")
async def inpaint_endpoint(
    request: Request,
    image: Annotated[UploadFile, File()],
    mask: Annotated[UploadFile, File()],
    params: Annotated[str, Form()] = "{}",
    previous: Annotated[list[UploadFile] | None, File()] = None,
) -> JSONResponse:
    try:
        parsed = InpaintParams.model_validate(json.loads(params or "{}"))
    except (ValueError, ValidationError):
        return _error(422, "invalid_params", "Parameter inpainting tidak valid.")

    if previous is not None and len(previous) > MAX_PREVIOUS:
        return _error(422, "invalid_params", "Terlalu banyak masker sebelumnya.")
    image_data = await image.read(MAX_UPLOAD_BYTES + 1)
    mask_data = await mask.read(MAX_UPLOAD_BYTES + 1)
    previous_data = [await f.read(MAX_UPLOAD_BYTES + 1) for f in previous or []]
    if any(len(d) > MAX_UPLOAD_BYTES for d in [image_data, mask_data, *previous_data]):
        return _error(413, "file_too_large", "Berkas terlalu besar.")

    limiter: HeavyLimiter = request.app.state.heavy

    def work() -> dict[str, Any]:
        t0 = time.perf_counter()
        rgb = _decode(image_data, "RGB")
        m = _decode(mask_data, "L")
        if m.shape != rgb.shape[:2]:
            raise MaskMismatchError
        prev = union([_decode(d, "L") for d in previous_data]) if previous_data else None
        if prev is not None and prev.shape != m.shape:
            raise MaskMismatchError
        decode_ms = round((time.perf_counter() - t0) * 1000)
        extra: dict[str, Any] = {}
        only = None
        if prev is not None:
            added, removed = changes(m, prev)
            only = added | removed
            extra["changed"] = {"added": int(added.sum()), "removed": int(removed.sum())}
        with limiter.slot():
            runner = None
            if parsed.method == "lama":
                engine: LamaEngine = request.app.state.models.get("lama")
                runner = engine.run
            result = inpaint(
                rgb,
                m,
                parsed.method,
                color=parsed.color,
                feather=parsed.feather,
                lama=runner,
                strategy=parsed.strategy,
                only=only,
            )
        if (
            parsed.method != "flat"
            and parsed.texture_enabled
            and parsed.texture_strength > 0
            and result.patches
        ):
            profile = estimate_texture(rgb, mask=m, encoded_bytes=image_data)
            for patch in result.patches:
                ph, pw = patch.rgba.shape[:2]
                bg = rgb[patch.y : patch.y + ph, patch.x : patch.x + pw]
                patch.rgba = apply_texture(patch.rgba, bg, profile, parsed.texture_strength)
        restores = restore_masks(m, prev, parsed.feather) if prev is not None else []
        if len(result.patches) > MAX_PATCHES or len(restores) > MAX_PATCHES:
            raise MaskMismatchError
        t1 = time.perf_counter()
        patches = serialize(result)
        if prev is not None:
            extra["restores"] = serialize_restores(restores)
        return {
            "width": int(rgb.shape[1]),
            "height": int(rgb.shape[0]),
            "method": parsed.method,
            "strategy": parsed.strategy if parsed.method == "lama" else None,
            "patches": patches,
            **extra,
            "timings": {
                "decode_ms": decode_ms,
                **result.timings,
                "encode_ms": round((time.perf_counter() - t1) * 1000),
                "lama_runs": result.lama_runs,
            },
        }

    try:
        body = await run_in_threadpool(work)
    except MaskMismatchError:
        return _error(422, "invalid_params", "Masker tidak sesuai dengan gambar.")
    except (UnidentifiedImageError, Image.DecompressionBombError, OSError, ValueError):
        return _error(422, "corrupt_image", "Gambar rusak atau tidak didukung.")
    except BusyError:
        return _error(503, "busy", "Layanan sedang memproses permintaan lain.")
    except ModelUnavailableError:
        return _error(422, "model_missing", "Model LaMa belum diunduh.")
    return JSONResponse(body)
