from __future__ import annotations

import os
import tomllib
from pathlib import Path
from typing import Any

import pytest

from menimpa_vision.runtime.manifest import (
    ManifestError,
    ModelState,
    VerifiedCache,
    check_model,
    load_manifest,
    parse_manifest,
)

REAL_MODELS_DIR = Path(__file__).resolve().parents[1] / "models"
SHA = "a" * 64


def entry(**overrides: Any) -> dict[str, Any]:
    base: dict[str, Any] = {
        "name": "contoh",
        "file": "x/contoh.onnx",
        "urls": ["https://example.org/contoh.onnx"],
        "sha256": SHA,
        "bytes": 10,
        "license": "Apache-2.0",
        "source": "https://example.org",
    }
    base.update(overrides)
    return base


def manifest(*models: dict[str, Any]) -> dict[str, Any]:
    return {"schema_version": 1, "model": list(models)}


def test_manifest_asli_valid_dan_lengkap() -> None:
    entries = load_manifest(REAL_MODELS_DIR)
    names = {e.name for e in entries}

    assert {"ocr_det", "ocr_rec_latin", "lama", "sam_encoder", "sam_decoder"} <= names
    for e in entries:
        assert all(u.startswith("https://") for u in e.urls)
        assert e.license
        assert e.source


def test_model_wajib_tidak_opsional() -> None:
    required = {e.name for e in load_manifest(REAL_MODELS_DIR) if not e.optional}

    assert required == {"ocr_det", "ocr_rec_latin", "lama", "sam_encoder", "sam_decoder"}


def test_url_hugging_face_dikunci_ke_revisi() -> None:
    raw = tomllib.loads((REAL_MODELS_DIR / "models.toml").read_text(encoding="utf-8"))
    for m in raw["model"]:
        for url in m["urls"]:
            assert "/resolve/main/" not in url, f"{m['name']} harus dikunci ke commit/tag"


@pytest.mark.parametrize(
    "bad",
    [
        {"file": "../luar.onnx"},
        {"file": "/abs/luar.onnx"},
        {"file": "C:/luar.onnx"},
        {"file": "a\\b.onnx"},
        {"urls": ["http://example.org/x.onnx"]},
        {"urls": ["ftp://example.org/x.onnx"]},
        {"urls": []},
        {"sha256": "abc"},
        {"bytes": 0},
        {"license": " "},
        {"name": "Nama Spasi"},
    ],
)
def test_entri_tidak_aman_ditolak(bad: dict[str, Any]) -> None:
    with pytest.raises(ManifestError):
        parse_manifest(manifest(entry(**bad)))


def test_nama_atau_berkas_ganda_ditolak() -> None:
    with pytest.raises(ManifestError, match="ganda"):
        parse_manifest(manifest(entry(), entry(file="lain.onnx")))
    with pytest.raises(ManifestError, match="ganda"):
        parse_manifest(manifest(entry(), entry(name="lain")))


def test_schema_version_wajib() -> None:
    with pytest.raises(ManifestError, match="schema_version"):
        parse_manifest({"schema_version": 2, "model": []})


def test_http_lokal_hanya_bila_diizinkan() -> None:
    m = manifest(entry(urls=["http://127.0.0.1:9/x.onnx"]))
    with pytest.raises(ManifestError):
        parse_manifest(m)
    assert parse_manifest(m, allow_local_http=True)[0].urls == ("http://127.0.0.1:9/x.onnx",)


def test_status_model_dan_cache_verifikasi(tmp_path: Path) -> None:
    import hashlib

    content = b"0123456789"
    (e,) = parse_manifest(manifest(entry(sha256=hashlib.sha256(content).hexdigest())))
    cache = VerifiedCache(tmp_path)

    assert check_model(e, tmp_path, cache, deep=False) is ModelState.MISSING

    path = e.path(tmp_path)
    path.parent.mkdir(parents=True)
    path.write_bytes(b"pendek")
    assert check_model(e, tmp_path, cache, deep=True) is ModelState.INVALID

    path.write_bytes(content)
    assert check_model(e, tmp_path, cache, deep=False) is ModelState.UNVERIFIED
    assert check_model(e, tmp_path, cache, deep=True) is ModelState.VALID
    cache.save()

    reloaded = VerifiedCache(tmp_path)
    assert check_model(e, tmp_path, reloaded, deep=False) is ModelState.VALID

    # Isi berubah dengan ukuran sama -> cache tidak berlaku lagi.
    path.write_bytes(b"9876543210")
    os.utime(path, ns=(1, 1))
    assert check_model(e, tmp_path, reloaded, deep=False) is ModelState.UNVERIFIED
    assert check_model(e, tmp_path, reloaded, deep=True) is ModelState.INVALID
