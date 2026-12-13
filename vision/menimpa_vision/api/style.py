"""POST /v1/style/estimate — estimasi gaya teks per lapisan (dipanggil run `style` Laravel, T-20).

Masukan multipart: `image` (original.png) + `params` JSON
`{groups: [{id, lines: [{id, polygon, text?}]}], avoid: [polygon]}`.
Satu kelompok = satu lapisan teks (baris tunggal, atau blok beberapa baris); `avoid` = poligon teks lain
di gambar (sama dengan /v1/mask/text). Keluaran JSON: `{width, height, groups: [...], timings}`, satu objek
per kelompok dengan urutan masukan (lihat core/style_estimate.py untuk arti tiap atribut).
"""

from __future__ import annotations

import io
import json
import time
from dataclasses import asdict
from typing import Annotated, Any

import numpy as np
from fastapi import APIRouter, File, Form, Request, UploadFile
from fastapi.concurrency import run_in_threadpool
from fastapi.responses import JSONResponse
from PIL import Image, UnidentifiedImageError
from pydantic import BaseModel, Field, ValidationError, field_validator

from menimpa_vision.api.mask import MAX_AVOID, Quad, _check_quad
from menimpa_vision.core.style_estimate import StyleGroup, StyleLine, StyleResult, estimate_styles
from menimpa_vision.runtime.limiter import BusyError, HeavyLimiter

router = APIRouter()

MAX_UPLOAD_BYTES = 25 * 1024 * 1024
MAX_PIXELS = 40_000_000
MAX_GROUPS = 50
MAX_LINES = 100  # total baris semua kelompok
MAX_TEXT = 500


class LineParam(BaseModel):
    id: int = Field(ge=1)
    polygon: Quad
    text: str | None = Field(default=None, max_length=MAX_TEXT)

    _quad = field_validator("polygon")(_check_quad)


class GroupParam(BaseModel):
    id: int = Field(ge=1)
    lines: list[LineParam] = Field(min_length=1, max_length=MAX_LINES)


class StyleParams(BaseModel):
    groups: list[GroupParam] = Field(min_length=1, max_length=MAX_GROUPS)
    avoid: list[Quad] = Field(default_factory=list, max_length=MAX_AVOID)

    @field_validator("avoid")
    @classmethod
    def _avoid(cls, value: list[Quad]) -> list[Quad]:
        return [_check_quad(q) for q in value]

    @field_validator("groups")
    @classmethod
    def _total(cls, value: list[GroupParam]) -> list[GroupParam]:
        if sum(len(g.lines) for g in value) > MAX_LINES:
            raise ValueError("terlalu banyak baris")
        return value


def _error(status: int, code: str, message: str) -> JSONResponse:
    return JSONResponse(status_code=status, content={"error": {"code": code, "message": message}})


def _decode(data: bytes) -> np.ndarray:
    Image.MAX_IMAGE_PIXELS = MAX_PIXELS
    with Image.open(io.BytesIO(data)) as img:
        return np.asarray(img.convert("RGB"))


def _serialize(result: StyleResult) -> list[dict[str, Any]]:
    return [asdict(g) for g in result.groups]


@router.post("/v1/style/estimate")
async def style_estimate(
    request: Request,
    image: Annotated[UploadFile, File()],
    params: Annotated[str, Form()] = "{}",
) -> JSONResponse:
    try:
        parsed = StyleParams.model_validate(json.loads(params or "{}"))
    except (ValueError, ValidationError):
        return _error(422, "invalid_params", "Parameter estimasi gaya tidak valid.")

    data = await image.read(MAX_UPLOAD_BYTES + 1)
    if len(data) > MAX_UPLOAD_BYTES:
        return _error(413, "file_too_large", "Berkas terlalu besar.")

    limiter: HeavyLimiter = request.app.state.heavy
    groups = [
        StyleGroup(g.id, [StyleLine(ln.id, ln.polygon, ln.text) for ln in g.lines]) for g in parsed.groups
    ]

    def work() -> dict[str, Any]:
        t0 = time.perf_counter()
        rgb = _decode(data)
        decode_ms = round((time.perf_counter() - t0) * 1000)
        with limiter.slot():
            result = estimate_styles(rgb, groups, avoid=parsed.avoid)
        return {
            "width": int(rgb.shape[1]),
            "height": int(rgb.shape[0]),
            "groups": _serialize(result),
            "timings": {"decode_ms": decode_ms, **result.timings},
        }

    try:
        body = await run_in_threadpool(work)
    except (UnidentifiedImageError, Image.DecompressionBombError, OSError, ValueError):
        return _error(422, "corrupt_image", "Gambar rusak atau tidak didukung.")
    except BusyError:
        return _error(503, "busy", "Layanan sedang memproses permintaan lain.")
    return JSONResponse(body)
