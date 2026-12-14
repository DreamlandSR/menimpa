"""POST /v1/fonts/index & /v1/fonts/match — indeks fitur & pencocokan font top-5 (T-21).

`/v1/fonts/index`: bangun/segarkan indeks fitur untuk semua font di `settings.fonts_dir` dan simpan di
`app.state.font_index`. Dipanggil `menimpa:fonts-sync` bila layanan vision menyala.

`/v1/fonts/match`: masukan multipart `image` + `params` JSON `{groups: [{id, lines: [{id, polygon, text?}]}],
avoid?, font_ids?, top_k?, prefilter?}`. Keluaran `{width, height, groups: [{id, candidates: [{id, score}],
low_confidence, reason}], timings}`.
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
from menimpa_vision.api.style import MAX_GROUPS, MAX_LINES, MAX_PIXELS, MAX_TEXT, MAX_UPLOAD_BYTES
from menimpa_vision.core.font_match import (
    DEFAULT_PREFILTER,
    DEFAULT_TOP_K,
    FontIndex,
    MatchGroup,
    MatchLine,
    build_font_index,
    match_fonts,
)
from menimpa_vision.runtime.limiter import BusyError, HeavyLimiter

router = APIRouter()


class MatchLineParam(BaseModel):
    id: int = Field(ge=1)
    polygon: Quad
    text: str | None = Field(default=None, max_length=MAX_TEXT)

    _quad = field_validator("polygon")(_check_quad)


class MatchGroupParam(BaseModel):
    id: int = Field(ge=1)
    lines: list[MatchLineParam] = Field(min_length=1, max_length=MAX_LINES)


class FontMatchParams(BaseModel):
    groups: list[MatchGroupParam] = Field(min_length=1, max_length=MAX_GROUPS)
    avoid: list[Quad] = Field(default_factory=list, max_length=MAX_AVOID)
    font_ids: list[str] | None = Field(default=None, max_length=1000)
    top_k: int = Field(default=DEFAULT_TOP_K, ge=1, le=10)
    prefilter: int = Field(default=DEFAULT_PREFILTER, ge=5, le=200)

    @field_validator("avoid")
    @classmethod
    def _avoid(cls, value: list[Quad]) -> list[Quad]:
        return [_check_quad(q) for q in value]

    @field_validator("groups")
    @classmethod
    def _total(cls, value: list[MatchGroupParam]) -> list[MatchGroupParam]:
        if sum(len(g.lines) for g in value) > MAX_LINES:
            raise ValueError("terlalu banyak baris")
        return value


def _error(status: int, code: str, message: str) -> JSONResponse:
    return JSONResponse(status_code=status, content={"error": {"code": code, "message": message}})


def _decode(data: bytes) -> np.ndarray:
    Image.MAX_IMAGE_PIXELS = MAX_PIXELS
    with Image.open(io.BytesIO(data)) as img:
        return np.asarray(img.convert("RGB"))


def _ensure_index(request: Request, force: bool = False) -> FontIndex:
    current: FontIndex | None = getattr(request.app.state, "font_index", None)
    if current is None or force:
        current = build_font_index(request.app.state.settings.fonts_dir)
        request.app.state.font_index = current
    return current


@router.post("/v1/fonts/index")
async def fonts_index(
    request: Request,
    params: Annotated[str, Form()] = "{}",
) -> JSONResponse:
    try:
        parsed = json.loads(params or "{}")
        if not isinstance(parsed, dict):
            raise ValueError("params harus objek")
    except ValueError:
        return _error(422, "invalid_params", "Parameter indeks font tidak valid.")

    def work() -> dict[str, Any]:
        index = _ensure_index(request, force=True)
        return {
            "count": len(index.fonts),
            "timings": {"index_ms": index.built_ms},
        }

    try:
        body = await run_in_threadpool(work)
    except OSError:
        return _error(500, "font_index_error", "Gagal membaca pustaka font.")
    return JSONResponse(body)


@router.post("/v1/fonts/match")
async def fonts_match(
    request: Request,
    image: Annotated[UploadFile, File()],
    params: Annotated[str, Form()] = "{}",
) -> JSONResponse:
    try:
        parsed = FontMatchParams.model_validate(json.loads(params or "{}"))
    except (ValueError, ValidationError):
        return _error(422, "invalid_params", "Parameter pencocokan font tidak valid.")

    data = await image.read(MAX_UPLOAD_BYTES + 1)
    if len(data) > MAX_UPLOAD_BYTES:
        return _error(413, "file_too_large", "Berkas terlalu besar.")

    limiter: HeavyLimiter = request.app.state.heavy
    groups = [
        MatchGroup(g.id, [MatchLine(ln.id, ln.polygon, ln.text) for ln in g.lines]) for g in parsed.groups
    ]

    def work() -> dict[str, Any]:
        t0 = time.perf_counter()
        rgb = _decode(data)
        decode_ms = round((time.perf_counter() - t0) * 1000)
        index = _ensure_index(request, force=False)
        with limiter.slot():
            result = match_fonts(
                rgb,
                groups,
                index,
                avoid=parsed.avoid,
                font_ids=parsed.font_ids,
                top_k=parsed.top_k,
                prefilter_k=parsed.prefilter,
            )
        return {
            "width": int(rgb.shape[1]),
            "height": int(rgb.shape[0]),
            "groups": [asdict(g) for g in result.groups],
            "timings": {"decode_ms": decode_ms, **result.timings},
        }

    try:
        body = await run_in_threadpool(work)
    except (UnidentifiedImageError, Image.DecompressionBombError, OSError, ValueError):
        return _error(422, "corrupt_image", "Gambar rusak atau tidak didukung.")
    except BusyError:
        return _error(503, "busy", "Layanan sedang memproses permintaan lain.")
    return JSONResponse(body)

