"""Manifest model (`models/models.toml`) dan pemeriksaan keberadaan/keabsahan berkas model."""

from __future__ import annotations

import hashlib
import json
import os
import re
import tomllib
from dataclasses import dataclass
from enum import StrEnum
from pathlib import Path, PurePosixPath
from typing import Any
from urllib.parse import urlparse

MANIFEST_NAME = "models.toml"
VERIFIED_CACHE_NAME = ".verified.json"
SCHEMA_VERSION = 1
_SHA256 = re.compile(r"^[0-9a-f]{64}$")
_NAME = re.compile(r"^[a-z][a-z0-9_]{0,63}$")
_LOCAL_HOSTS = frozenset({"127.0.0.1", "localhost", "::1"})


class ManifestError(ValueError):
    """Manifest tidak valid."""


@dataclass(frozen=True, slots=True)
class ModelEntry:
    name: str
    file: str
    urls: tuple[str, ...]
    sha256: str
    bytes: int
    license: str
    source: str
    purpose: str = ""
    optional: bool = False

    def path(self, models_dir: Path) -> Path:
        return models_dir.joinpath(*PurePosixPath(self.file).parts)


def _check_url(url: str, *, allow_local_http: bool) -> None:
    parsed = urlparse(url)
    if parsed.scheme == "https" and parsed.hostname:
        return
    if allow_local_http and parsed.scheme == "http" and parsed.hostname in _LOCAL_HOSTS:
        return
    raise ManifestError(f"URL harus https: {url}")


def _check_relative_file(file: str) -> None:
    p = PurePosixPath(file)
    if not file or "\\" in file or p.is_absolute() or ".." in p.parts or ":" in file:
        raise ManifestError(f"Path berkas model tidak aman: {file!r}")


def parse_manifest(data: dict[str, Any], *, allow_local_http: bool = False) -> list[ModelEntry]:
    if data.get("schema_version") != SCHEMA_VERSION:
        raise ManifestError(f"schema_version harus {SCHEMA_VERSION}")
    raw_models = data.get("model", [])
    if not isinstance(raw_models, list):
        raise ManifestError("[[model]] harus berupa daftar")

    entries: list[ModelEntry] = []
    seen_names: set[str] = set()
    seen_files: set[str] = set()
    for raw in raw_models:
        try:
            entry = ModelEntry(
                name=str(raw["name"]),
                file=str(raw["file"]),
                urls=tuple(str(u) for u in raw["urls"]),
                sha256=str(raw["sha256"]).lower(),
                bytes=int(raw["bytes"]),
                license=str(raw["license"]),
                source=str(raw["source"]),
                purpose=str(raw.get("purpose", "")),
                optional=bool(raw.get("optional", False)),
            )
        except (KeyError, TypeError, ValueError) as e:
            raise ManifestError(f"Entri model tidak lengkap/valid: {raw!r} ({e})") from e

        if not _NAME.match(entry.name):
            raise ManifestError(f"Nama model tidak valid: {entry.name!r}")
        if entry.name in seen_names:
            raise ManifestError(f"Nama model ganda: {entry.name}")
        _check_relative_file(entry.file)
        if entry.file.lower() in seen_files:
            raise ManifestError(f"Berkas model ganda: {entry.file}")
        if not entry.urls:
            raise ManifestError(f"Model {entry.name} tidak punya URL")
        for url in entry.urls:
            _check_url(url, allow_local_http=allow_local_http)
        if not _SHA256.match(entry.sha256):
            raise ManifestError(f"SHA-256 model {entry.name} tidak valid")
        if entry.bytes <= 0:
            raise ManifestError(f"Ukuran model {entry.name} harus > 0")
        if not entry.license.strip():
            raise ManifestError(f"Lisensi model {entry.name} wajib diisi")

        seen_names.add(entry.name)
        seen_files.add(entry.file.lower())
        entries.append(entry)
    return entries


def load_manifest(models_dir: Path, *, allow_local_http: bool = False) -> list[ModelEntry]:
    path = models_dir / MANIFEST_NAME
    with path.open("rb") as f:
        return parse_manifest(tomllib.load(f), allow_local_http=allow_local_http)


def sha256_file(path: Path, chunk_size: int = 1024 * 1024) -> str:
    h = hashlib.sha256()
    with path.open("rb") as f:
        while chunk := f.read(chunk_size):
            h.update(chunk)
    return h.hexdigest()


class ModelState(StrEnum):
    MISSING = "missing"
    INVALID = "invalid"  # ukuran/sha tidak cocok
    UNVERIFIED = "unverified"  # ukuran cocok, sha belum dicek sejak berkas berubah
    VALID = "valid"


class VerifiedCache:
    """Cache hasil verifikasi SHA-256 per berkas (kunci: path relatif, ukuran, mtime)."""

    def __init__(self, models_dir: Path) -> None:
        self._path = models_dir / VERIFIED_CACHE_NAME
        self._data: dict[str, dict[str, Any]] = {}
        try:
            loaded = json.loads(self._path.read_text(encoding="utf-8"))
            if isinstance(loaded, dict):
                self._data = loaded
        except (OSError, ValueError):
            self._data = {}

    @staticmethod
    def _stamp(path: Path) -> tuple[int, int]:
        st = path.stat()
        return st.st_size, st.st_mtime_ns

    def is_verified(self, entry: ModelEntry, path: Path) -> bool:
        rec = self._data.get(entry.file)
        if not rec:
            return False
        size, mtime = self._stamp(path)
        return rec.get("sha256") == entry.sha256 and rec.get("size") == size and rec.get("mtime_ns") == mtime

    def mark(self, entry: ModelEntry, path: Path) -> None:
        size, mtime = self._stamp(path)
        self._data[entry.file] = {"sha256": entry.sha256, "size": size, "mtime_ns": mtime}

    def forget(self, entry: ModelEntry) -> None:
        self._data.pop(entry.file, None)

    def save(self) -> None:
        tmp = self._path.with_suffix(".tmp")
        tmp.write_text(json.dumps(self._data, indent=2, sort_keys=True), encoding="utf-8")
        os.replace(tmp, self._path)


def check_model(entry: ModelEntry, models_dir: Path, cache: VerifiedCache, *, deep: bool) -> ModelState:
    """Status berkas model.

    `deep=True` menghitung SHA-256 bila belum terverifikasi (lambat untuk berkas besar).
    """
    path = entry.path(models_dir)
    if not path.is_file():
        return ModelState.MISSING
    if path.stat().st_size != entry.bytes:
        return ModelState.INVALID
    if cache.is_verified(entry, path):
        return ModelState.VALID
    if not deep:
        return ModelState.UNVERIFIED
    if sha256_file(path) != entry.sha256:
        cache.forget(entry)
        return ModelState.INVALID
    cache.mark(entry, path)
    return ModelState.VALID
