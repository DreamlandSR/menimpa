"""POST /v1/mask/text — masker teks per huruf untuk area terpilih (dipanggil run `mask`/`erase` Laravel).

Masukan multipart: `image` (original.png) + `params` JSON
`{regions: [{id, polygon}], avoid: [polygon], dilate}`.
`avoid` = poligon teks lain di gambar (baris OCR/manual) yang tidak boleh dianggap latar.
Keluaran: PNG grayscale seukuran gambar (0 = biarkan, 255 = hapus) + ringkasan per area di header `X-Result`.

POST /v1/mask/union (T-17) — gabungan beberapa masker seukuran (`masks`, 1..MAX_UNION, > 0 = masker): PNG
grayscale 0/255 + `X-Result {width, height, pixels}`. Dipakai Laravel untuk memperbarui masker hapus dokumen.
"""

from __future__ import annotations

import io
import json
import math
import time
from typing import Annotated, Any

import cv2
import numpy as np
from fastapi import APIRouter, File, Form, Request, UploadFile
from fastapi.concurrency import run_in_threadpool
from fastapi.responses import JSONResponse, Response
from PIL import Image, UnidentifiedImageError
from pydantic import BaseModel, Field, ValidationError, field_validator

from menimpa_vision.core.text_mask import MAX_DILATE, MaskRequest, MaskResult, build_mask
from menimpa_vision.runtime.limiter import BusyError, HeavyLimiter

router = APIRouter()

MAX_UPLOAD_BYTES = 25 * 1024 * 1024
MAX_PIXELS = 40_000_000
MAX_REGIONS = 100
MAX_AVOID = 400
COORD_LIMIT = 1_000_000.0
MAX_UNION = 100

Quad = list[tuple[float, float]]


def _check_quad(value: Quad) -> Quad:
    if len(value) != 4:
        raise ValueError("poligon harus 4 titik")
    for x, y in value:
        if not (math.isfinite(x) and math.isfinite(y)) or abs(x) > COORD_LIMIT or abs(y) > COORD_LIMIT:
            raise ValueError("koordinat tidak valid")
    return value


class RegionParam(BaseModel):
    id: int = Field(ge=1)
    polygon: Quad

    _quad = field_validator("polygon")(_check_quad)


class MaskParams(BaseModel):
    regions: list[RegionParam] = Field(min_length=1, max_length=MAX_REGIONS)
    avoid: list[Quad] = Field(default_factory=list, max_length=MAX_AVOID)
    dilate: int = Field(default=0, ge=0, le=MAX_DILATE)

    @field_validator("avoid")
    @classmethod
    def _avoid(cls, value: list[Quad]) -> list[Quad]:
        return [_check_quad(q) for q in value]


def _error(status: int, code: str, message: str) -> JSONResponse:
    return JSONResponse(status_code=status, content={"error": {"code": code, "message": message}})


def _decode(data: bytes) -> np.ndarray:
    Image.MAX_IMAGE_PIXELS = MAX_PIXELS
    with Image.open(io.BytesIO(data)) as img:
        return np.asarray(img.convert("RGB"))


def _summary(result: MaskResult, width: int, height: int, dilate: int) -> dict[str, Any]:
    return {
        "width": width,
        "height": height,
        "dilate": dilate,
        "regions": [
            {
                "id": r.id,
                "bbox": list(r.bbox),
                "low_confidence": r.low_confidence,
                "reason": r.reason,
                "parts": r.parts,
                "background": r.background,
                "pixels": r.pixels,
            }
            for r in result.regions
        ],
    }


@router.post("/v1/mask/text")
async def mask_text(
    request: Request,
    image: Annotated[UploadFile, File()],
    params: Annotated[str, Form()] = "{}",
) -> Response:
    try:
        parsed = MaskParams.model_validate(json.loads(params or "{}"))
    except (ValueError, ValidationError):
        return _error(422, "invalid_params", "Parameter masker tidak valid.")

    data = await image.read(MAX_UPLOAD_BYTES + 1)
    if len(data) > MAX_UPLOAD_BYTES:
        return _error(413, "file_too_large", "Berkas terlalu besar.")

    limiter: HeavyLimiter = request.app.state.heavy

    def work() -> tuple[bytes, dict[str, Any]]:
        t0 = time.perf_counter()
        rgb = _decode(data)
        decode_ms = round((time.perf_counter() - t0) * 1000)
        with limiter.slot():
            result = build_mask(
                rgb,
                [MaskRequest(r.id, r.polygon) for r in parsed.regions],
                avoid=parsed.avoid,
                dilate=parsed.dilate,
            )
        t1 = time.perf_counter()
        ok, png = cv2.imencode(".png", result.mask, [cv2.IMWRITE_PNG_COMPRESSION, 6])
        if not ok:
            raise ValueError("encode")
        summary = _summary(result, rgb.shape[1], rgb.shape[0], parsed.dilate)
        summary["timings"] = {
            "decode_ms": decode_ms,
            **result.timings,
            "encode_ms": round((time.perf_counter() - t1) * 1000),
        }
        return png.tobytes(), summary

    try:
        png, summary = await run_in_threadpool(work)
    except (UnidentifiedImageError, Image.DecompressionBombError, OSError, ValueError):
        return _error(422, "corrupt_image", "Gambar rusak atau tidak didukung.")
    except BusyError:
        return _error(503, "busy", "Layanan sedang memproses permintaan lain.")

    return Response(content=png, media_type="image/png", headers={"X-Result": json.dumps(summary)})


@router.post("/v1/mask/union")
async def mask_union(masks: Annotated[list[UploadFile], File()]) -> Response:
    if not 1 <= len(masks) <= MAX_UNION:
        return _error(422, "invalid_params", "Jumlah masker tidak valid.")
    blobs = [await f.read(MAX_UPLOAD_BYTES + 1) for f in masks]
    if any(len(b) > MAX_UPLOAD_BYTES for b in blobs):
        return _error(413, "file_too_large", "Berkas terlalu besar.")

    def work() -> tuple[bytes, dict[str, Any]]:
        Image.MAX_IMAGE_PIXELS = MAX_PIXELS
        out: np.ndarray | None = None
        for blob in blobs:
            with Image.open(io.BytesIO(blob)) as img:
                m = np.asarray(img.convert("L")) > 0
            if out is None:
                out = m
            elif m.shape != out.shape:
                raise _ShapeError
            else:
                out |= m
        if out is None:
            raise ValueError("empty")
        ok, png = cv2.imencode(".png", out.astype(np.uint8) * 255, [cv2.IMWRITE_PNG_COMPRESSION, 6])
        if not ok:
            raise ValueError("encode")
        return png.tobytes(), {
            "width": int(out.shape[1]),
            "height": int(out.shape[0]),
            "pixels": int(out.sum()),
        }

    try:
        png, summary = await run_in_threadpool(work)
    except _ShapeError:
        return _error(422, "invalid_params", "Ukuran masker berbeda.")
    except (UnidentifiedImageError, Image.DecompressionBombError, OSError, ValueError):
        return _error(422, "corrupt_image", "Masker rusak atau tidak didukung.")
    return Response(content=png, media_type="image/png", headers={"X-Result": json.dumps(summary)})


class _ShapeError(Exception):
    pass
