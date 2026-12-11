from __future__ import annotations

import hashlib
import threading
from collections.abc import Iterator
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from pathlib import Path
from typing import ClassVar

import pytest

from menimpa_vision.tools.download_models import (
    EXIT_CHECKSUM,
    EXIT_MANIFEST,
    EXIT_MISSING,
    EXIT_OK,
    run,
)

GOOD = b"model-onnx-palsu-" * 100
BAD = b"isi-berbeda-dari-good" * 100


class _Handler(BaseHTTPRequestHandler):
    files: ClassVar[dict[str, bytes]] = {}
    hits: ClassVar[list[str]] = []

    def do_GET(self) -> None:
        type(self).hits.append(self.path)
        body = self.files.get(self.path)
        if body is None:
            self.send_response(404)
            self.end_headers()
            return
        self.send_response(200)
        self.send_header("Content-Length", str(len(body)))
        self.end_headers()
        self.wfile.write(body)

    def log_message(self, format: str, *args: object) -> None:
        pass


@pytest.fixture
def server() -> Iterator[str]:
    _Handler.files = {"/good.onnx": GOOD, "/bad.onnx": BAD, "/long.onnx": GOOD + b"x"}
    _Handler.hits = []
    httpd = ThreadingHTTPServer(("127.0.0.1", 0), _Handler)
    t = threading.Thread(target=httpd.serve_forever, daemon=True)
    t.start()
    try:
        yield f"http://127.0.0.1:{httpd.server_address[1]}"
    finally:
        httpd.shutdown()
        httpd.server_close()


def write_manifest(
    models_dir: Path, urls: list[str], *, size: int = len(GOOD), optional: bool = False
) -> None:
    urls_toml = ", ".join(f'"{u}"' for u in urls)
    models_dir.mkdir(parents=True, exist_ok=True)
    (models_dir / "models.toml").write_text(
        f"""schema_version = 1

[[model]]
name = "contoh"
file = "sub/contoh.onnx"
urls = [{urls_toml}]
sha256 = "{hashlib.sha256(GOOD).hexdigest()}"
bytes = {size}
license = "Apache-2.0"
source = "uji"
optional = {"true" if optional else "false"}
""",
        encoding="utf-8",
    )


def go(models_dir: Path, **kw: object) -> tuple[int, list[str]]:
    lines: list[str] = []
    code = run(models_dir, allow_local_http=True, out=lines.append, timeout=5, **kw)  # pyright: ignore[reportArgumentType]
    return code, lines


def test_unduh_dan_verifikasi(tmp_path: Path, server: str) -> None:
    write_manifest(tmp_path, [f"{server}/good.onnx"])

    code, _ = go(tmp_path)

    assert code == EXIT_OK
    assert (tmp_path / "sub/contoh.onnx").read_bytes() == GOOD
    assert not list(tmp_path.rglob("*.part"))
    assert (tmp_path / ".verified.json").is_file()


def test_berkas_valid_dilewati(tmp_path: Path, server: str) -> None:
    write_manifest(tmp_path, [f"{server}/good.onnx"])
    go(tmp_path)
    _Handler.hits.clear()

    code, lines = go(tmp_path)

    assert code == EXIT_OK
    assert _Handler.hits == []
    assert any("valid" in line for line in lines)


def test_checksum_salah_gagal_keras_tanpa_berkas(tmp_path: Path, server: str) -> None:
    write_manifest(tmp_path, [f"{server}/bad.onnx", f"{server}/good.onnx"], size=len(BAD))

    code, lines = go(tmp_path)

    assert code == EXIT_CHECKSUM
    assert not (tmp_path / "sub/contoh.onnx").exists()
    assert not list(tmp_path.rglob("*.part"))
    # Tidak mencoba URL cadangan setelah checksum salah.
    assert _Handler.hits == ["/bad.onnx"]
    assert any("SHA-256 tidak cocok" in line for line in lines)


def test_ukuran_melebihi_manifest_dihentikan(tmp_path: Path, server: str) -> None:
    write_manifest(tmp_path, [f"{server}/long.onnx"])

    code, _ = go(tmp_path)

    assert code == EXIT_CHECKSUM
    assert not (tmp_path / "sub/contoh.onnx").exists()
    assert not list(tmp_path.rglob("*.part"))


def test_galat_jaringan_mencoba_url_berikutnya(tmp_path: Path, server: str) -> None:
    write_manifest(tmp_path, [f"{server}/tidak-ada.onnx", f"{server}/good.onnx"])

    code, _ = go(tmp_path)

    assert code == EXIT_OK
    assert _Handler.hits == ["/tidak-ada.onnx", "/good.onnx"]


def test_semua_url_gagal(tmp_path: Path, server: str) -> None:
    write_manifest(tmp_path, [f"{server}/tidak-ada.onnx"])

    code, _ = go(tmp_path)

    assert code == EXIT_MISSING
    assert not (tmp_path / "sub/contoh.onnx").exists()


def test_berkas_rusak_diunduh_ulang(tmp_path: Path, server: str) -> None:
    write_manifest(tmp_path, [f"{server}/good.onnx"])
    target = tmp_path / "sub/contoh.onnx"
    target.parent.mkdir(parents=True)
    target.write_bytes(BAD[: len(GOOD)])

    code, lines = go(tmp_path)

    assert code == EXIT_OK
    assert target.read_bytes() == GOOD
    assert any("diunduh ulang" in line for line in lines)


def test_verify_only_tidak_mengunduh(tmp_path: Path, server: str) -> None:
    write_manifest(tmp_path, [f"{server}/good.onnx"])

    code, _ = go(tmp_path, verify_only=True)

    assert code == EXIT_MISSING
    assert _Handler.hits == []


def test_model_opsional_hanya_bila_diminta(tmp_path: Path, server: str) -> None:
    write_manifest(tmp_path, [f"{server}/good.onnx"], optional=True)

    assert go(tmp_path)[0] == EXIT_OK
    assert _Handler.hits == []
    assert go(tmp_path, include_optional=True)[0] == EXIT_OK
    assert _Handler.hits == ["/good.onnx"]


def test_nama_tidak_dikenal(tmp_path: Path, server: str) -> None:
    write_manifest(tmp_path, [f"{server}/good.onnx"])

    assert go(tmp_path, only=["lain"])[0] == EXIT_MANIFEST


def test_manifest_tidak_ada(tmp_path: Path) -> None:
    assert go(tmp_path)[0] == EXIT_MANIFEST
