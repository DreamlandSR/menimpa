"""Test set uji kualitas & benchmark T-18 (tanpa model ONNX, tanpa unduh font)."""

from __future__ import annotations

import importlib.util
import sys
from pathlib import Path
from types import ModuleType
from typing import Any

import numpy as np
import pytest
from PIL import ImageFont

QA_DIR = Path(__file__).resolve().parent.parent / "qa"


def _load(name: str) -> ModuleType:
    if name in sys.modules:
        return sys.modules[name]
    sys.path.insert(0, str(QA_DIR))
    spec = importlib.util.spec_from_file_location(name, QA_DIR / f"{name}.py")
    assert spec is not None and spec.loader is not None
    module = importlib.util.module_from_spec(spec)
    sys.modules[name] = module
    spec.loader.exec_module(module)
    return module


qaset: Any = _load("make_qa_set")
bench: Any = _load("run_benchmark")


def default_font(_name: str, size: int) -> Any:
    return ImageFont.load_default(size)


# ---------------------------------------------------------------- manifest yang di-commit


def test_manifest_di_repo_valid_dan_mencakup_8_kategori() -> None:
    manifest = qaset.load_manifest()
    assert qaset.validate_manifest(manifest) == []
    generated = [e for e in manifest["images"] if e["source"] == "generated"]
    assert 28 <= len(generated) <= 40
    for key in qaset.CATEGORIES:
        assert sum(1 for e in generated if e["category"] == key) >= 3, key
    # Gambar sintetis berkunci: latar asli + masker teks diketahui.
    assert all(e["key"]["clean"].endswith(".clean.png") and e["key"]["text_mask"] for e in generated)


def test_manifest_poligon_di_dalam_gambar_dan_teks_terisi() -> None:
    for e in qaset.load_manifest()["images"]:
        if e["source"] != "generated":
            continue
        assert e["lines"], e["id"]
        for line in e["lines"]:
            xs = [p[0] for p in line["polygon"]]
            ys = [p[1] for p in line["polygon"]]
            assert min(xs) >= -2 and max(xs) <= e["width"] + 2, e["id"]
            assert min(ys) >= -2 and max(ys) <= e["height"] + 2, e["id"]


def test_manifest_sesuai_spesifikasi_generator() -> None:
    images = {e["id"]: e for e in qaset.load_manifest()["images"]}
    for spec in qaset.SPECS:
        entry = images[spec.id]
        assert entry["category"] == spec.category
        assert [line["text"] for line in entry["lines"]] == [t.text for t in spec.lines]
        assert (entry["width"], entry["height"]) == spec.size
        assert entry["file"].endswith(".jpg" if spec.jpeg else ".png")


def test_berkas_set_uji_tidak_di_commit() -> None:
    ignore = (QA_DIR.parent.parent / ".gitignore").read_text(encoding="utf-8").splitlines()
    assert "/qa-set/generated/" in ignore
    assert "/qa-set/local/" in ignore
    local = [e for e in qaset.load_manifest()["images"] if e["source"] == "local"]
    assert local and all(e["file"].startswith("local/") for e in local)
    assert all("lokal saja" in e["license"] for e in local)


@pytest.mark.parametrize(
    ("change", "problem"),
    [
        (lambda e: e.update(license=""), "lisensi kosong"),
        (lambda e: e.update(file="../rahasia.png"), "path berkas tidak aman"),
        (lambda e: e.update(category="lain"), "kategori tidak dikenal"),
        (lambda e: e.update(source="internet"), "source harus"),
        (lambda e: e.update(file="foto.png"), "harus di generated/"),
        (lambda e: e["lines"][0].update(polygon=[[0, 0]]), "poligon harus 4 titik"),
    ],
)
def test_validasi_manifest_menolak_entri_buruk(change: Any, problem: str) -> None:
    manifest = qaset.load_manifest()
    change(manifest["images"][0])
    assert any(problem in p for p in qaset.validate_manifest(manifest))


def test_validasi_manifest_menolak_kategori_kosong() -> None:
    manifest = qaset.load_manifest()
    manifest["images"] = [e for e in manifest["images"] if e["category"] != "wajah"]
    assert any("kategori tanpa gambar" in p for p in qaset.validate_manifest(manifest))


# ---------------------------------------------------------------- generator


def _small(**kw: Any) -> Any:
    base: dict[str, Any] = {
        "id": "uji",
        "category": "latar_polos",
        "description": "uji",
        "size": (320, 180),
        "background": "gradient",
        "lines": (qaset.TextSpec("HALO DUNIA", (0.5, 0.5), 0.2, stroke=0.06),),
        "seed": 7,
    }
    base.update(kw)
    return qaset.Spec(**base)


def test_render_deterministik_dan_berkunci() -> None:
    a = qaset.render(_small(), default_font)
    b = qaset.render(_small(), default_font)
    assert a.encoded == b.encoded
    assert np.array_equal(a.clean, b.clean)
    assert a.text_mask.any()
    # Di luar masker teks, gambar = latar asli.
    outside = a.text_mask == 0
    assert np.abs(a.image.astype(int) - a.clean.astype(int))[outside].max() <= 0.03 * 255 + 1
    # Masker teks berada di dalam poligon baris.
    ys, xs = np.nonzero(a.text_mask)
    poly = np.asarray(a.lines[0]["polygon"])
    assert xs.min() >= poly[:, 0].min() - 2 and xs.max() <= poly[:, 0].max() + 2
    assert ys.min() >= poly[:, 1].min() - 2 and ys.max() <= poly[:, 1].max() + 2


def test_render_miring_memutar_poligon() -> None:
    lurus = qaset.render(_small(), default_font).lines[0]["polygon"]
    miring = qaset.render(
        _small(lines=(qaset.TextSpec("HALO DUNIA", (0.5, 0.5), 0.2, angle=20),)), default_font
    ).lines[0]["polygon"]
    assert lurus[0][1] == pytest.approx(lurus[1][1], abs=0.5)
    assert miring[1][1] < miring[0][1] - 5  # sudut kanan atas lebih tinggi (berlawanan jarum jam)


def test_render_resolusi_rendah_dan_jpeg() -> None:
    r = qaset.render(_small(scale=0.5, jpeg=(20,)), default_font)
    assert r.ext == ".jpg" and r.encoded[:2] == b"\xff\xd8"
    assert r.image.shape == (180, 320, 3) and r.clean.shape == (180, 320, 3)
    assert r.text_mask.shape == (180, 320)
    xs = [p[0] for p in r.lines[0]["polygon"]]
    assert max(xs) <= 322


def test_semua_latar_menghasilkan_gambar_valid() -> None:
    rng = np.random.default_rng(1)
    for name, fn in qaset.BACKGROUNDS.items():
        img = fn(rng, 60, 100)
        assert img.shape == (60, 100, 3), name
        assert np.isfinite(img).all(), name


def test_periksa_sha_melaporkan_berkas_hilang(tmp_path: Path) -> None:
    rendered = qaset.render(_small(), default_font)
    spec = _small()
    qaset.write_outputs(spec, rendered, tmp_path / "generated")
    entry = qaset.entry_for(spec, rendered)
    manifest = {"images": [entry]}
    assert qaset.check(manifest, tmp_path) == []
    (tmp_path / "generated" / "uji.clean.png").unlink()
    assert qaset.check(manifest, tmp_path) == ["generated/uji.clean.png"]


# ---------------------------------------------------------------- pencocokan baris (K5)

BOX = [(10.0, 10.0), (110.0, 10.0), (110.0, 40.0), (10.0, 40.0)]


def test_baris_terdeteksi_walau_terpecah_dua() -> None:
    left = [(10.0, 10.0), (58.0, 10.0), (58.0, 40.0), (10.0, 40.0)]
    right = [(62.0, 10.0), (110.0, 10.0), (110.0, 40.0), (62.0, 40.0)]
    lines, false_pos = bench.match_lines(
        [{"text": "HALO DUNIA", "polygon": BOX}], [(right, "DUNIA"), (left, "HALO")], (60, 200)
    )
    assert lines[0].found and lines[0].coverage > 0.9
    assert lines[0].detected_text == "HALO DUNIA" and lines[0].similarity == 1.0
    assert false_pos == 0


def test_baris_terlewat_dan_deteksi_palsu() -> None:
    small = [(10.0, 10.0), (40.0, 10.0), (40.0, 40.0), (10.0, 40.0)]
    elsewhere = [(150.0, 5.0), (190.0, 5.0), (190.0, 20.0), (150.0, 5.0)]
    lines, false_pos = bench.match_lines(
        [{"text": "HALO DUNIA", "polygon": BOX}], [(small, "HA"), (elsewhere, "XX")], (60, 200)
    )
    assert not lines[0].found and lines[0].coverage < 0.5
    assert false_pos == 1


def test_baris_tanpa_poligon_dicocokkan_lewat_teks() -> None:
    lines, false_pos = bench.match_lines(
        [{"text": "Saya ketika gajian"}, {"text": "TIDAK ADA"}],
        [(BOX, "SAYA KETIKA GAJIAN!"), (BOX, "lain")],
        (60, 200),
    )
    assert lines[0].found and lines[0].coverage is None
    assert not lines[1].found
    assert false_pos == 0  # tidak dihitung tanpa poligon acuan


# ---------------------------------------------------------------- metrik


def test_metrik_hapus_dan_masker() -> None:
    clean = np.full((20, 20, 3), 100, np.uint8)
    truth = np.zeros((20, 20), np.uint8)
    truth[8:12, 8:12] = 255
    assert bench.erase_metrics(clean, clean, truth) == {"mae": 0.0, "residual": 0.0, "psnr": 99.0}
    dirty = clean.copy()
    dirty[8:12, 8:12] = 255
    m = bench.erase_metrics(dirty, clean, truth, grow=0)
    assert m["mae"] == 155.0 and m["residual"] == 1.0
    pred = np.zeros_like(truth)
    pred[8:12, 8:10] = 255
    assert bench.mask_metrics(pred, truth) == {"recall": 0.5, "ratio": 0.5}


def test_teks_dinormalisasi_sebelum_dibandingkan() -> None:
    assert bench.similarity("Halo,  dunia!", "HALO DUNIA") == 1.0
    assert bench.similarity("ÉNAK", "énak") == 1.0
    assert bench.similarity("ABC", "XYZ") == 0.0


# ---------------------------------------------------------------- ringkasan & laporan


def _result(id_: str, size: tuple[int, int], k1: float, found: bool = True, **kw: Any) -> Any:
    r = bench.ImageResult(id_, kw.pop("category", "foto"), "generated", width=size[0], height=size[1], **kw)
    r.timings = {"decode": 10.0, "det": k1 - 40, "rec": 10.0, "mask": 10.0, "cepat": 10.0, "lama": 4000.0}
    r.lines = [bench.LineMatch("HALO", found, 0.9 if found else 0.1, "HALO" if found else "", 1.0)]
    return r


def test_ringkasan_k1_hanya_gambar_1080p() -> None:
    results = [
        _result("a", (1920, 1080), 2000),
        _result("b", (1920, 1080), 4000),
        _result("c", (1080, 1350), 3000, found=False),
        _result("kecil", (320, 240), 100),
        bench.ImageResult("lokal", "foto", "local", available=False),
    ]
    s = bench.summarize(results)
    assert s.images == 4
    assert s.k1_median == 3000 and s.k1b_median == 7000
    assert s.k1_all_median == 2500
    assert (s.k5_found, s.k5_total) == (3, 4)


def test_laporan_berisi_lembar_rubrik_untuk_tiap_gambar() -> None:
    ok = _result("foto-a", (1920, 1080), 2000, category="foto")
    ok.erase_input = {"mae": 100.0, "residual": 1.0, "psnr": 5.0}
    ok.erase_cepat = {"mae": 6.0, "residual": 0.01, "psnr": 30.0}
    ok.erase_lama = {"mae": 3.5, "residual": 0.2, "psnr": 33.0}
    ok.mask = {"recall": 0.98, "ratio": 1.4}
    missed = _result("miring-a", (1920, 1080), 9000, found=False, category="miring")
    local = bench.ImageResult("lokal-foto-1", "foto", "local", available=False)
    meta = {
        "date": "2026-12-13 10:00",
        "commit": "abc1234",
        "machine": {
            "cpu": "CPU uji",
            "physical_cores": 4,
            "logical_cores": 8,
            "ram_gb": 16.0,
            "platform": "Windows-11",
            "python": "3.12",
            "onnxruntime": "1.20",
        },
        "provider": "cpu",
        "threads": 0,
        "reps": 3,
        "load_ms": 4000.0,
        "manifest_version": 1,
    }
    md = bench.render_report("0.1.0-uji", [ok, missed, local], meta)
    assert md.startswith("# QA 0.1.0-uji: hapus teks")
    assert "| 1 | `foto-a` | Foto | 1/1 | 2,00 | 6,00 | 6,0 → 3,5 |  |  |  |  |" in md
    assert "| 3 | `lokal-foto-1` | Foto | - | - | - | - |  |  |  | lokal saja, berkas tidak ada |" in md
    assert "median 5,50, p90" in md and "❌ belum" in md  # p90 9 dtk > 8
    assert 'baris "HALO" tidak terdeteksi, liputan 10 %' in md
    assert "`foto-a`: sisa teks setelah LaMa 20 %" in md
    assert "(a) Hapus | (b) Gaya | (c) Menyatu" in md
    assert "RAM 16,0 GB" in md
