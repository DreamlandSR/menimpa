"""POST /v1/render/text — render lapisan teks akurat (shaping, stroke, bayangan, warp, auto-fit, T-23).

Masukan multipart: bagian `params` JSON `{text, quad, font_id, fill, stroke?, shadow?, align, uppercase,
tracking, line_height, fit: {mode, min_size, size}}`. Keluaran: PNG RGBA langsung + ringkasan JSON di
header `X-Result` (kontrak VisionClient::call untuk biner).
"""

from __future__ import annotations

import io
import json
import math
import re
from pathlib import Path
from typing import Annotated, Any, Literal

import numpy as np
from fastapi import APIRouter, File, Form, Request, UploadFile
from fastapi.concurrency import run_in_threadpool
from fastapi.responses import JSONResponse, Response
from PIL import Image, UnidentifiedImageError
from pydantic import BaseModel, Field, ValidationError, field_validator

from menimpa_vision.api.mask import Quad, _check_quad
from menimpa_vision.api.style import MAX_PIXELS, MAX_TEXT, MAX_UPLOAD_BYTES
from menimpa_vision.core.text_render import ShadowSpec, StrokeSpec, TextRenderSpec, render_text
from menimpa_vision.core.texture import estimate_texture
from menimpa_vision.runtime.limiter import BusyError, HeavyLimiter

router = APIRouter()

HEX_RE = re.compile(r"^#[0-9a-fA-F]{6}(?:[0-9a-fA-F]{2})?$")
FONT_ID_RE = re.compile(r"^[a-z0-9]+(?:-[a-z0-9]+)*$")


class StrokeParam(BaseModel):
    color: str
    width: float = Field(ge=0.0, le=50.0)

    @field_validator("color")
    @classmethod
    def _color(cls, v: str) -> str:
        if not HEX_RE.match(v):
            raise ValueError("warna tidak valid")
        return v


class ShadowParam(BaseModel):
    color: str
    dx: float = Field(ge=-200.0, le=200.0)
    dy: float = Field(ge=-200.0, le=200.0)
    blur: float = Field(ge=0.0, le=100.0)

    @field_validator("color")
    @classmethod
    def _color(cls, v: str) -> str:
        if not HEX_RE.match(v):
            raise ValueError("warna tidak valid")
        return v


class FitParam(BaseModel):
    mode: Literal["auto", "fixed"] = "auto"
    min_size: float = Field(default=12.0, ge=4.0, le=200.0)
    size: float = Field(default=32.0, ge=4.0, le=2000.0)


class TextureParam(BaseModel):
    enabled: bool = True
    strength: float = Field(default=0.8, ge=0.0, le=1.0)


class RenderTextParams(BaseModel):
    text: str = Field(max_length=MAX_TEXT)
    quad: Quad
    font_id: str
    fill: str = "#ffffff"
    stroke: StrokeParam | None = None
    shadow: ShadowParam | None = None
    align: Literal["left", "center", "right"] = "center"
    uppercase: bool = False
    tracking: float = Field(default=0.0, ge=-1.0, le=2.0)
    line_height: float = Field(default=1.1, ge=0.5, le=3.0)
    fit: FitParam = Field(default_factory=FitParam)
    texture: TextureParam = Field(default_factory=TextureParam)

    _quad = field_validator("quad")(_check_quad)

    @field_validator("font_id")
    @classmethod
    def _font_id(cls, v: str) -> str:
        if not FONT_ID_RE.match(v):
            raise ValueError("font_id tidak valid")
        return v

    @field_validator("fill")
    @classmethod
    def _fill(cls, v: str) -> str:
        if not HEX_RE.match(v):
            raise ValueError("warna isi tidak valid")
        return v


def _error(status: int, code: str, message: str) -> JSONResponse:
    return JSONResponse(status_code=status, content={"error": {"code": code, "message": message}})


def _resolve_font_path(fonts_dir: Path, font_id: str) -> Path | None:
    manifest_path = fonts_dir / "manifest.json"
    if not manifest_path.is_file():
        return None
    data = json.loads(manifest_path.read_text(encoding="utf-8"))
    for entry in data.get("fonts", []):
        if entry.get("id") == font_id:
            rel = str(entry.get("file", ""))
            candidate = (fonts_dir / rel).resolve()
            if candidate.is_file() and candidate.is_relative_to(fonts_dir.resolve()):
                return candidate
            return None
    return None


@router.post("/v1/render/text")
async def render_text_endpoint(
    request: Request,
    params: Annotated[str, Form()] = "{}",
    image: Annotated[UploadFile | None, File()] = None,
) -> Response:
    try:
        parsed = RenderTextParams.model_validate(json.loads(params or "{}"))
    except (ValueError, ValidationError):
        return _error(422, "invalid_params", "Parameter render teks tidak valid.")

    font_path = _resolve_font_path(request.app.state.settings.fonts_dir, parsed.font_id)
    if font_path is None:
        return _error(422, "invalid_params", "Font tidak ditemukan di pustaka.")

    image_bytes: bytes | None = None
    if image is not None:
        image_bytes = await image.read(MAX_UPLOAD_BYTES + 1)
        if len(image_bytes) > MAX_UPLOAD_BYTES:
            return _error(413, "file_too_large", "Berkas terlalu besar.")

    limiter: HeavyLimiter = request.app.state.heavy

    def work() -> tuple[bytes, dict[str, Any]]:
        profile = None
        bg_crop = None
        if image_bytes and parsed.texture.enabled and parsed.texture.strength > 0:
            Image.MAX_IMAGE_PIXELS = MAX_PIXELS
            with Image.open(io.BytesIO(image_bytes)) as img:
                rgb = np.asarray(img.convert("RGB"))
            h_img, w_img = rgb.shape[:2]
            x0 = max(0, min(w_img - 1, math.floor(min(p[0] for p in parsed.quad))))
            y0 = max(0, min(h_img - 1, math.floor(min(p[1] for p in parsed.quad))))
            x1 = max(x0 + 1, min(w_img, math.ceil(max(p[0] for p in parsed.quad))))
            y1 = max(y0 + 1, min(h_img, math.ceil(max(p[1] for p in parsed.quad))))
            pad = 40
            sx0, sy0 = max(0, x0 - pad), max(0, y0 - pad)
            sx1, sy1 = min(w_img, x1 + pad), min(h_img, y1 + pad)
            sample_mask = np.zeros((sy1 - sy0, sx1 - sx0), dtype=np.uint8)
            sample_mask[y0 - sy0 : y1 - sy0, x0 - sx0 : x1 - sx0] = 255
            profile = estimate_texture(rgb[sy0:sy1, sx0:sx1], mask=sample_mask, encoded_bytes=image_bytes)
            bg_crop = rgb[y0:y1, x0:x1]

        spec = TextRenderSpec(
            text=parsed.text,
            quad=parsed.quad,
            font_path=font_path,
            fill=parsed.fill,
            stroke=StrokeSpec(parsed.stroke.color, parsed.stroke.width) if parsed.stroke else None,
            shadow=(
                ShadowSpec(parsed.shadow.color, parsed.shadow.dx, parsed.shadow.dy, parsed.shadow.blur)
                if parsed.shadow
                else None
            ),
            align=parsed.align,
            uppercase=parsed.uppercase,
            tracking=parsed.tracking,
            line_height=parsed.line_height,
            fit_mode=parsed.fit.mode,
            fit_size=parsed.fit.size,
            fit_min_size=parsed.fit.min_size,
            texture_strength=parsed.texture.strength if parsed.texture.enabled else 0.0,
            texture_profile=profile,
            background_rgb=bg_crop,
        )
        with limiter.slot():
            res = render_text(spec)
        meta = {
            "x": res.x,
            "y": res.y,
            "width": res.width,
            "height": res.height,
            "font_size": res.font_size,
            "lines": res.lines,
            "overflow": res.overflow,
            "missing_glyphs": res.missing_glyphs,
            "timings": res.timings,
        }
        return res.png, meta

    try:
        png, meta = await run_in_threadpool(work)
    except (UnidentifiedImageError, Image.DecompressionBombError, OSError, ValueError):
        return _error(422, "corrupt_image", "Gambar rusak atau tidak didukung.")
    except BusyError:
        return _error(503, "busy", "Layanan sedang memproses permintaan lain.")
    return Response(
        content=png,
        media_type="image/png",
        headers={"X-Result": json.dumps(meta, separators=(",", ":"))},
    )
