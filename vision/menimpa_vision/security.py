"""Autentikasi antar-layanan: header `X-Vision-Token` wajib untuk semua endpoint kecuali /health."""

from __future__ import annotations

import hmac
from collections.abc import Awaitable, Callable

from fastapi import Request
from fastapi.responses import JSONResponse
from starlette.middleware.base import BaseHTTPMiddleware
from starlette.responses import Response
from starlette.types import ASGIApp

TOKEN_HEADER = "X-Vision-Token"  # noqa: S105 - nama header, bukan rahasia
PUBLIC_PATHS = frozenset({"/health"})


def _error(status: int, code: str, message: str) -> JSONResponse:
    return JSONResponse(status_code=status, content={"error": {"code": code, "message": message}})


class TokenAuthMiddleware(BaseHTTPMiddleware):
    def __init__(self, app: ASGIApp, expected_token: str) -> None:
        super().__init__(app)
        self._expected = expected_token.encode()

    async def dispatch(
        self, request: Request, call_next: Callable[[Request], Awaitable[Response]]
    ) -> Response:
        if request.url.path in PUBLIC_PATHS:
            return await call_next(request)

        if not self._expected:
            # Gagal-tertutup: tanpa token terkonfigurasi, tidak ada endpoint yang bisa dipakai.
            return _error(503, "token_not_configured", "VISION_TOKEN belum dikonfigurasi di layanan vision.")

        given = request.headers.get(TOKEN_HEADER, "").encode()
        if not given or not hmac.compare_digest(given, self._expected):
            return _error(401, "invalid_token", "Token layanan vision tidak valid.")

        return await call_next(request)
