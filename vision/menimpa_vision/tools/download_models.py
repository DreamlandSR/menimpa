"""Unduh model ONNX sesuai `models/models.toml` dan verifikasi SHA-256.

Pemakaian (dari folder vision/):
    uv run python -m menimpa_vision.tools.download_models [--include-optional] [--only NAMA ...]
                                                          [--verify-only] [--models-dir DIR]

Kode keluar: 0 = semua model yang diminta valid, 1 = ada yang hilang/tidak valid (--verify-only)
atau unduhan gagal, 2 = checksum/ukuran tidak cocok (unduhan dibuang), 3 = manifest tidak valid.
"""

from __future__ import annotations

import argparse
import hashlib
import os
import sys
import time
import urllib.error
import urllib.request
from collections.abc import Callable, Sequence
from pathlib import Path

from menimpa_vision.runtime.manifest import (
    ManifestError,
    ModelEntry,
    ModelState,
    VerifiedCache,
    check_model,
    load_manifest,
)

EXIT_OK = 0
EXIT_MISSING = 1
EXIT_CHECKSUM = 2
EXIT_MANIFEST = 3

CHUNK = 1024 * 1024
USER_AGENT = "menimpa-vision-model-downloader/1"

Printer = Callable[[str], None]


class ChecksumMismatchError(Exception):
    """Isi unduhan tidak cocok dengan manifest."""


class DownloadFailedError(Exception):
    """Semua URL gagal diunduh."""


def _human(n: float) -> str:
    for unit in ("B", "KB", "MB", "GB"):
        if n < 1024 or unit == "GB":
            return f"{n:.0f} {unit}" if unit == "B" else f"{n:.1f} {unit}"
        n /= 1024
    return f"{n:.1f} GB"


def _download_once(url: str, part: Path, expected_bytes: int, timeout: float, out: Printer) -> str:
    """Unduh satu URL ke `part`; kembalikan sha256. Melempar ChecksumMismatchError bila ukuran salah."""
    req = urllib.request.Request(url, headers={"User-Agent": USER_AGENT})  # noqa: S310 - skema dicek manifest
    h = hashlib.sha256()
    received = 0
    last_report = 0.0
    with urllib.request.urlopen(req, timeout=timeout) as resp, part.open("wb") as f:  # noqa: S310
        while chunk := resp.read(CHUNK):
            received += len(chunk)
            if received > expected_bytes:
                raise ChecksumMismatchError(
                    f"ukuran melebihi {expected_bytes} byte yang tertulis di manifest"
                )
            h.update(chunk)
            f.write(chunk)
            now = time.monotonic()
            if now - last_report > 2:
                out(f"      {_human(received)} / {_human(expected_bytes)}")
                last_report = now
    if received != expected_bytes:
        raise ChecksumMismatchError(f"ukuran {received} byte, manifest {expected_bytes} byte")
    return h.hexdigest()


def download_model(
    entry: ModelEntry, models_dir: Path, *, timeout: float = 60.0, out: Printer = print
) -> None:
    """Unduh `entry` ke berkas sementara, verifikasi, lalu ganti nama secara atomik.

    Galat jaringan → coba URL berikutnya. Ukuran/checksum salah → berhenti (ChecksumMismatchError),
    berkas sementara dihapus dan berkas lama (bila ada) tidak disentuh.
    """
    target = entry.path(models_dir)
    target.parent.mkdir(parents=True, exist_ok=True)
    part = target.with_name(target.name + ".part")
    errors: list[str] = []
    for url in entry.urls:
        out(f"    mengunduh {entry.name} dari {url}")
        try:
            digest = _download_once(url, part, entry.bytes, timeout, out)
        except ChecksumMismatchError as e:
            part.unlink(missing_ok=True)
            raise ChecksumMismatchError(f"{entry.name}: {e}") from None
        except (urllib.error.URLError, TimeoutError, ConnectionError, OSError) as e:
            part.unlink(missing_ok=True)
            errors.append(f"{url}: {e}")
            out(f"    [gagal] {e}; mencoba URL berikutnya bila ada")
            continue
        if digest != entry.sha256:
            part.unlink(missing_ok=True)
            raise ChecksumMismatchError(
                f"{entry.name}: SHA-256 tidak cocok (didapat {digest}, manifest {entry.sha256})"
            )
        os.replace(part, target)
        return
    raise DownloadFailedError(f"{entry.name}: semua URL gagal — " + "; ".join(errors))


def run(
    models_dir: Path,
    *,
    include_optional: bool = False,
    only: Sequence[str] = (),
    verify_only: bool = False,
    timeout: float = 60.0,
    allow_local_http: bool = False,
    out: Printer = print,
) -> int:
    try:
        entries = load_manifest(models_dir, allow_local_http=allow_local_http)
    except (ManifestError, OSError) as e:
        out(f"[gagal] manifest tidak valid: {e}")
        return EXIT_MANIFEST

    if only:
        unknown = sorted(set(only) - {e.name for e in entries})
        if unknown:
            out(f"[gagal] model tidak dikenal: {', '.join(unknown)}")
            return EXIT_MANIFEST
        selected = [e for e in entries if e.name in only]
    else:
        selected = [e for e in entries if include_optional or not e.optional]

    cache = VerifiedCache(models_dir)
    exit_code = EXIT_OK
    try:
        for entry in selected:
            state = check_model(entry, models_dir, cache, deep=True)
            if state is ModelState.VALID:
                out(f"[ok] {entry.name} valid ({entry.file})")
                continue
            if verify_only:
                out(f"[gagal] {entry.name}: {state.value} ({entry.file})")
                exit_code = max(exit_code, EXIT_MISSING)
                continue
            if state is ModelState.INVALID:
                out(f"[peringatan] {entry.name}: berkas lama tidak cocok dengan manifest, diunduh ulang")
            try:
                download_model(entry, models_dir, timeout=timeout, out=out)
            except ChecksumMismatchError as e:
                out(f"[gagal] {e}")
                return EXIT_CHECKSUM
            except DownloadFailedError as e:
                out(f"[gagal] {e}")
                exit_code = max(exit_code, EXIT_MISSING)
                continue
            cache.mark(entry, entry.path(models_dir))
            out(f"[ok] {entry.name} diunduh & terverifikasi ({_human(entry.bytes)})")
    finally:
        cache.save()
    return exit_code


def main(argv: Sequence[str] | None = None) -> int:
    default_dir = Path(__file__).resolve().parents[2] / "models"
    p = argparse.ArgumentParser(description="Unduh & verifikasi model ONNX Menimpa.")
    p.add_argument("--models-dir", type=Path, default=default_dir)
    p.add_argument("--include-optional", action="store_true", help="ikut unduh model opsional")
    p.add_argument("--only", nargs="+", default=[], metavar="NAMA", help="hanya model tertentu")
    p.add_argument("--verify-only", action="store_true", help="cek saja tanpa mengunduh")
    p.add_argument("--timeout", type=float, default=60.0, help="batas waktu koneksi (detik)")
    args = p.parse_args(argv)

    if sys.stdout.encoding and sys.stdout.encoding.lower() not in ("utf-8", "utf8"):
        sys.stdout.reconfigure(errors="replace")  # pyright: ignore[reportAttributeAccessIssue]

    return run(
        args.models_dir,
        include_optional=args.include_optional,
        only=args.only,
        verify_only=args.verify_only,
        timeout=args.timeout,
    )


if __name__ == "__main__":
    raise SystemExit(main())
