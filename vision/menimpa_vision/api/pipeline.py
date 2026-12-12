"""POST /v1/pipeline/detect-and-mask — OCR + masker semua baris dalam satu permintaan ("Hapus semua teks").

Masukan multipart: `image` + `params` JSON `{dilate?: 0..32}`. Keluaran: PNG masker (seperti /v1/mask/text)
dengan `X-Result {width, height, dilate, lines: [...seperti /v1/detect],
regions: [{id, bbox, low_confidence, ...}], timings}`; `regions[i].id` = indeks baris + 1.
"""

from __future__ import annotations

import io
import json
import time
from typing import Annotated, Any

import cv2
import numpy as np
from fastapi import APIRouter, File, Form, Request, UploadFile
from fastapi.concurrency import run_in_threadpool
from fastapi.responses import JSONResponse, Response
from PIL import Image, UnidentifiedImageError
from pydantic import BaseModel, Field, ValidationError

from menimpa_vision.api.detect import _serialize as serialize_lines
from menimpa_vision.api.mask import _summary
from menimpa_vision.core.ocr import OcrEngine
from menimpa_vision.core.text_mask import MAX_DILATE, MaskRequest, build_mask
from menimpa_vision.runtime.limiter import BusyError, HeavyLimiter
from menimpa_vision.runtime.onnx import ModelUnavailableError

router = APIRouter()

MAX_UPLOAD_BYTES = 25 * 1024 * 1024
MAX_PIXELS = 40_000_000


class PipelineParams(BaseModel):
    dilate: int = Field(default=0, ge=0, le=MAX_DILATE)


def _error(status: int, code: str, message: str) -> JSONResponse:
    return JSONResponse(status_code=status, content={"error": {"code": code, "message": message}})


@router.post("/v1/pipeline/detect-and-mask")
async def detect_and_mask(
    request: Request,
    image: Annotated[UploadFile, File()],
    params: Annotated[str, Form()] = "{}",
) -> Response:
    try:
        parsed = PipelineParams.model_validate(json.loads(params or "{}"))
    except (ValueError, ValidationError):
        return _error(422, "invalid_params", "Parameter tidak valid.")

    data = await image.read(MAX_UPLOAD_BYTES + 1)
    if len(data) > MAX_UPLOAD_BYTES:
        return _error(413, "file_too_large", "Berkas terlalu besar.")
    limiter: HeavyLimiter = request.app.state.heavy

    def work() -> tuple[bytes, dict[str, Any]]:
        t0 = time.perf_counter()
        Image.MAX_IMAGE_PIXELS = MAX_PIXELS
        with Image.open(io.BytesIO(data)) as img:
            rgb = np.asarray(img.convert("RGB"))
        decode_ms = round((time.perf_counter() - t0) * 1000)
        with limiter.slot():
            engine: OcrEngine = request.app.state.models.get("ocr")
            ocr = engine.run(rgb)
            polys = [line.polygon for line in ocr.lines]
            masked = build_mask(
                rgb, [MaskRequest(i + 1, p) for i, p in enumerate(polys)], avoid=polys, dilate=parsed.dilate
            )
        ok, png = cv2.imencode(".png", masked.mask)
        if not ok:
            raise ValueError("encode")
        summary = _summary(masked, rgb.shape[1], rgb.shape[0], parsed.dilate)
        summary["lines"] = serialize_lines(ocr)
        summary["timings"] = {"decode_ms": decode_ms, **ocr.timings, **masked.timings}
        return png.tobytes(), summary

    try:
        png, summary = await run_in_threadpool(work)
    except (UnidentifiedImageError, Image.DecompressionBombError, OSError, ValueError):
        return _error(422, "corrupt_image", "Gambar rusak atau tidak didukung.")
    except BusyError:
        return _error(503, "busy", "Layanan sedang memproses permintaan lain.")
    except ModelUnavailableError:
        return _error(422, "model_missing", "Model OCR belum diunduh.")
    return Response(content=png, media_type="image/png", headers={"X-Result": json.dumps(summary)})
