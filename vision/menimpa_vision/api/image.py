"""POST /v1/image/normalize — dipanggil Laravel saat proyek dibuat."""

from __future__ import annotations

import json
from typing import Annotated

from fastapi import APIRouter, File, Form, UploadFile
from fastapi.concurrency import run_in_threadpool
from fastapi.responses import JSONResponse, Response
from pydantic import BaseModel, Field, ValidationError

from menimpa_vision.core.imageio import ImageRejectedError, Limits, normalize

router = APIRouter()

# Batas baca berkas di layanan (Laravel sudah membatasi 10 MB; ini pagar kedua).
MAX_UPLOAD_BYTES = 25 * 1024 * 1024


class NormalizeParams(BaseModel):
    max_side: int = Field(default=4096, ge=64, le=8192)
    max_pixels: int = Field(default=16_000_000, ge=4096, le=40_000_000)


def _error(status: int, code: str, message: str) -> JSONResponse:
    return JSONResponse(status_code=status, content={"error": {"code": code, "message": message}})


@router.post("/v1/image/normalize")
async def normalize_image(
    image: Annotated[UploadFile, File()],
    params: Annotated[str, Form()] = "{}",
) -> Response:
    try:
        parsed = NormalizeParams.model_validate(json.loads(params or "{}"))
    except (ValueError, ValidationError):
        return _error(422, "invalid_params", "Parameter normalisasi tidak valid.")

    data = await image.read(MAX_UPLOAD_BYTES + 1)
    if len(data) > MAX_UPLOAD_BYTES:
        return _error(413, "file_too_large", "Berkas terlalu besar.")

    try:
        result = await run_in_threadpool(
            normalize, data, Limits(max_side=parsed.max_side, max_pixels=parsed.max_pixels)
        )
    except ImageRejectedError as e:
        return _error(422, e.code, e.message)

    meta = {
        "width": result.width,
        "height": result.height,
        "source_format": result.source_format,
        "has_alpha": result.has_alpha,
        "exif_orientation": result.exif_orientation,
        "removed_exif": result.removed_exif,
        "removed_gps": result.removed_gps,
        "converted_icc": result.converted_icc,
        "duration_ms": result.duration_ms,
    }
    return Response(content=result.png, media_type="image/png", headers={"X-Result": json.dumps(meta)})
