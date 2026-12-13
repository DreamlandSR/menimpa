"""Pustaka font bundel (T-19): CI gagal bila ada font tanpa berkas/lisensi/entri atau lisensi di luar izin."""

from __future__ import annotations

import copy
import json
import shutil
from pathlib import Path
from typing import Any

import pytest

from menimpa_vision.core.font_library import (
    ALLOWED_LICENSES,
    BASIC_LATIN,
    CATEGORIES,
    REQUIRED_ALIASES,
    FontLibraryError,
    alias_map,
    has_glyphs,
    load_manifest,
    name_record,
    render_licenses,
    total_bytes,
    validate,
)
from menimpa_vision.tools.build_fonts import parse_metadata, select, style_name

FONTS = Path(__file__).resolve().parents[2] / "fonts"


@pytest.fixture(scope="module")
def manifest() -> dict[str, Any]:
    return load_manifest(FONTS)


# ---------------------------------------------------------------- pustaka di repo


def test_pustaka_di_repo_valid(manifest: dict[str, Any]) -> None:
    assert validate(manifest, FONTS) == []


def test_licenses_md_sama_dengan_hasil_dari_manifest(manifest: dict[str, Any]) -> None:
    assert (FONTS / "LICENSES.md").read_text(encoding="utf-8") == render_licenses(manifest)


def test_jumlah_kategori_lisensi_dan_ukuran(manifest: dict[str, Any]) -> None:
    fonts = manifest["fonts"]
    assert 180 <= len(fonts) <= 260
    assert {f["category"] for f in fonts} == set(CATEGORIES)
    assert {f["license"] for f in fonts} <= set(ALLOWED_LICENSES)
    assert total_bytes(fonts) < 70 * 1024 * 1024  # ARSITEKTUR D6: sekitar 40-60 MB


def test_padanan_prd_ada_dan_merujuk_font_reguler(manifest: dict[str, Any]) -> None:
    ids = {f["id"]: f for f in manifest["fonts"]}
    for name in REQUIRED_ALIASES:
        assert manifest["aliases"][name], name
    assert manifest["aliases"]["Impact"][0] == "anton-regular"
    assert "bebas-neue-regular" in manifest["aliases"]["Bebas"]
    for targets in manifest["aliases"].values():
        assert all(ids[t]["style"] == "Regular" for t in targets)


def test_semua_font_punya_huruf_latin_dasar(manifest: dict[str, Any]) -> None:
    missing = [f["id"] for f in manifest["fonts"] if not has_glyphs(FONTS / f["file"], BASIC_LATIN)]
    assert missing == []


def test_setiap_keluarga_punya_teks_lisensi(manifest: dict[str, Any]) -> None:
    for f in manifest["fonts"]:
        text = (FONTS / f["license_file"]).read_text(encoding="utf-8", errors="replace")
        marker = {
            "OFL-1.1": "SIL OPEN FONT LICENSE",
            "Apache-2.0": "Apache License",
            "UFL-1.0": "UBUNTU FONT",
        }
        assert marker[f["license"]].lower() in text.lower(), f["id"]


# ---------------------------------------------------------------- validasi (salinan kecil di tmp)


@pytest.fixture
def mini(tmp_path: Path, manifest: dict[str, Any]) -> tuple[dict[str, Any], Path]:
    """Pustaka kecil: dua font (Anton & Tinos) + padanan wajib menunjuk keduanya."""
    picked = [copy.deepcopy(f) for f in manifest["fonts"] if f["id"] in ("anton-regular", "tinos-regular")]
    for f in picked:
        for key in ("file", "license_file"):
            (tmp_path / f[key]).parent.mkdir(parents=True, exist_ok=True)
            shutil.copyfile(FONTS / f[key], tmp_path / f[key])
    mini = {**manifest, "fonts": picked, "aliases": {n: ["anton-regular"] for n in REQUIRED_ALIASES}}
    assert validate(mini, tmp_path) == []
    return mini, tmp_path


@pytest.mark.parametrize(
    ("change", "problem"),
    [
        (lambda m, d: m["fonts"][0].update(license="Proprietary"), "di luar daftar izin"),
        (lambda m, d: m["fonts"][0].update(license="Bitstream-Vera"), "di luar daftar izin"),
        (lambda m, d: (d / m["fonts"][0]["file"]).unlink(), "tidak ada"),
        (lambda m, d: (d / m["fonts"][0]["license_file"]).unlink(), "tidak ada"),
        (lambda m, d: m["fonts"][0].update(sha256="0" * 64), "SHA-256"),
        (lambda m, d: m["fonts"][0].update(file="../../rahasia.ttf"), "tidak aman"),
        (lambda m, d: m["fonts"][1].update(id=m["fonts"][0]["id"]), "id ganda"),
        (lambda m, d: m["fonts"][0].update(id="Anton Regular"), "id tidak valid"),
        (lambda m, d: m["fonts"][0].update(category="fancy"), "kategori"),
        (lambda m, d: m["fonts"][0].update(version=""), "version kosong"),
        (lambda m, d: m["aliases"].pop("Impact"), "padanan untuk Impact"),
        (lambda m, d: m["aliases"].update(Impact=["tidak-ada"]), "font tak dikenal"),
        (lambda m, d: (d / "files" / "liar.ttf").write_bytes(b"x"), "berkas tanpa entri manifest"),
    ],
)
def test_validasi_menolak_pustaka_yang_salah(
    mini: tuple[dict[str, Any], Path], change: Any, problem: str
) -> None:
    m, d = mini
    change(m, d)
    assert any(problem in p for p in validate(m, d))


# ---------------------------------------------------------------- metadata & berkas font


def test_versi_dibaca_dari_tabel_name() -> None:
    data = (FONTS / "files" / "anton" / "anton-regular.ttf").read_bytes()
    assert name_record(data, 1) == "Anton"
    assert (name_record(data, 5) or "").startswith("Version 2.")
    with pytest.raises(FontLibraryError):
        name_record(b"bukan font sama sekali", 5)


METADATA = """name: "Contoh"
designer: "Perancang \\"A\\""
license: "OFL"
category: "SANS_SERIF"
fonts {
  name: "Contoh"
  style: "normal"
  weight: 100
  filename: "Contoh[wght].ttf"
  copyright: "Hak cipta"
}
fonts {
  name: "Contoh"
  style: "normal"
  weight: 400
  filename: "Contoh[wght].ttf"
}
fonts {
  name: "Contoh"
  style: "italic"
  weight: 400
  filename: "Contoh-Italic[wght].ttf"
}
axes {
  tag: "wght"
  min_value: 100.0
  max_value: 900.0
}
"""


def test_parse_metadata_font_variabel() -> None:
    fam = parse_metadata(METADATA)
    assert (fam.name, fam.designer, fam.license, fam.category) == (
        "Contoh",
        'Perancang "A"',
        "OFL-1.1",
        "sans",
    )
    assert [(f.filename, f.style, f.weight, f.variable) for f in fam.files] == [
        ("Contoh[wght].ttf", "Regular", 400, True),
        ("Contoh-Italic[wght].ttf", "Italic", 400, True),
    ]
    assert fam.axes == {"wght": [100.0, 900.0]}
    picked = select(fam, ["Regular", "Italic", "Bold", "Bold Italic"])
    assert [f.filename for f in picked] == ["Contoh[wght].ttf", "Contoh-Italic[wght].ttf"]


def test_parse_metadata_menolak_lisensi_lain() -> None:
    with pytest.raises(ValueError, match="tidak diizinkan"):
        parse_metadata(METADATA.replace('license: "OFL"', 'license: "PROPRIETARY"'))


def test_nama_gaya_dan_pilihan_statis() -> None:
    assert style_name(400, False) == "Regular"
    assert style_name(400, True) == "Italic"
    assert style_name(700, True) == "Bold Italic"
    assert style_name(900, False) == "Black"
    static = (
        METADATA.replace(
            'filename: "Contoh[wght].ttf"\n  copyright', 'filename: "Contoh-Thin.ttf"\n  copyright'
        )
        .replace("Contoh[wght]", "Contoh-Regular")
        .replace("Contoh-Italic[wght]", "Contoh-BoldItalic")
        .replace('style: "italic"\n  weight: 400', 'style: "italic"\n  weight: 700')
    )
    fam = parse_metadata(static)
    assert [f.style for f in select(fam, ["Bold Italic", "Regular"])] == ["Bold Italic", "Regular"]


def test_peta_padanan_satu_id_per_keluarga() -> None:
    fonts = [
        {"id": "a-bold", "family": "A", "style": "Bold", "alias_of": ["Impact"]},
        {"id": "a-regular", "family": "A", "style": "Regular", "alias_of": ["Impact"]},
        {"id": "b-regular", "family": "B", "style": "Regular", "alias_of": ["Impact", "Arial"]},
    ]
    assert alias_map(fonts) == {"Impact": ["a-regular", "b-regular"], "Arial": ["b-regular"]}


def test_sources_json_hanya_dari_commit_terpatok() -> None:
    sources = json.loads((FONTS / "sources.json").read_text(encoding="utf-8"))
    assert len(sources["commit"]) == 40
    assert all(f["path"].split("/")[0] in ("ofl", "apache", "ufl") for f in sources["families"])
