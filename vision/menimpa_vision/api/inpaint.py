"""POST /v1/inpaint — isi area bermasker (dipanggil run `erase` dan `refine` Laravel).

Masukan multipart: `image` (original.png), `mask` (PNG grayscale seukuran gambar, > 0 = isi) dan `params` JSON
`{method: lama|cv_telea|cv_ns|flat, color?: "#rrggbb", feather?: 0..4, strategy?: square|resize|tiles}`.
Keluaran JSON: `{width, height, method, strategy, patches: [{x, y, width, height, pixels, png}], timings}`
dengan `png` = PNG RGBA base64 (alfa 0 di luar masker yang sudah di-feather).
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
    Strategy,
    inpaint,
)
from menimpa_vision.runtime.limiter import BusyError, HeavyLimiter
from menimpa_vision.runtime.onnx import ModelUnavailableError

router = APIRouter()

MAX_UPLOAD_BYTES = 25 * 1024 * 1024
MAX_PIXELS = 40_000_000
MAX_PATCHES = 200


class InpaintParams(BaseModel):
    method: Method
    color: str | None = Field(default=None, pattern=r"^#[0-9a-fA-F]{6}$")
    feather: int = Field(default=2, ge=0, le=MAX_FEATHER)
    strategy: Strategy = DEFAULT_STRATEGY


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
) -> JSONResponse:
    try:
        parsed = InpaintParams.model_validate(json.loads(params or "{}"))
    except (ValueError, ValidationError):
        return _error(422, "invalid_params", "Parameter inpainting tidak valid.")

    image_data = await image.read(MAX_UPLOAD_BYTES + 1)
    mask_data = await mask.read(MAX_UPLOAD_BYTES + 1)
    if len(image_data) > MAX_UPLOAD_BYTES or len(mask_data) > MAX_UPLOAD_BYTES:
        return _error(413, "file_too_large", "Berkas terlalu besar.")

    limiter: HeavyLimiter = request.app.state.heavy

    def work() -> dict[str, Any]:
        t0 = time.perf_counter()
        rgb = _decode(image_data, "RGB")
        m = _decode(mask_data, "L")
        if m.shape != rgb.shape[:2]:
            raise MaskMismatchError
        decode_ms = round((time.perf_counter() - t0) * 1000)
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
            )
        if len(result.patches) > MAX_PATCHES:
            raise MaskMismatchError
        t1 = time.perf_counter()
        patches = serialize(result)
        return {
            "width": int(rgb.shape[1]),
            "height": int(rgb.shape[0]),
            "method": parsed.method,
            "strategy": parsed.strategy if parsed.method == "lama" else None,
            "patches": patches,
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
