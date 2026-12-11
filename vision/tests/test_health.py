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


def test_health_melaporkan_status_model(tmp_path) -> None:  # type: ignore[no-untyped-def]
    import hashlib

    from fastapi.testclient import TestClient

    from menimpa_vision.main import create_app
    from tests.conftest import make_settings

    content = b"isi-model"
    (tmp_path / "models.toml").write_text(
        "schema_version = 1\n\n[[model]]\n"
        'name = "wajib"\nfile = "wajib.onnx"\nurls = ["https://example.org/w.onnx"]\n'
        f'sha256 = "{hashlib.sha256(content).hexdigest()}"\nbytes = {len(content)}\n'
        'license = "Apache-2.0"\nsource = "uji"\n',
        encoding="utf-8",
    )
    client = TestClient(create_app(make_settings(models_dir=tmp_path)))

    body = client.get("/health").json()
    assert body["models"] == [{"name": "wajib", "file": "wajib.onnx", "optional": False, "state": "missing"}]
    assert body["models_ready"] is False

    (tmp_path / "wajib.onnx").write_bytes(content)
    assert client.get("/health").json()["models"][0]["state"] == "unverified"

    from menimpa_vision.tools.download_models import run

    assert run(tmp_path, out=lambda _: None) == 0
    body = client.get("/health").json()
    assert body["models"][0]["state"] == "valid"
    assert body["models_ready"] is True


def test_health_manifest_hilang_tidak_membocorkan_path(tmp_path) -> None:  # type: ignore[no-untyped-def]
    from fastapi.testclient import TestClient

    from menimpa_vision.main import create_app
    from tests.conftest import make_settings

    body = TestClient(create_app(make_settings(models_dir=tmp_path))).get("/health").json()

    assert body["models"] == []
    assert body["models_ready"] is False
    assert str(tmp_path) not in (body["manifest_error"] or "")
