from __future__ import annotations

from fastapi.testclient import TestClient

from menimpa_vision import __version__


def test_health_tanpa_token_dapat_diakses(client: TestClient) -> None:
    res = client.get("/health")

    assert res.status_code == 200
    body = res.json()
    assert body["status"] == "ok"
    assert body["version"] == __version__
    assert body["python"].startswith("3.12")
    assert body["models_loaded"] == []
    assert body["token_configured"] is True


def test_health_tidak_membocorkan_token(client: TestClient) -> None:
    from tests.conftest import TEST_TOKEN

    assert TEST_TOKEN not in client.get("/health").text


def test_health_melaporkan_provider_cpu_bila_onnxruntime_terpasang(client: TestClient) -> None:
    body = client.get("/health").json()

    if body["providers_available"]:
        assert "CPUExecutionProvider" in body["providers_available"]
        assert body["providers_active"][-1] == "CPUExecutionProvider"


def test_dokumentasi_openapi_dimatikan(client: TestClient) -> None:
    assert client.get("/docs").status_code in (401, 404)
    assert client.get("/openapi.json").status_code in (401, 404)
