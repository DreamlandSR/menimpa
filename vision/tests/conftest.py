from __future__ import annotations

import pytest
from fastapi.testclient import TestClient
from pydantic import SecretStr

from menimpa_vision.config import Settings
from menimpa_vision.main import create_app

TEST_TOKEN = "token-uji-yang-cukup-panjang-0123456789"


def make_settings(**overrides: object) -> Settings:
    # _env_file=None: test tidak boleh membaca vision/.env milik pengguna.
    base: dict[str, object] = {"token": SecretStr(TEST_TOKEN)}
    base.update(overrides)
    return Settings(_env_file=None, **base)  # pyright: ignore[reportCallIssue]


@pytest.fixture
def client() -> TestClient:
    return TestClient(create_app(make_settings()))
