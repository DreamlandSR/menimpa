"""Aplikasi FastAPI layanan vision Menimpa."""

from __future__ import annotations

import platform

from fastapi import FastAPI
from pydantic import BaseModel

from menimpa_vision import __version__
from menimpa_vision.api import detect as detect_api
from menimpa_vision.api import export as export_api
from menimpa_vision.api import fonts as fonts_api
from menimpa_vision.api import image as image_api
from menimpa_vision.api import inpaint as inpaint_api
from menimpa_vision.api import mask as mask_api
from menimpa_vision.api import pipeline as pipeline_api
from menimpa_vision.api import render as render_api
from menimpa_vision.api import segment as segment_api
from menimpa_vision.api import style as style_api
from menimpa_vision.config import Settings
from menimpa_vision.core.inpaint import LamaEngine
from menimpa_vision.core.ocr import OcrEngine
from menimpa_vision.core.sam import SamEngine
from menimpa_vision.runtime.limiter import HeavyLimiter
from menimpa_vision.runtime.manifest import (
    ManifestError,
    VerifiedCache,
    check_model,
    load_manifest,
)
from menimpa_vision.runtime.onnx import create_session, model_path
from menimpa_vision.runtime.sessions import ModelRegistry, available_providers, resolve_providers
from menimpa_vision.security import TokenAuthMiddleware


class ModelStatus(BaseModel):
    name: str
    file: str
    optional: bool
    state: str


class HealthResponse(BaseModel):
    status: str
    version: str
    python: str
    provider_configured: str
    providers_available: list[str]
    providers_active: list[str]
    models: list[ModelStatus]
    models_ready: bool
    manifest_error: str | None
    models_registered: list[str]
    models_loaded: list[str]
    token_configured: bool


class PingResponse(BaseModel):
    ok: bool


def create_app(settings: Settings | None = None) -> FastAPI:
    settings = settings or Settings()
    registry = ModelRegistry()

    app = FastAPI(
        title="Menimpa Vision",
        version=__version__,
        docs_url=None,
        redoc_url=None,
        openapi_url=None,
    )
    app.state.settings = settings
    app.state.models = registry
    app.state.heavy = HeavyLimiter(settings.max_concurrency)
    app.state.font_index = None

    def load_ocr() -> OcrEngine:
        rec = create_session(model_path(settings, "ocr_rec_latin"), settings)
        det = create_session(model_path(settings, "ocr_det"), settings)
        return OcrEngine(det, rec, OcrEngine.charset_from(rec))

    def load_sam() -> SamEngine:
        enc = create_session(model_path(settings, "sam_encoder"), settings)
        dec = create_session(model_path(settings, "sam_decoder"), settings)
        return SamEngine(enc, dec)

    registry.register("ocr", load_ocr)
    registry.register("lama", lambda: LamaEngine(create_session(model_path(settings, "lama"), settings)))
    registry.register("sam", load_sam)
    app.add_middleware(TokenAuthMiddleware, expected_token=settings.token.get_secret_value())
    app.include_router(image_api.router)
    app.include_router(detect_api.router)
    app.include_router(mask_api.router)
    app.include_router(inpaint_api.router)
    app.include_router(pipeline_api.router)
    app.include_router(style_api.router)
    app.include_router(fonts_api.router)
    app.include_router(render_api.router)
    app.include_router(export_api.router)
    app.include_router(segment_api.router)

    def model_statuses() -> tuple[list[ModelStatus], str | None]:
        """Status cepat (tanpa menghitung SHA-256): valid hanya bila sudah diverifikasi pengunduh."""
        try:
            entries = load_manifest(settings.models_dir)
        except ManifestError as e:
            return [], str(e)
        except OSError:
            return [], "models.toml tidak ditemukan atau tidak bisa dibaca"
        cache = VerifiedCache(settings.models_dir)
        return [
            ModelStatus(
                name=e.name,
                file=e.file,
                optional=e.optional,
                state=check_model(e, settings.models_dir, cache, deep=False).value,
            )
            for e in entries
        ], None

    @app.get("/health", response_model=HealthResponse)
    def health() -> HealthResponse:
        available = available_providers()
        models, manifest_error = model_statuses()
        return HealthResponse(
            status="ok",
            version=__version__,
            python=platform.python_version(),
            provider_configured=settings.provider.value,
            providers_available=available,
            providers_active=resolve_providers(settings.provider, available) if available else [],
            models=models,
            models_ready=manifest_error is None and all(m.state == "valid" for m in models if not m.optional),
            manifest_error=manifest_error,
            models_registered=registry.registered,
            models_loaded=registry.loaded,
            token_configured=settings.token_configured,
        )

    @app.get("/v1/ping", response_model=PingResponse)
    def ping() -> PingResponse:
        """Endpoint terlindungi paling sederhana; dipakai Laravel untuk menguji token."""
        return PingResponse(ok=True)

    return app
