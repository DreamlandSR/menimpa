"""Endpoint segmentasi MobileSAM: POST /v1/segment/embed dan POST /v1/segment/predict (T-27)."""

from __future__ import annotations

import hashlib
import io
import json
from typing import Annotated, Any, Literal

import numpy as np
from fastapi import APIRouter, File, Form, Request, UploadFile
from fastapi.concurrency import run_in_threadpool
from fastapi.responses import JSONResponse, Response
from PIL import Image, UnidentifiedImageError
from pydantic import BaseModel, Field, ValidationError, model_validator

from menimpa_vision.api.style import MAX_PIXELS, MAX_UPLOAD_BYTES
from menimpa_vision.core.sam import SamEngine, decode_npy
from menimpa_vision.runtime.limiter import BusyError, HeavyLimiter
from menimpa_vision.runtime.onnx import ModelUnavailableError
from menimpa_vision.runtime.sessions import ModelRegistry

router = APIRouter()


class PointParam(BaseModel):
    x: float = Field(ge=0.0, le=16384.0)
    y: float = Field(ge=0.0, le=16384.0)
    label: Literal[0, 1]


class PredictParams(BaseModel):
    sha256: str | None = Field(default=None, min_length=64, max_length=64, pattern=r"^[0-9a-f]{64}$")
    width: int = Field(ge=1, le=16384)
    height: int = Field(ge=1, le=16384)
    points: list[PointParam] = Field(default_factory=list, max_length=64)
    box: tuple[float, float, float, float] | None = None

    @model_validator(mode="after")
    def _has_prompt(self) -> PredictParams:
        if not self.points and self.box is None:
            raise ValueError("Minimal satu titik atau kotak harus diberikan.")
        return self


def _error(status: int, code: str, message: str) -> JSONResponse:
    return JSONResponse(status_code=status, content={"error": {"code": code, "message": message}})


@router.post("/v1/segment/embed")
async def segment_embed(
    request: Request,
    image: Annotated[UploadFile, File()],
    params: Annotated[str, Form()] = "{}",
) -> Response:
    _ = params
    image_bytes = await image.read(MAX_UPLOAD_BYTES + 1)
    if len(image_bytes) > MAX_UPLOAD_BYTES:
        return _error(413, "file_too_large", "Berkas gambar terlalu besar.")

    sha = hashlib.sha256(image_bytes).hexdigest()
    registry: ModelRegistry = request.app.state.models
    limiter: HeavyLimiter = request.app.state.heavy

    def work() -> tuple[bytes, dict[str, Any]]:
        Image.MAX_IMAGE_PIXELS = MAX_PIXELS
        with Image.open(io.BytesIO(image_bytes)) as img:
            if img.width * img.height > MAX_PIXELS:
                raise ValueError("image_too_large")
            rgb = np.asarray(img.convert("RGB"))

        engine: SamEngine = registry.get("sam")
        with limiter.slot():
            res = engine.embed(rgb, sha)

        meta = {
            "sha256": sha,
            "width": res.width,
            "height": res.height,
            "cached": res.cached,
            "timings": {"embed_ms": res.embed_ms},
        }
        return res.npy, meta

    try:
        npy_bytes, meta = await run_in_threadpool(work)
    except ModelUnavailableError:
        return _error(422, "model_missing", "Model MobileSAM belum diunduh.")
    except (UnidentifiedImageError, Image.DecompressionBombError, OSError, ValueError):
        return _error(422, "corrupt_image", "Gambar rusak atau tidak didukung.")
    except BusyError:
        return _error(503, "busy", "Layanan sedang memproses permintaan lain.")

    return Response(
        content=npy_bytes,
        media_type="application/octet-stream",
        headers={"X-Result": json.dumps(meta, separators=(",", ":"))},
    )


@router.post("/v1/segment/predict")
async def segment_predict(
    request: Request,
    params: Annotated[str, Form()] = "{}",
    embedding: Annotated[UploadFile | None, File()] = None,
) -> Response:
    try:
        parsed = PredictParams.model_validate(json.loads(params or "{}"))
    except (ValueError, ValidationError):
        return _error(422, "invalid_params", "Parameter segmentasi tidak valid.")

    emb_bytes: bytes | None = None
    if embedding is not None:
        emb_bytes = await embedding.read(16 * 1024 * 1024 + 1)
        if len(emb_bytes) > 16 * 1024 * 1024:
            return _error(413, "file_too_large", "Berkas embedding terlalu besar.")

    registry: ModelRegistry = request.app.state.models
    limiter: HeavyLimiter = request.app.state.heavy

    def work() -> tuple[bytes, dict[str, Any]]:
        engine: SamEngine = registry.get("sam")
        emb: np.ndarray | None = engine.cache.get(parsed.sha256) if parsed.sha256 else None
        if emb is None:
            if emb_bytes is None:
                raise KeyError("embedding_cache_miss")
            emb = decode_npy(emb_bytes)
            if parsed.sha256:
                engine.cache.put(parsed.sha256, emb)

        pts = [(p.x, p.y, int(p.label)) for p in parsed.points]
        with limiter.slot():
            res = engine.predict(
                emb,
                parsed.width,
                parsed.height,
                points=pts,
                box=parsed.box,
            )

        buf = io.BytesIO()
        Image.fromarray(res.mask, mode="L").save(buf, format="PNG")
        meta = {
            "width": parsed.width,
            "height": parsed.height,
            "iou": res.iou,
            "area_px": res.area_px,
            "timings": {"predict_ms": res.predict_ms},
        }
        return buf.getvalue(), meta

    try:
        png_bytes, meta = await run_in_threadpool(work)
    except ModelUnavailableError:
        return _error(422, "model_missing", "Model MobileSAM belum diunduh.")
    except KeyError:
        return _error(409, "embedding_cache_miss", "Embedding tidak ada di cache; kirim ulang berkas.")
    except (ValueError, OSError):
        return _error(422, "invalid_params", "Berkas embedding tidak valid.")
    except BusyError:
        return _error(503, "busy", "Layanan sedang memproses permintaan lain.")

    return Response(
        content=png_bytes,
        media_type="image/png",
        headers={"X-Result": json.dumps(meta, separators=(",", ":"))},
    )
