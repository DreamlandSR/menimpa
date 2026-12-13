"""Bangun pustaka font bundel `fonts/` dari `fonts/sources.json` (T-19).

Untuk tiap keluarga di sources.json: baca METADATA.pb google/fonts pada commit yang dipatok, pilih berkas gaya
yang diminta, unduh berkas font + teks lisensinya, lalu tulis `fonts/files/<keluarga>/<id>.ttf`,
`fonts/licenses/<keluarga>/<berkas lisensi>`, `fonts/manifest.json`, dan `fonts/LICENSES.md`. Berkas lama yang
tidak lagi tercatat dihapus. Hanya OFL-1.1/Apache-2.0/UFL-1.0 yang diterima; selainnya membuat build gagal.

Pemakaian (dari folder vision/):
    uv run python -m menimpa_vision.tools.build_fonts               # bangun/ perbarui fonts/
    uv run python -m menimpa_vision.tools.build_fonts --check       # validasi tanpa jaringan
Unduhan disimpan di cache (`--cache`, bawaan: folder sementara sistem) agar build ulang tidak mengunduh lagi.
"""

from __future__ import annotations

import argparse
import hashlib
import json
import re
import shutil
import sys
import tempfile
import urllib.parse
import urllib.request
from collections.abc import Sequence
from dataclasses import dataclass, field
from pathlib import Path
from typing import Any

from menimpa_vision.core.font_library import (
    ALLOWED_LICENSES,
    EXTENDED_LATIN,
    MANIFEST_VERSION,
    alias_map,
    has_glyphs,
    load_manifest,
    name_record,
    render_licenses,
    slug,
    total_bytes,
    validate,
)

ROOT = Path(__file__).resolve().parents[3]
FONTS_DIR = ROOT / "fonts"
USER_AGENT = "menimpa-font-builder/1"

LICENSE_IDS = {"OFL": "OFL-1.1", "APACHE2": "Apache-2.0", "UFL": "UFL-1.0"}
LICENSE_FILES = {"OFL-1.1": "OFL.txt", "Apache-2.0": "LICENSE.txt", "UFL-1.0": "UFL.txt"}
CATEGORY_IDS = {
    "SANS_SERIF": "sans",
    "SERIF": "serif",
    "DISPLAY": "display",
    "HANDWRITING": "handwriting",
    "MONOSPACE": "mono",
}
TEXT_CATEGORIES = ("sans", "serif", "mono")
WEIGHT_NAMES = {
    100: "Thin",
    200: "ExtraLight",
    300: "Light",
    400: "Regular",
    500: "Medium",
    600: "SemiBold",
    700: "Bold",
    800: "ExtraBold",
    900: "Black",
}


# ---------------------------------------------------------------- METADATA.pb (textproto)


@dataclass
class FontFile:
    filename: str
    style: str  # "Regular", "Bold Italic", ...
    weight: int
    italic: bool
    variable: bool
    copyright: str


@dataclass
class Family:
    name: str
    designer: str
    license: str
    category: str
    files: list[FontFile] = field(default_factory=list)
    axes: dict[str, list[float]] = field(default_factory=dict)


def _field(block: str, key: str) -> str | None:
    m = re.search(rf'^\s*{key}:\s*"((?:[^"\\]|\\.)*)"', block, re.M)
    return (
        bytes(m.group(1), "utf-8").decode("unicode_escape").encode("latin-1").decode("utf-8") if m else None
    )


def _blocks(text: str, name: str) -> list[str]:
    """Isi blok `name { ... }` tingkat atas (tanpa blok bersarang di dalamnya)."""
    out: list[str] = []
    for m in re.finditer(rf"^{name} \{{\n(.*?)^\}}", text, re.M | re.S):
        out.append(m.group(1))
    return out


def style_name(weight: int, italic: bool) -> str:
    base = WEIGHT_NAMES.get(weight, str(weight))
    if italic:
        return "Italic" if base == "Regular" else f"{base} Italic"
    return base


def parse_metadata(text: str) -> Family:
    license_raw = _field(text, "license") or ""
    if license_raw not in LICENSE_IDS:
        raise ValueError(f"lisensi {license_raw!r} tidak diizinkan")
    category = CATEGORY_IDS.get(_field(text, "category") or "", "")
    if not category:
        raise ValueError("kategori tidak dikenal")
    fam = Family(
        name=_field(text, "name") or "",
        designer=_field(text, "designer") or "",
        license=LICENSE_IDS[license_raw],
        category=category,
    )
    seen: dict[str, FontFile] = {}
    for block in _blocks(text, "fonts"):
        filename = _field(block, "filename") or ""
        weight = int(re.search(r"^\s*weight:\s*(\d+)", block, re.M).group(1))  # type: ignore[union-attr]
        italic = (_field(block, "style") or "normal") == "italic"
        variable = "[" in filename
        prev = seen.get(filename)
        # Font variabel: satu berkas untuk banyak bobot; ambil entri 400 bila ada.
        if prev is not None and (not variable or prev.weight == 400):
            continue
        seen[filename] = FontFile(
            filename,
            style_name(400 if variable else weight, italic),
            weight,
            italic,
            variable,
            _field(block, "copyright") or "",
        )
    fam.files = list(seen.values())
    for block in _blocks(text, "axes"):
        tag = _field(block, "tag") or ""
        lo = float(re.search(r"min_value:\s*([\d.]+)", block).group(1))  # type: ignore[union-attr]
        hi = float(re.search(r"max_value:\s*([\d.]+)", block).group(1))  # type: ignore[union-attr]
        fam.axes[tag] = [lo, hi]
    lo, hi = fam.axes.get("wght", [400.0, 400.0])
    for f in fam.files:
        if f.variable:  # bobot bawaan berkas variabel = 400, dijepit ke rentang sumbu
            f.weight = round(min(max(400.0, lo), hi))
    return fam


def select(fam: Family, wanted: Sequence[str]) -> list[FontFile]:
    """Berkas untuk gaya `wanted` (urut permintaan); font variabel: gaya tegak/miring = berkasnya."""
    picked: list[FontFile] = []
    for style in wanted:
        italic = "Italic" in style
        for f in fam.files:
            match = (f.variable and f.italic == italic and style in ("Regular", "Italic")) or (
                not f.variable and f.style == style
            )
            if match and f not in picked:
                picked.append(f)
    return picked or fam.files[:1]


# ---------------------------------------------------------------- unduh


def fetch(url: str, cache: Path) -> bytes:
    key = hashlib.sha256(url.encode()).hexdigest()[:32]
    path = cache / key
    if path.is_file():
        return path.read_bytes()
    req = urllib.request.Request(url, headers={"User-Agent": USER_AGENT})  # noqa: S310 - URL https tetap
    with urllib.request.urlopen(req, timeout=60) as resp:  # noqa: S310
        data = resp.read()
    cache.mkdir(parents=True, exist_ok=True)
    path.write_bytes(data)
    return data


def build(sources: dict[str, Any], fonts_dir: Path, cache: Path) -> dict[str, Any]:
    repo = sources["repository"].rstrip("/")
    commit = sources["commit"]
    raw = repo.replace("https://github.com/", "https://raw.githubusercontent.com/") + f"/{commit}"
    entries: list[dict[str, Any]] = []
    written: set[Path] = set()
    for spec in sources["families"]:
        path = spec["path"]
        fam = parse_metadata(fetch(f"{raw}/{path}/METADATA.pb", cache).decode("utf-8"))
        category = spec.get("category", fam.category)
        wanted = spec.get("styles") or (
            sources["text_styles"] if category in TEXT_CATEGORIES else ["Regular"]
        )
        family_slug = slug(fam.name)
        lic_name = LICENSE_FILES[fam.license]
        lic_rel = f"licenses/{family_slug}/{lic_name}"
        lic_path = fonts_dir / lic_rel
        lic_path.parent.mkdir(parents=True, exist_ok=True)
        lic_path.write_bytes(fetch(f"{raw}/{path}/{lic_name}", cache))
        written.add(lic_path)
        for f in select(fam, wanted):
            data = fetch(f"{raw}/{path}/{urllib.parse.quote(f.filename)}", cache)
            fid = f"{family_slug}-{slug(f.style)}"
            ext = Path(f.filename).suffix.lower()
            rel = f"files/{family_slug}/{fid}{ext}"
            target = fonts_dir / rel
            target.parent.mkdir(parents=True, exist_ok=True)
            target.write_bytes(data)
            written.add(target)
            version = name_record(data, 5) or ""
            version = re.sub(r"^Version\s+", "", version).split(";")[0].strip()
            entries.append(
                {
                    "id": fid,
                    "family": fam.name,
                    "style": f.style,
                    "weight": f.weight,
                    "italic": f.italic,
                    "category": category,
                    "file": rel,
                    "sha256": hashlib.sha256(data).hexdigest(),
                    "bytes": len(data),
                    "axes": fam.axes if f.variable else None,
                    "latin_ext": has_glyphs(target, EXTENDED_LATIN),
                    "license": fam.license,
                    "license_file": lic_rel,
                    "version": version or "tidak diketahui",
                    "designer": fam.designer,
                    "copyright": f.copyright,
                    "source_path": path,
                    "source_url": f"{repo}/tree/{commit}/{path}",
                    "alias_of": list(spec.get("alias_of", [])),
                }
            )
        print(
            f"  {fam.name:<28} {fam.license:<10} {category:<12} {len(select(fam, wanted))} berkas", flush=True
        )

    for folder in ("files", "licenses"):
        for p in sorted((fonts_dir / folder).rglob("*"), reverse=True):
            if p.is_file() and p not in written:
                p.unlink()
            elif p.is_dir() and not any(p.iterdir()):
                p.rmdir()

    return {
        "version": MANIFEST_VERSION,
        "source": {"repository": repo, "commit": commit},
        "licenses_allowed": list(ALLOWED_LICENSES),
        "aliases": alias_map(entries),
        "fonts": entries,
    }


def write(manifest: dict[str, Any], fonts_dir: Path) -> None:
    (fonts_dir / "manifest.json").write_text(
        json.dumps(manifest, ensure_ascii=False, indent=2) + "\n", encoding="utf-8", newline="\n"
    )
    (fonts_dir / "LICENSES.md").write_text(render_licenses(manifest), encoding="utf-8", newline="\n")


def main(argv: Sequence[str] | None = None) -> int:
    parser = argparse.ArgumentParser(
        description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter
    )
    parser.add_argument("--fonts-dir", type=Path, default=FONTS_DIR)
    parser.add_argument("--cache", type=Path, default=Path(tempfile.gettempdir()) / "menimpa-font-cache")
    parser.add_argument("--check", action="store_true", help="validasi manifest & berkas tanpa jaringan")
    parser.add_argument("--clear-cache", action="store_true")
    args = parser.parse_args(argv)

    if args.check:
        manifest = load_manifest(args.fonts_dir)
        problems = validate(manifest, args.fonts_dir)
        if (args.fonts_dir / "LICENSES.md").read_text(encoding="utf-8") != render_licenses(manifest):
            problems.append("LICENSES.md tidak sesuai manifest (jalankan build ulang)")
        print("Pustaka font valid." if not problems else "Masalah:\n  " + "\n  ".join(problems))
        return 1 if problems else 0

    if args.clear_cache:
        shutil.rmtree(args.cache, ignore_errors=True)
    sources = json.loads((args.fonts_dir / "sources.json").read_text(encoding="utf-8"))
    manifest = build(sources, args.fonts_dir, args.cache)
    problems = validate(manifest, args.fonts_dir)
    if problems:
        print("Manifest tidak valid:\n  " + "\n  ".join(problems), file=sys.stderr)
        return 1
    write(manifest, args.fonts_dir)
    mb = total_bytes(manifest["fonts"]) / 1024 / 1024
    print(
        f"{len(manifest['fonts'])} font, {len(manifest['aliases'])} padanan, {mb:.1f} MB "
        "-> fonts/manifest.json"
    )
    return 0


if __name__ == "__main__":
    sys.exit(main())
