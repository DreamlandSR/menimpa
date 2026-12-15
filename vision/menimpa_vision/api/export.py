"""POST /v1/export — render seluruh lapisan dari parameter, bakar label, sematkan metadata (T-25)."""

from __future__ import annotations

import io
import json
import math
import time
from typing import Annotated, Any, Literal

import numpy as np
from fastapi import APIRouter, File, Form, Request, UploadFile
from fastapi.concurrency import run_in_threadpool
from fastapi.responses import JSONResponse, Response
from PIL import Image, UnidentifiedImageError
from pydantic import BaseModel, Field, ValidationError

from menimpa_vision.api.render import RenderTextParams, _resolve_font_path
from menimpa_vision.api.style import MAX_PIXELS, MAX_UPLOAD_BYTES
from menimpa_vision.core.label import LabelSpec, burn_label
from menimpa_vision.core.metadata import encode_jpeg_with_metadata, encode_png_with_metadata
from menimpa_vision.core.text_render import ShadowSpec, StrokeSpec, TextRenderSpec, render_text
from menimpa_vision.core.texture import estimate_texture
from menimpa_vision.runtime.limiter import BusyError, HeavyLimiter

router = APIRouter()


class PatchParam(BaseModel):
    x: int = Field(ge=-16384, le=16384)
    y: int = Field(ge=-16384, le=16384)
    source: Literal["lama", "cv", "flat", "ai", "restore"] = "lama"


class LabelParam(BaseModel):
    enabled: bool = True
    x: float = Field(default=0.98, ge=0.0, le=1.0)
    y: float = Field(default=0.98, ge=0.0, le=1.0)
    anchor: Literal["tl", "tr", "bl", "br"] = "br"
    size: float = Field(default=0.02, ge=0.005, le=0.5)
    opacity: float = Field(default=0.7, ge=0.3, le=1.0)
    text_key: Literal["editan_parodi", "parodi", "edited"] = "editan_parodi"


class ExportParams(BaseModel):
    format: Literal["png", "jpg"] = "png"
    quality: int = Field(default=90, ge=60, le=100)
    scale: float = Field(default=1.0, ge=0.1, le=1.0)
    app_version: str = Field(default="0.1.0", min_length=1, max_length=40)
    patches: list[PatchParam] = Field(default_factory=list, max_length=500)
    text_layers: list[RenderTextParams] = Field(default_factory=list, max_length=50)
    label: LabelParam = Field(default_factory=LabelParam)


def _error(status: int, code: str, message: str) -> JSONResponse:
    return JSONResponse(status_code=status, content={"error": {"code": code, "message": message}})


def _paste_rgba(canvas: Image.Image, layer: Image.Image, x: int, y: int) -> None:
    """Komposit `layer` (RGBA) ke `canvas` (RGBA) pada koordinat (x, y) dengan kliping batas."""
    cw, ch = canvas.size
    lw, lh = layer.size
    x0 = max(0, x)
    y0 = max(0, y)
    x1 = min(cw, x + lw)
    y1 = min(ch, y + lh)
    if x1 <= x0 or y1 <= y0:
        return
    src_box = (x0 - x, y0 - y, x1 - x, y1 - y)
    dst_box = (x0, y0, x1, y1)
    patch_crop = layer.convert("RGBA").crop(src_box)
    base_crop = canvas.crop(dst_box)
    canvas.paste(Image.alpha_composite(base_crop, patch_crop), (x0, y0))


def _apply_restore(
    canvas: Image.Image,
    original: Image.Image,
    mask_img: Image.Image,
    x: int,
    y: int,
) -> None:
    """Pulihkan piksel dari `original` di bawah masker `mask_img` pada posisi (x, y)."""
    cw, ch = canvas.size
    mw, mh = mask_img.size
    x0 = max(0, x)
    y0 = max(0, y)
    x1 = min(cw, x + mw)
    y1 = min(ch, y + mh)
    if x1 <= x0 or y1 <= y0:
        return
    src_box = (x0 - x, y0 - y, x1 - x, y1 - y)
    dst_box = (x0, y0, x1, y1)
    mask_l = mask_img.convert("L").crop(src_box)
    orig_crop = original.crop(dst_box)
    base_crop = canvas.crop(dst_box)
    restored = Image.composite(orig_crop, base_crop, mask_l)
    canvas.paste(restored, (x0, y0))


@router.post("/v1/export")
async def export_endpoint(
    request: Request,
    original: Annotated[UploadFile, File()],
    params: Annotated[str, Form()] = "{}",
    patches: Annotated[list[UploadFile] | None, File()] = None,
) -> Response:
    try:
        parsed = ExportParams.model_validate(json.loads(params or "{}"))
    except (ValueError, ValidationError):
        return _error(422, "invalid_params", "Parameter ekspor tidak valid.")

    patch_files = patches or []
    if len(patch_files) != len(parsed.patches):
        return _error(422, "invalid_params", "Jumlah berkas patch tidak sesuai parameter.")

    orig_bytes = await original.read(MAX_UPLOAD_BYTES + 1)
    if len(orig_bytes) > MAX_UPLOAD_BYTES:
        return _error(413, "file_too_large", "Berkas gambar asli terlalu besar.")

    patch_bytes_list: list[bytes] = []
    for pf in patch_files:
        pb = await pf.read(MAX_UPLOAD_BYTES + 1)
        if len(pb) > MAX_UPLOAD_BYTES:
            return _error(413, "file_too_large", "Berkas patch terlalu besar.")
        patch_bytes_list.append(pb)

    fonts_dir = request.app.state.settings.fonts_dir
    font_paths: list[Any] = []
    for layer in parsed.text_layers:
        fp = _resolve_font_path(fonts_dir, layer.font_id)
        if fp is None:
            return _error(422, "invalid_params", "Font tidak ditemukan di pustaka.")
        font_paths.append(fp)

    limiter: HeavyLimiter = request.app.state.heavy

    def work() -> tuple[bytes, str, dict[str, Any]]:
        t0 = time.perf_counter()
        Image.MAX_IMAGE_PIXELS = MAX_PIXELS
        with Image.open(io.BytesIO(orig_bytes)) as img:
            if img.width * img.height > MAX_PIXELS:
                raise ValueError("image_too_large")
            orig_rgba = img.convert("RGBA")
            orig_rgb = np.asarray(img.convert("RGB"))

        canvas = orig_rgba.copy()

        for p_meta, p_bytes in zip(parsed.patches, patch_bytes_list, strict=True):
            with Image.open(io.BytesIO(p_bytes)) as p_img:
                if p_meta.source == "restore":
                    _apply_restore(canvas, orig_rgba, p_img, p_meta.x, p_meta.y)
                else:
                    _paste_rgba(canvas, p_img, p_meta.x, p_meta.y)

        h_img, w_img = orig_rgb.shape[:2]
        with limiter.slot():
            for layer, font_path in zip(parsed.text_layers, font_paths, strict=True):
                profile = None
                bg_crop = None
                if layer.texture.enabled and layer.texture.strength > 0:
                    x0 = max(0, min(w_img - 1, math.floor(min(pt[0] for pt in layer.quad))))
                    y0 = max(0, min(h_img - 1, math.floor(min(pt[1] for pt in layer.quad))))
                    x1 = max(x0 + 1, min(w_img, math.ceil(max(pt[0] for pt in layer.quad))))
                    y1 = max(y0 + 1, min(h_img, math.ceil(max(pt[1] for pt in layer.quad))))
                    pad = 40
                    sx0, sy0 = max(0, x0 - pad), max(0, y0 - pad)
                    sx1, sy1 = min(w_img, x1 + pad), min(h_img, y1 + pad)
                    sample_mask = np.zeros((sy1 - sy0, sx1 - sx0), dtype=np.uint8)
                    sample_mask[y0 - sy0 : y1 - sy0, x0 - sx0 : x1 - sx0] = 255
                    profile = estimate_texture(
                        orig_rgb[sy0:sy1, sx0:sx1], mask=sample_mask, encoded_bytes=orig_bytes
                    )
                    bg_crop = orig_rgb[y0:y1, x0:x1]

                spec = TextRenderSpec(
                    text=layer.text,
                    quad=layer.quad,
                    font_path=font_path,
                    fill=layer.fill,
                    stroke=StrokeSpec(layer.stroke.color, layer.stroke.width) if layer.stroke else None,
                    shadow=(
                        ShadowSpec(layer.shadow.color, layer.shadow.dx, layer.shadow.dy, layer.shadow.blur)
                        if layer.shadow
                        else None
                    ),
                    align=layer.align,
                    uppercase=layer.uppercase,
                    tracking=layer.tracking,
                    line_height=layer.line_height,
                    fit_mode=layer.fit.mode,
                    fit_size=layer.fit.size,
                    fit_min_size=layer.fit.min_size,
                    texture_strength=layer.texture.strength if layer.texture.enabled else 0.0,
                    texture_profile=profile,
                    background_rgb=bg_crop,
                )
                res = render_text(spec)
                with Image.open(io.BytesIO(res.png)) as rendered_img:
                    _paste_rgba(canvas, rendered_img, res.x, res.y)

        if parsed.scale < 1.0:
            out_w = max(1, round(canvas.width * parsed.scale))
            out_h = max(1, round(canvas.height * parsed.scale))
            canvas = canvas.resize((out_w, out_h), Image.Resampling.LANCZOS)

        label_spec = LabelSpec(
            enabled=parsed.label.enabled,
            x=parsed.label.x,
            y=parsed.label.y,
            anchor=parsed.label.anchor,
            size=parsed.label.size,
            opacity=parsed.label.opacity,
            text_key=parsed.label.text_key,
        )
        canvas = burn_label(canvas, label_spec, fonts_dir=fonts_dir)

        if parsed.format == "jpg":
            out_bytes = encode_jpeg_with_metadata(
                canvas,
                quality=parsed.quality,
                app_version=parsed.app_version,
                label_visible=parsed.label.enabled,
            )
            mime = "image/jpeg"
        else:
            out_bytes = encode_png_with_metadata(
                canvas,
                app_version=parsed.app_version,
                label_visible=parsed.label.enabled,
            )
            mime = "image/png"

        meta = {
            "width": canvas.width,
            "height": canvas.height,
            "format": parsed.format,
            "bytes": len(out_bytes),
            "label_visible": parsed.label.enabled,
            "timings": {"export_ms": round((time.perf_counter() - t0) * 1000, 1)},
        }
        return out_bytes, mime, meta

    try:
        out_bytes, mime, meta = await run_in_threadpool(work)
    except (UnidentifiedImageError, Image.DecompressionBombError, OSError, ValueError):
        return _error(422, "corrupt_image", "Gambar rusak atau tidak didukung.")
    except BusyError:
        return _error(503, "busy", "Layanan sedang memproses permintaan lain.")

    return Response(
        content=out_bytes,
        media_type=mime,
        headers={"X-Result": json.dumps(meta, separators=(",", ":"))},
    )

