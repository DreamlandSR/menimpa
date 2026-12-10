"""Aplikasi FastAPI layanan vision Menimpa."""

from __future__ import annotations

import platform

from fastapi import FastAPI
from pydantic import BaseModel

from menimpa_vision import __version__
from menimpa_vision.config import Settings
from menimpa_vision.runtime.sessions import ModelRegistry, available_providers, resolve_providers
from menimpa_vision.security import TokenAuthMiddleware


class HealthResponse(BaseModel):
    status: str
    version: str
    python: str
    provider_configured: str
    providers_available: list[str]
    providers_active: list[str]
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
    app.add_middleware(TokenAuthMiddleware, expected_token=settings.token.get_secret_value())

    @app.get("/health", response_model=HealthResponse)
    def health() -> HealthResponse:
        available = available_providers()
        return HealthResponse(
            status="ok",
            version=__version__,
            python=platform.python_version(),
            provider_configured=settings.provider.value,
            providers_available=available,
            providers_active=resolve_providers(settings.provider, available) if available else [],
            models_registered=registry.registered,
            models_loaded=registry.loaded,
            token_configured=settings.token_configured,
        )

    @app.get("/v1/ping", response_model=PingResponse)
    def ping() -> PingResponse:
        """Endpoint terlindungi paling sederhana; dipakai Laravel untuk menguji token."""
        return PingResponse(ok=True)

    return app
