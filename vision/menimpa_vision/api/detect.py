"""POST /v1/detect — OCR baris & kata pada gambar asli proyek (dipanggil DetectTextJob Laravel)."""

from __future__ import annotations

import io
import time
from typing import Annotated, Any

import numpy as np
from fastapi import APIRouter, File, Request, UploadFile
from fastapi.concurrency import run_in_threadpool
from fastapi.responses import JSONResponse
from PIL import Image, UnidentifiedImageError

from menimpa_vision.core.ocr import OcrEngine, OcrResult
from menimpa_vision.runtime.limiter import BusyError, HeavyLimiter
from menimpa_vision.runtime.onnx import ModelUnavailableError

router = APIRouter()

MAX_UPLOAD_BYTES = 25 * 1024 * 1024
MAX_PIXELS = 40_000_000  # pagar kedua; Laravel hanya mengirim original.png yang sudah dinormalisasi


def _error(status: int, code: str, message: str) -> JSONResponse:
    return JSONResponse(status_code=status, content={"error": {"code": code, "message": message}})


def _decode(data: bytes) -> np.ndarray:
    Image.MAX_IMAGE_PIXELS = MAX_PIXELS
    with Image.open(io.BytesIO(data)) as img:
        return np.asarray(img.convert("RGB"))


def _serialize(result: OcrResult) -> list[dict[str, Any]]:
    return [
        {
            "polygon": [list(p) for p in line.polygon],
            "text": line.text,
            "score": line.score,
            "words": [
                {"polygon": [list(p) for p in w.polygon], "text": w.text, "score": w.score}
                for w in line.words
            ],
        }
        for line in result.lines
    ]


@router.post("/v1/detect")
async def detect(request: Request, image: Annotated[UploadFile, File()]) -> JSONResponse:
    data = await image.read(MAX_UPLOAD_BYTES + 1)
    if len(data) > MAX_UPLOAD_BYTES:
        return _error(413, "file_too_large", "Berkas terlalu besar.")

    limiter: HeavyLimiter = request.app.state.heavy

    def work() -> tuple[OcrResult, int, int, int]:
        t0 = time.perf_counter()
        rgb = _decode(data)
        decode_ms = round((time.perf_counter() - t0) * 1000)
        with limiter.slot():
            engine: OcrEngine = request.app.state.models.get("ocr")
            result = engine.run(rgb)
        return result, rgb.shape[1], rgb.shape[0], decode_ms

    try:
        result, width, height, decode_ms = await run_in_threadpool(work)
    except (UnidentifiedImageError, Image.DecompressionBombError, OSError, ValueError):
        return _error(422, "corrupt_image", "Gambar rusak atau tidak didukung.")
    except BusyError:
        return _error(503, "busy", "Layanan sedang memproses permintaan lain.")
    except ModelUnavailableError:
        return _error(422, "model_missing", "Model OCR belum diunduh.")

    return JSONResponse(
        {
            "width": width,
            "height": height,
            "lines": _serialize(result),
            "timings": {"decode_ms": decode_ms, **result.timings},
        }
    )
