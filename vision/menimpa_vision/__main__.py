"""Jalankan layanan: `uv run python -m menimpa_vision` (dari folder vision/)."""

from __future__ import annotations

import uvicorn

from menimpa_vision.config import Settings
from menimpa_vision.main import create_app


def main() -> None:
    settings = Settings()
    uvicorn.run(create_app(settings), host=settings.host, port=settings.port, log_level="info")


if __name__ == "__main__":
    main()
