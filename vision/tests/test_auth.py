from __future__ import annotations

from fastapi.testclient import TestClient

from menimpa_vision.main import create_app
from tests.conftest import TEST_TOKEN, make_settings


def test_tanpa_header_token_ditolak_401(client: TestClient) -> None:
    res = client.get("/v1/ping")

    assert res.status_code == 401
    assert res.json()["error"]["code"] == "invalid_token"


def test_token_salah_ditolak_401(client: TestClient) -> None:
    res = client.get("/v1/ping", headers={"X-Vision-Token": "salah"})

    assert res.status_code == 401


def test_token_kosong_ditolak_401(client: TestClient) -> None:
    res = client.get("/v1/ping", headers={"X-Vision-Token": ""})

    assert res.status_code == 401


def test_token_benar_diterima(client: TestClient) -> None:
    res = client.get("/v1/ping", headers={"X-Vision-Token": TEST_TOKEN})

    assert res.status_code == 200
    assert res.json() == {"ok": True}


def test_route_tak_dikenal_tetap_butuh_token(client: TestClient) -> None:
    assert client.get("/v1/tidak-ada").status_code == 401


def test_tanpa_token_terkonfigurasi_gagal_tertutup() -> None:
    app = create_app(make_settings(token=""))
    client = TestClient(app)

    res = client.get("/v1/ping", headers={"X-Vision-Token": "apa-saja"})

    assert res.status_code == 503
    assert res.json()["error"]["code"] == "token_not_configured"
    assert client.get("/health").json()["token_configured"] is False
