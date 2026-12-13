"""Pustaka font bundel (`fonts/manifest.json`, T-19): muat, validasi, dan tulis `fonts/LICENSES.md`.

Manifest dibangun oleh `menimpa_vision.tools.build_fonts` dari commit google/fonts yang dipatok. Hanya lisensi
OFL-1.1, Apache-2.0, dan UFL-1.0 yang diizinkan (CLAUDE.md, PRD US-22). Fungsi di sini murni (tanpa jaringan)
dan dipakai juga oleh test CI yang menggagalkan build bila ada font tanpa berkas/lisensi/entri.
"""

from __future__ import annotations

import hashlib
import json
import re
import struct
from collections.abc import Iterable, Sequence
from pathlib import Path
from typing import Any

ALLOWED_LICENSES: dict[str, str] = {
    "OFL-1.1": "SIL Open Font License 1.1",
    "Apache-2.0": "Apache License 2.0",
    "UFL-1.0": "Ubuntu Font Licence 1.0",
}
CATEGORIES = ("sans", "serif", "display", "handwriting", "mono")
ID_PATTERN = re.compile(r"^[a-z0-9]+(?:-[a-z0-9]+)*$")
FONT_SUFFIXES = (".ttf", ".otf")
MANIFEST_VERSION = 1
# Padanan wajib dari PRD US-22 (kunci = nama font populer).
REQUIRED_ALIASES = (
    "Impact",
    "Arial",
    "Helvetica",
    "Times New Roman",
    "Comic Sans MS",
    "Courier New",
    "Georgia",
    "Futura",
    "Verdana",
    "Bebas",
)
BASIC_LATIN = "ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789"
EXTENDED_LATIN = "ÁÉÍÓÚÀÈÄËÏÖÜÂÊÔÇÑáéíóúàèäëïöüâêôçñ"


class FontLibraryError(ValueError):
    """Manifest font tidak valid."""


def slug(text: str) -> str:
    return re.sub(r"[^a-z0-9]+", "-", text.lower()).strip("-")


def sha256_file(path: Path) -> str:
    return hashlib.sha256(path.read_bytes()).hexdigest()


# ---------------------------------------------------------------- tabel OpenType


def _tables(data: bytes) -> dict[bytes, tuple[int, int]]:
    if len(data) < 12:
        raise FontLibraryError("berkas font terlalu pendek")
    tag = data[:4]
    if tag not in (b"\x00\x01\x00\x00", b"OTTO", b"true"):
        raise FontLibraryError("bukan berkas TrueType/OpenType")
    (count,) = struct.unpack(">H", data[4:6])
    out: dict[bytes, tuple[int, int]] = {}
    for i in range(count):
        rec = data[12 + 16 * i : 28 + 16 * i]
        if len(rec) < 16:
            raise FontLibraryError("direktori tabel terpotong")
        name, _checksum, offset, length = struct.unpack(">4sIII", rec)
        out[name] = (offset, length)
    return out


def name_record(data: bytes, name_id: int) -> str | None:
    """String tabel `name` (Windows/Unicode, bahasa Inggris AS diutamakan)."""
    tables = _tables(data)
    if b"name" not in tables:
        return None
    base, _ = tables[b"name"]
    _fmt, count, string_offset = struct.unpack(">HHH", data[base : base + 6])
    best: tuple[int, str] | None = None
    for i in range(count):
        platform, encoding, language, nid, length, offset = struct.unpack(
            ">HHHHHH", data[base + 6 + 12 * i : base + 18 + 12 * i]
        )
        if nid != name_id:
            continue
        raw = data[base + string_offset + offset : base + string_offset + offset + length]
        if platform == 3 and encoding in (0, 1, 10):
            text = raw.decode("utf-16-be", errors="replace")
            rank = 0 if language == 0x409 else 1
        elif platform == 1 and encoding == 0:
            text = raw.decode("latin-1")
            rank = 2
        elif platform == 0:
            text = raw.decode("utf-16-be", errors="replace")
            rank = 3
        else:
            continue
        if best is None or rank < best[0]:
            best = (rank, text.strip())
    return best[1] if best else None


def has_glyphs(path: Path, text: str) -> bool:
    """Semua karakter `text` punya glif (cmap) di font."""
    import uharfbuzz

    hb: Any = uharfbuzz  # modul terkompilasi tanpa stub tipe
    font = hb.Font(hb.Face(hb.Blob.from_file_path(str(path))))
    return all(font.get_nominal_glyph(ord(c)) for c in text)


# ---------------------------------------------------------------- manifest


def load_manifest(fonts_dir: Path) -> dict[str, Any]:
    return json.loads((fonts_dir / "manifest.json").read_text(encoding="utf-8"))


def validate(manifest: dict[str, Any], fonts_dir: Path, *, check_files: bool = True) -> list[str]:
    """Daftar masalah (kosong = valid): lisensi di luar daftar izin, berkas/lisensi hilang, SHA berbeda,
    id ganda, padanan PRD yang belum ada, berkas font yang tidak tercatat."""
    problems: list[str] = []
    fonts: list[dict[str, Any]] = manifest.get("fonts", [])
    ids: set[str] = set()
    listed: set[str] = set()
    for f in fonts:
        fid = str(f.get("id", ""))
        if not ID_PATTERN.match(fid) or len(fid) > 80:
            problems.append(f"id tidak valid: {fid!r}")
        if fid in ids:
            problems.append(f"id ganda: {fid}")
        ids.add(fid)
        if f.get("license") not in ALLOWED_LICENSES:
            problems.append(f"{fid}: lisensi {f.get('license')!r} di luar daftar izin")
        if f.get("category") not in CATEGORIES:
            problems.append(f"{fid}: kategori {f.get('category')!r} tidak dikenal")
        for key in ("family", "style", "version", "designer", "source_url"):
            if not f.get(key):
                problems.append(f"{fid}: {key} kosong")
        weight = f.get("weight")
        if not isinstance(weight, int) or not 1 <= weight <= 1000:
            problems.append(f"{fid}: weight tidak valid")
        for key in ("file", "license_file"):
            rel = str(f.get(key, ""))
            if not rel or ".." in Path(rel).parts or Path(rel).is_absolute():
                problems.append(f"{fid}: path {key} tidak aman")
                continue
            if check_files and not (fonts_dir / rel).is_file():
                problems.append(f"{fid}: berkas {rel} tidak ada")
        file = str(f.get("file", ""))
        listed.add(file)
        if not file.startswith("files/") or not file.endswith(FONT_SUFFIXES):
            problems.append(f"{fid}: berkas font harus .ttf/.otf di files/")
        if check_files and (fonts_dir / file).is_file() and sha256_file(fonts_dir / file) != f.get("sha256"):
            problems.append(f"{fid}: SHA-256 berkas tidak cocok dengan manifest")

    aliases: dict[str, list[str]] = manifest.get("aliases", {})
    for name in REQUIRED_ALIASES:
        if not aliases.get(name):
            problems.append(f"padanan untuk {name} belum ada")
    for name, targets in aliases.items():
        for target in targets:
            if target not in ids:
                problems.append(f"padanan {name} merujuk font tak dikenal: {target}")

    if check_files and (fonts_dir / "files").is_dir():
        for path in sorted((fonts_dir / "files").rglob("*")):
            if path.is_file():
                rel = path.relative_to(fonts_dir).as_posix()
                if rel not in listed:
                    problems.append(f"berkas tanpa entri manifest: {rel}")
    return problems


def _cell(text: object) -> str:
    return str(text).replace("|", "\\|").replace("\n", " ").strip()


def render_licenses(manifest: dict[str, Any]) -> str:
    """Isi `fonts/LICENSES.md` yang dihasilkan dari manifest (dibandingkan persis oleh test CI)."""
    source = manifest["source"]
    fonts: list[dict[str, Any]] = manifest["fonts"]
    families: dict[str, list[dict[str, Any]]] = {}
    for f in fonts:
        families.setdefault(f["family"], []).append(f)
    counts = {lic: sum(1 for f in fonts if f["license"] == lic) for lic in ALLOWED_LICENSES}
    lines = [
        "# Lisensi font",
        "",
        "> Berkas ini dihasilkan dari `fonts/manifest.json` oleh "
        "`uv run --directory vision python -m menimpa_vision.tools.build_fonts`; jangan disunting manual.",
        "",
        f"{len(fonts)} berkas font dari {len(families)} keluarga, semuanya dari "
        f"[google/fonts]({source['repository']}) commit `{source['commit']}`. "
        "Teks lisensi lengkap tiap keluarga ada di `fonts/licenses/<keluarga>/`.",
        "",
        "| Lisensi | Berkas font |",
        "|---|---|",
    ]
    lines += [f"| {ALLOWED_LICENSES[lic]} (`{lic}`) | {n} |" for lic, n in counts.items() if n]
    lines += ["", "## Padanan font populer", "", "| Font populer | Padanan (id) |", "|---|---|"]
    for name, targets in manifest["aliases"].items():
        lines.append(f"| {_cell(name)} | {', '.join(f'`{t}`' for t in targets)} |")
    lines += [
        "",
        "## Daftar font",
        "",
        "| Id | Keluarga | Gaya | Versi | Lisensi | Perancang | Sumber | Berkas lisensi |",
        "|---|---|---|---|---|---|---|---|",
    ]
    for family in sorted(families, key=str.lower):
        for f in families[family]:
            lines.append(
                "| "
                + " | ".join(
                    [
                        f"`{f['id']}`",
                        _cell(f["family"]),
                        _cell(f["style"]),
                        _cell(f["version"]),
                        f"`{f['license']}`",
                        _cell(f["designer"]),
                        f"[{_cell(f['source_path'])}]({f['source_url']})",
                        f"`{f['license_file']}`",
                    ]
                )
                + " |"
            )
    return "\n".join(lines) + "\n"


def alias_map(fonts: Sequence[dict[str, Any]]) -> dict[str, list[str]]:
    """{"Impact": ["anton-regular", ...]}: satu id per keluarga (gaya Regular bila ada), urut manifest."""
    out: dict[str, list[str]] = {}
    seen: set[tuple[str, str]] = set()
    by_family: dict[str, list[dict[str, Any]]] = {}
    for f in fonts:
        by_family.setdefault(f["family"], []).append(f)
    for f in fonts:
        for name in f.get("alias_of", []):
            if (name, f["family"]) in seen:
                continue
            seen.add((name, f["family"]))
            family = by_family[f["family"]]
            regular = next((x for x in family if x["style"] == "Regular"), family[0])
            out.setdefault(name, []).append(regular["id"])
    return out


def total_bytes(fonts: Iterable[dict[str, Any]]) -> int:
    return sum(int(f.get("bytes", 0)) for f in fonts)
