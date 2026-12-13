"""Benchmark kualitas T-18 (US-24): jalankan pipeline pada set uji dan tulis `docs/qa/<versi>.md`.

Pipeline per gambar (kode inti yang sama dengan layanan, tanpa HTTP/antrean; meniru ARSITEKTUR §4.1):
  normalize  /v1/image/normalize (unggah; di luar K1)
  decode     PNG hasil normalisasi -> RGB
  det, rec   OCR (PP-OCRv5) = run `detect`
  mask       masker per huruf semua baris (dilate 3 = bawaan Preferences) = run `erase`
  cepat      inpaint `cv_ns` (tahap 1 metode Otomatis)          -> K1 = decode..cepat
  lama       inpaint LaMa (tahap 2, run `refine`)               -> K1b = K1 + lama
  (kelak: render teks baru)

Gambar sintetis berkunci (latar asli & masker teks diketahui) juga diukur objektif: liputan masker,
selisih rata-rata (MAE, 0..255) dan sisa teks terhadap latar asli, untuk hasil cepat dan LaMa.
K5 = persentase baris teks yang terdeteksi (liputan poligon >= 50 %, atau kemiripan teks untuk gambar lokal).

Pemakaian (dari folder vision/, model di models/ harus sudah diunduh):
  uv run python qa/run_benchmark.py --version 0.1.0-pre
  uv run python qa/run_benchmark.py --version 0.1.0-pre --only foto-bokeh jpeg-q12 --reps 3
Hasil gambar & JSON ke qa/results/<versi>/ (tidak di-commit); lembar rubrik ke docs/qa/<versi>.md
(tidak menimpa berkas yang sudah ada tanpa --overwrite, karena lembar itu diisi manual).
"""

from __future__ import annotations

import argparse
import datetime as dt
import difflib
import io
import json
import platform
import re
import statistics
import subprocess
import sys
import time
from collections.abc import Sequence
from dataclasses import asdict, dataclass, field
from pathlib import Path
from typing import Any

import cv2
import numpy as np
from PIL import Image

sys.path.insert(0, str(Path(__file__).resolve().parent))
import make_qa_set as qaset  # modul saudara di folder qa/

from menimpa_vision.config import Provider, Settings
from menimpa_vision.core.imageio import normalize
from menimpa_vision.core.inpaint import LamaEngine, composite, inpaint
from menimpa_vision.core.ocr import OcrEngine
from menimpa_vision.core.text_mask import MaskRequest, build_mask

VISION_DIR = qaset.VISION_DIR
ROOT = qaset.ROOT
RESULTS = VISION_DIR / "qa" / "results"
DOCS_QA = ROOT / "docs" / "qa"

DILATE = 3  # Preferences::DEFAULT_MASK_DILATE
COVERAGE_FOUND = 0.5  # baris dianggap terdeteksi bila >= 50 % poligonnya tertutup deteksi
TEXT_FOUND = 0.6  # tanpa poligon (gambar lokal): kemiripan teks minimum
RESIDUAL_DIFF = 40  # selisih kanal maks. (0..255) yang dihitung sebagai "sisa teks"
RESIDUAL_NOTE = 0.05  # sisa teks > 5 % area teks dicatat di laporan
K1_TARGET_MS = (5000, 8000)  # median, p90 (PRD K1)
K1B_TARGET_MS = 12000  # median (PRD K1b)
K5_TARGET = 0.9
STAGES = ("decode", "det", "rec", "mask", "cepat", "lama")

Point = tuple[float, float]


# ---------------------------------------------------------------- fungsi murni (diuji tanpa model)


def normalize_text(text: str) -> str:
    return re.sub(r"\s+", " ", re.sub(r"[^0-9A-ZÀ-Þ ]", "", text.upper())).strip()


def similarity(a: str, b: str) -> float:
    a, b = normalize_text(a), normalize_text(b)
    if not a and not b:
        return 1.0
    return difflib.SequenceMatcher(None, a, b).ratio()


def _poly_mask(shape: tuple[int, int], polygons: Sequence[Sequence[Point]]) -> np.ndarray:
    out = np.zeros(shape, np.uint8)
    for poly in polygons:
        cv2.fillPoly(out, [np.rint(np.asarray(poly, np.float64)).astype(np.int32)], 1)
    return out


@dataclass
class LineMatch:
    text: str
    found: bool
    coverage: float | None  # None bila baris acuan tanpa poligon
    detected_text: str
    similarity: float


def match_lines(
    expected: Sequence[dict[str, Any]],
    detected: Sequence[tuple[Sequence[Point], str]],
    shape: tuple[int, int],
) -> tuple[list[LineMatch], int]:
    """Cocokkan baris acuan dengan deteksi; kembalikan (hasil per baris, jumlah deteksi palsu).

    Deteksi palsu = deteksi yang tidak bersinggungan dengan poligon acuan mana pun (hanya dihitung bila
    semua baris acuan berpoligon)."""
    det_masks = [_poly_mask(shape, [poly]) for poly, _ in detected]
    union = np.zeros(shape, np.uint8)
    for m in det_masks:
        union |= m
    used = [False] * len(detected)
    results: list[LineMatch] = []
    for line in expected:
        text = str(line["text"])
        poly = line.get("polygon")
        if poly is None:
            best, best_i = 0.0, -1
            for i, (_, dtext) in enumerate(detected):
                score = similarity(text, dtext)
                if score > best:
                    best, best_i = score, i
            if best_i >= 0 and best >= TEXT_FOUND:
                used[best_i] = True
            dtext = detected[best_i][1] if best_i >= 0 else ""
            results.append(LineMatch(text, best >= TEXT_FOUND, None, dtext, round(best, 3)))
            continue
        ref = _poly_mask(shape, [poly])
        area = int(ref.sum())
        coverage = float((ref & union).sum()) / area if area else 0.0
        hits: list[tuple[float, str]] = []
        for i, m in enumerate(det_masks):
            inter = int((ref & m).sum())
            if inter and inter >= 0.3 * min(int(m.sum()), area):
                used[i] = True
                xs = [p[0] for p in detected[i][0]]
                hits.append((min(xs), detected[i][1]))
        dtext = " ".join(t for _, t in sorted(hits))
        results.append(
            LineMatch(
                text, coverage >= COVERAGE_FOUND, round(coverage, 3), dtext, round(similarity(text, dtext), 3)
            )
        )
    all_poly = all(line.get("polygon") is not None for line in expected)
    false_pos = sum(1 for u in used if not u) if all_poly else 0
    return results, false_pos


def mask_metrics(pred: np.ndarray, truth: np.ndarray) -> dict[str, float]:
    """Liputan masker terhadap piksel teks sebenarnya, dan luas masker relatif terhadap luas teks."""
    p, t = pred > 0, truth > 0
    area = int(t.sum())
    if area == 0:
        return {"recall": 1.0, "ratio": 0.0}
    return {"recall": round(float((p & t).sum()) / area, 4), "ratio": round(float(p.sum()) / area, 3)}


def erase_metrics(
    result: np.ndarray, clean: np.ndarray, truth: np.ndarray, grow: int = 2
) -> dict[str, float]:
    """Selisih terhadap latar asli di area teks (+ `grow` px): MAE (0..255), sisa teks (fraksi), PSNR (dB)."""
    region = truth > 0
    if grow > 0:
        region = cv2.dilate(region.astype(np.uint8), np.ones((2 * grow + 1, 2 * grow + 1), np.uint8)) > 0
    if not region.any():
        return {"mae": 0.0, "residual": 0.0, "psnr": 99.0}
    diff = np.abs(result.astype(np.int16) - clean.astype(np.int16))[region]
    mse = float(np.mean(diff.astype(np.float32) ** 2))
    return {
        "mae": round(float(diff.mean()), 2),
        "residual": round(float((diff.max(axis=1) > RESIDUAL_DIFF).mean()), 4),
        "psnr": round(99.0 if mse == 0 else 10 * float(np.log10(255.0**2 / mse)), 2),
    }


def percentile(values: Sequence[float], q: float) -> float:
    """Persentil dengan interpolasi linear (q 0..100)."""
    if not values:
        return float("nan")
    return float(np.percentile(np.asarray(values, np.float64), q))


# ---------------------------------------------------------------- hasil


@dataclass
class ImageResult:
    id: str
    category: str
    source: str
    width: int = 0
    height: int = 0
    available: bool = True
    error: str | None = None
    timings: dict[str, float] = field(default_factory=dict)  # median ms per tahap
    lama_runs: int = 0
    lines: list[LineMatch] = field(default_factory=list)
    false_positives: int = 0
    detected: int = 0
    mask: dict[str, float] | None = None
    erase_input: dict[str, float] | None = None
    erase_cepat: dict[str, float] | None = None
    erase_lama: dict[str, float] | None = None
    sha_mismatch: bool = False

    @property
    def k1_ms(self) -> float | None:
        keys = ("decode", "det", "rec", "mask", "cepat")
        return sum(self.timings[k] for k in keys) if all(k in self.timings for k in keys) else None

    @property
    def k1b_ms(self) -> float | None:
        k1 = self.k1_ms
        return k1 + self.timings["lama"] if k1 is not None and "lama" in self.timings else None

    @property
    def is_1080p(self) -> bool:
        return max(self.width, self.height) >= 1080

    @property
    def lines_found(self) -> int:
        return sum(1 for line in self.lines if line.found)


@dataclass
class Summary:
    images: int
    k1_median: float | None
    k1_p90: float | None
    k1b_median: float | None
    k1_all_median: float | None
    k5: float | None
    k5_found: int
    k5_total: int


def summarize(results: Sequence[ImageResult]) -> Summary:
    ok = [r for r in results if r.available and r.error is None]
    k1 = [r.k1_ms for r in ok if r.is_1080p and r.k1_ms is not None]
    k1b = [r.k1b_ms for r in ok if r.is_1080p and r.k1b_ms is not None]
    k1_all = [r.k1_ms for r in ok if r.k1_ms is not None]
    found = sum(r.lines_found for r in ok)
    total = sum(len(r.lines) for r in ok)
    return Summary(
        images=len(ok),
        k1_median=statistics.median(k1) if k1 else None,
        k1_p90=percentile(k1, 90) if k1 else None,
        k1b_median=statistics.median(k1b) if k1b else None,
        k1_all_median=statistics.median(k1_all) if k1_all else None,
        k5=found / total if total else None,
        k5_found=found,
        k5_total=total,
    )


# ---------------------------------------------------------------- laporan markdown


def _s(ms: float | None) -> str:
    return "-" if ms is None else f"{ms / 1000:.2f}".replace(".", ",")


def _n(value: float | None, digits: int = 1) -> str:
    return "-" if value is None else f"{value:.{digits}f}".replace(".", ",")


def _pct(value: float | None) -> str:
    return "-" if value is None else f"{value * 100:.0f} %"


def _ok(passed: bool | None) -> str:
    return "-" if passed is None else ("✅ lulus" if passed else "❌ belum")


def _mean(values: Sequence[float | None]) -> float | None:
    vals = [v for v in values if v is not None]
    return statistics.fmean(vals) if vals else None


def row(*cells: object) -> str:
    return "| " + " | ".join(str(c) for c in cells) + " |"


def _metric(r: ImageResult, which: str, key: str) -> float | None:
    data: dict[str, float] | None = getattr(r, which)
    return None if data is None else data[key]


def render_report(version: str, results: Sequence[ImageResult], meta: dict[str, Any]) -> str:
    s = summarize(results)
    ok = [r for r in results if r.available and r.error is None]
    out: list[str] = []
    add = out.append
    m = meta["machine"]
    add(f"# QA {version}: hapus teks")
    add("")
    add(
        f"> Dibuat otomatis oleh `vision/qa/run_benchmark.py` pada {meta['date']} "
        f"(commit `{meta['commit']}`). "
        "Kolom rubrik diisi manual; jalankan ulang dengan versi baru alih-alih menimpa berkas ini."
    )
    add("")
    add("## Lingkungan")
    add("")
    add(
        f"- Mesin: {m['cpu']} ({m['physical_cores']} core / {m['logical_cores']} thread), "
        f"RAM {_n(m['ram_gb'])} GB, {m['platform']}"
    )
    add(
        f"- ONNX Runtime {m['onnxruntime']}, provider `{meta['provider']}`, "
        f"thread {meta['threads'] or 'otomatis'}; Python {m['python']}"
    )
    add(
        f"- Pengulangan per gambar: {meta['reps']} (waktu = median); pemanasan model 1x sebelum pengukuran; "
        f"muat model {_s(meta['load_ms'])} dtk (di luar K1)"
    )
    add(
        f"- Set uji: `qa-set/manifest.json` v{meta['manifest_version']}, {len(results)} entri, "
        f"dijalankan {s.images}"
    )
    missing = [f"`{r.id}`" for r in results if not r.available]
    if missing:
        add(f"- Tidak tersedia (lokal saja, berkas belum ada): {', '.join(missing)}")
    mismatch = [f"`{r.id}`" for r in results if r.sha_mismatch]
    if mismatch:
        add(f"- ⚠️ Berbeda dari SHA-256 manifest (hasil buatan berubah): {', '.join(mismatch)}")
    add(f"- Hasil per gambar: `vision/qa/results/{version}/<id>/lembar.jpg` (masukan, masker, cepat, LaMa)")
    add("")

    add("## Ringkasan")
    add("")
    add(row("Metrik", "Target", "Hasil", "Status"))
    add(row("---", "---", "---", "---"))
    k1_pass = None
    if s.k1_median is not None and s.k1_p90 is not None:
        k1_pass = s.k1_median < K1_TARGET_MS[0] and s.k1_p90 < K1_TARGET_MS[1]
    add(
        row(
            "K1 deteksi + hapus pertama, gambar ≥ 1080 px (dtk)",
            "median < 5, p90 < 8",
            f"median {_s(s.k1_median)}, p90 {_s(s.k1_p90)}",
            _ok(k1_pass),
        )
    )
    k1b_pass = None if s.k1b_median is None else s.k1b_median < K1B_TARGET_MS
    add(
        row(
            "K1b hasil LaMa, gambar ≥ 1080 px (dtk)",
            "median < 12",
            f"median {_s(s.k1b_median)}",
            _ok(k1b_pass),
        )
    )
    k5_pass = None if s.k5 is None else s.k5 >= K5_TARGET
    add(row("K5 baris teks terdeteksi", "≥ 90 %", f"{_pct(s.k5)} ({s.k5_found}/{s.k5_total})", _ok(k5_pass)))
    add(
        row("K2 kebersihan hapus (rubrik a)", "rata-rata ≥ 4,0; tak ada 1 di latar polos", "_isi manual_", "")
    )
    add(row("K3 kemiripan gaya (rubrik b)", "rata-rata ≥ 3,5", "belum berlaku (render teks belum ada)", ""))
    add(row("K4 kesan menyatu (rubrik c)", "rata-rata ≥ 3,5", "_isi manual_", ""))
    add("")
    add(
        "K1/K1b di sini = waktu kode inti tanpa HTTP, antrean, dan penyimpanan asset; di aplikasi ditambah "
        "jeda antrean & polling (lihat `processing_runs.timings`)."
    )
    add("")
    keyed = [r for r in ok if r.erase_lama is not None]
    if keyed:
        add(
            "Objektif (gambar berkunci, area teks + 2 px): MAE awal "
            f"{_n(_mean([_metric(r, 'erase_input', 'mae') for r in keyed]))} → cepat "
            f"{_n(_mean([_metric(r, 'erase_cepat', 'mae') for r in keyed]))} → LaMa "
            f"{_n(_mean([_metric(r, 'erase_lama', 'mae') for r in keyed]))}; sisa teks LaMa "
            f"{_pct(_mean([_metric(r, 'erase_lama', 'residual') for r in keyed]))}; liputan masker "
            f"{_pct(_mean([_metric(r, 'mask', 'recall') for r in keyed]))}. "
            "MAE = selisih rata-rata ke latar asli (0\u2013255); makin kecil makin bersih."
        )
        add("")

    add("## Per kategori")
    add("")
    add(
        row(
            "Kategori",
            "Gambar",
            "K5",
            "K1 median (dtk)",
            "Liputan masker",
            "MAE awal",
            "MAE cepat",
            "MAE LaMa",
            "Sisa LaMa",
        )
    )
    add(row(*["---"] * 9))
    for key, label in qaset.CATEGORIES.items():
        rs = [r for r in ok if r.category == key]
        if not rs:
            add(row(label, 0, *["-"] * 7))
            continue
        total = sum(len(r.lines) for r in rs)
        k1s = [r.k1_ms for r in rs if r.k1_ms is not None]
        add(
            row(
                label,
                len(rs),
                _pct(sum(r.lines_found for r in rs) / total if total else None),
                _s(statistics.median(k1s) if k1s else None),
                _pct(_mean([_metric(r, "mask", "recall") for r in rs])),
                _n(_mean([_metric(r, "erase_input", "mae") for r in rs])),
                _n(_mean([_metric(r, "erase_cepat", "mae") for r in rs])),
                _n(_mean([_metric(r, "erase_lama", "mae") for r in rs])),
                _pct(_mean([_metric(r, "erase_lama", "residual") for r in rs])),
            )
        )
    add("")

    add("## Lembar penilaian rubrik")
    add("")
    add(
        "Skor 1\u20135 per gambar (PRD §6.6): **1** = jelas rusak/tempelan, "
        "**3** = terlihat bila diperhatikan, **5** = tidak terlihat bekasnya. "
        "(a) kebersihan hapus teks: nilai hasil LaMa (metode Otomatis); "
        "(b) kemiripan gaya dan (c) kesan menyatu berlaku setelah render teks baru ada, boleh dikosongkan."
    )
    add("")
    add(
        row(
            "#",
            "Gambar",
            "Kategori",
            "Baris",
            "K1 (dtk)",
            "K1b (dtk)",
            "MAE cepat → LaMa",
            "(a) Hapus",
            "(b) Gaya",
            "(c) Menyatu",
            "Catatan",
        )
    )
    add(row(*["---"] * 11))
    for i, r in enumerate(results, 1):
        label = qaset.CATEGORIES.get(r.category, r.category)
        if not r.available:
            add(row(i, f"`{r.id}`", label, *["-"] * 4, "", "", "", "lokal saja, berkas tidak ada"))
            continue
        if r.error is not None:
            add(row(i, f"`{r.id}`", label, *["-"] * 4, "", "", "", f"galat: {r.error}"))
            continue
        lines = f"{r.lines_found}/{len(r.lines)}" if r.lines else "-"
        cepat, lama = _metric(r, "erase_cepat", "mae"), _metric(r, "erase_lama", "mae")
        mae = "-" if cepat is None or lama is None else f"{_n(cepat)} → {_n(lama)}"
        add(row(i, f"`{r.id}`", label, lines, _s(r.k1_ms), _s(r.k1b_ms), mae, "", "", "", ""))
    add("")

    add("## Kegagalan & catatan otomatis")
    add("")
    notes = 0
    for r in results:
        if r.error is not None:
            add(f"- `{r.id}`: galat `{r.error}`")
            notes += 1
        for line in r.lines:
            if not line.found:
                cov = "" if line.coverage is None else f", liputan {_pct(line.coverage)}"
                add(
                    f'- `{r.id}`: baris "{line.text}" tidak terdeteksi{cov} (terbaca: "{line.detected_text}")'
                )
                notes += 1
        if r.false_positives:
            add(f"- `{r.id}`: {r.false_positives} deteksi di luar teks acuan (deteksi palsu)")
            notes += 1
        residual = _metric(r, "erase_lama", "residual")
        if residual is not None and residual > RESIDUAL_NOTE:
            add(f"- `{r.id}`: sisa teks setelah LaMa {_pct(residual)} dari area teks")
            notes += 1
    if not notes:
        add("- Tidak ada.")
    add("")

    add("## Waktu per tahap (median, ms)")
    add("")
    add(row("Gambar", "Ukuran", "decode", "det", "rec", "mask", "cepat", "LaMa (potongan)", "K1", "K1b"))
    add(row(*["---"] * 10))
    for r in ok:
        t = r.timings
        cells = [f"{t[k]:.0f}" if k in t else "-" for k in STAGES[:5]]
        lama = f"{t['lama']:.0f} ({r.lama_runs})" if "lama" in t else "-"
        add(row(f"`{r.id}`", f"{r.width}x{r.height}", *cells, lama, _s(r.k1_ms), _s(r.k1b_ms)))
    add("")
    add("## Cara mengulang")
    add("")
    add("```powershell")
    add(f"uv run --directory vision python qa/run_benchmark.py --version {version} --reps {meta['reps']}")
    add("```")
    return "\n".join(out) + "\n"


# ---------------------------------------------------------------- menjalankan pipeline


def machine_info() -> dict[str, Any]:
    import onnxruntime as ort
    import psutil

    cpu = platform.processor()
    if sys.platform == "win32":
        import winreg

        try:
            key = winreg.OpenKey(winreg.HKEY_LOCAL_MACHINE, r"HARDWARE\DESCRIPTION\System\CentralProcessor\0")
            cpu = str(winreg.QueryValueEx(key, "ProcessorNameString")[0]).strip()
        except OSError:
            pass
    return {
        "cpu": cpu or "tidak diketahui",
        "platform": platform.platform(terse=True),
        "physical_cores": psutil.cpu_count(logical=False),
        "logical_cores": psutil.cpu_count(logical=True),
        "ram_gb": round(psutil.virtual_memory().total / 1024**3, 1),
        "python": platform.python_version(),
        "onnxruntime": ort.__version__,
    }


def git_commit() -> str:
    try:
        sha = subprocess.run(
            ["git", "rev-parse", "--short", "HEAD"],  # noqa: S607
            cwd=ROOT,
            capture_output=True,
            text=True,
            check=True,
        ).stdout.strip()
        dirty = subprocess.run(
            ["git", "status", "--porcelain"],  # noqa: S607
            cwd=ROOT,
            capture_output=True,
            text=True,
            check=True,
        ).stdout.strip()
    except (OSError, subprocess.CalledProcessError):
        return "tidak diketahui"
    return f"{sha}{' + perubahan lokal' if dirty else ''}"


@dataclass
class Engines:
    ocr: OcrEngine
    lama: LamaEngine | None
    load_ms: float


def load_engines(provider: Provider, threads: int, with_lama: bool) -> Engines:
    from menimpa_vision.runtime.onnx import create_session, model_path

    settings = Settings(
        _env_file=None,  # pyright: ignore[reportCallIssue] - argumen pydantic-settings
        models_dir=VISION_DIR / "models",
        provider=provider,
        threads=threads,
    )
    t0 = time.perf_counter()
    rec = create_session(model_path(settings, "ocr_rec_latin"), settings)
    det = create_session(model_path(settings, "ocr_det"), settings)
    ocr = OcrEngine(det, rec, OcrEngine.charset_from(rec))
    lama = LamaEngine(create_session(model_path(settings, "lama"), settings)) if with_lama else None
    return Engines(ocr, lama, (time.perf_counter() - t0) * 1000)


@dataclass
class Outputs:
    rgb: np.ndarray
    mask: np.ndarray
    cepat: np.ndarray
    lama: np.ndarray | None
    lines: list[tuple[list[Point], str]]
    lama_runs: int


def run_once(data: bytes, engines: Engines) -> tuple[dict[str, float], Outputs]:
    """Satu kali pipeline; waktu per tahap dalam ms."""
    png = normalize(data).png
    t: dict[str, float] = {}
    t0 = time.perf_counter()
    with Image.open(io.BytesIO(png)) as img:
        rgb = np.asarray(img.convert("RGB"))
    t["decode"] = (time.perf_counter() - t0) * 1000
    ocr = engines.ocr.run(rgb)
    t["det"], t["rec"] = float(ocr.timings["det_ms"]), float(ocr.timings["rec_ms"])
    polys = [line.polygon for line in ocr.lines]
    t0 = time.perf_counter()
    masked = build_mask(rgb, [MaskRequest(i + 1, p) for i, p in enumerate(polys)], avoid=polys, dilate=DILATE)
    t["mask"] = (time.perf_counter() - t0) * 1000
    t0 = time.perf_counter()
    fast = inpaint(rgb, masked.mask, "cv_ns")
    cepat = composite(rgb, fast.patches)
    t["cepat"] = (time.perf_counter() - t0) * 1000
    lama_img, runs = None, 0
    if engines.lama is not None and masked.mask.any():
        t0 = time.perf_counter()
        slow = inpaint(rgb, masked.mask, "lama", lama=engines.lama.run)
        lama_img = composite(rgb, slow.patches)
        t["lama"] = (time.perf_counter() - t0) * 1000
        runs = slow.lama_runs
    elif engines.lama is not None:
        t["lama"], lama_img = 0.0, rgb
    lines = [(list(line.polygon), line.text) for line in ocr.lines]
    return t, Outputs(rgb, masked.mask, cepat, lama_img, lines, runs)


def _read_gray(path: Path) -> np.ndarray:
    with Image.open(path) as img:
        return np.asarray(img.convert("L"))


def _read_rgb(path: Path) -> np.ndarray:
    with Image.open(path) as img:
        return np.asarray(img.convert("RGB"))


def save_outputs(folder: Path, out: Outputs) -> None:
    folder.mkdir(parents=True, exist_ok=True)
    Image.fromarray(out.mask).save(folder / "masker.png")
    Image.fromarray(out.cepat).save(folder / "cepat.jpg", quality=92)
    if out.lama is not None:
        Image.fromarray(out.lama).save(folder / "lama.jpg", quality=92)
    overlay = out.rgb.copy()
    hit = out.mask > 0
    overlay[hit] = (0.4 * overlay[hit] + 0.6 * np.asarray((255, 0, 160))).astype(np.uint8)
    for poly, _ in out.lines:
        cv2.polylines(overlay, [np.rint(np.asarray(poly)).astype(np.int32)], True, (0, 255, 255), 2)
    tiles = [out.rgb, overlay, out.cepat, out.lama if out.lama is not None else out.cepat]
    h, w = out.rgb.shape[:2]
    scale = min(1.0, 800 / w)
    size = (max(1, round(w * scale)), max(1, round(h * scale)))
    small = [cv2.resize(t, size, interpolation=cv2.INTER_AREA) for t in tiles]
    sheet = np.vstack([np.hstack(small[:2]), np.hstack(small[2:])])
    Image.fromarray(sheet).save(folder / "lembar.jpg", quality=88)


def run_image(entry: dict[str, Any], engines: Engines, reps: int, out_dir: Path) -> ImageResult:
    res = ImageResult(entry["id"], entry["category"], entry["source"])
    path = qaset.QA_SET / entry["file"]
    if not path.is_file():
        res.available = False
        return res
    data = path.read_bytes()
    if entry["source"] == "generated" and qaset.sha256_bytes(data) != entry.get("sha256"):
        res.sha_mismatch = True
    runs: list[dict[str, float]] = []
    out: Outputs | None = None
    try:
        for _ in range(max(1, reps)):
            t, out = run_once(data, engines)
            runs.append(t)
    except Exception as e:  # satu gambar gagal tidak menghentikan benchmark
        res.error = type(e).__name__
        return res
    if out is None:  # reps >= 1, jadi tidak terjadi
        return res
    res.height, res.width = out.rgb.shape[:2]
    res.timings = {k: statistics.median(r[k] for r in runs) for k in runs[0]}
    res.lama_runs = out.lama_runs
    res.detected = len(out.lines)
    res.lines, res.false_positives = match_lines(entry.get("lines", []), out.lines, out.rgb.shape[:2])
    key = entry.get("key")
    if key:
        clean = _read_rgb(qaset.QA_SET / key["clean"])
        truth = _read_gray(qaset.QA_SET / key["text_mask"])
        res.mask = mask_metrics(out.mask, truth)
        res.erase_input = erase_metrics(out.rgb, clean, truth)
        res.erase_cepat = erase_metrics(out.cepat, clean, truth)
        if out.lama is not None:
            res.erase_lama = erase_metrics(out.lama, clean, truth)
    save_outputs(out_dir / entry["id"], out)
    return res


def _ensure_generated(manifest: dict[str, Any]) -> dict[str, Any]:
    missing = [
        e
        for e in manifest["images"]
        if e["source"] == "generated" and not (qaset.QA_SET / e["file"]).is_file()
    ]
    if missing:
        print(f"{len(missing)} gambar sintetis belum ada; membuat set uji…", flush=True)
        return qaset.generate()
    return manifest


def main(argv: Sequence[str] | None = None) -> int:
    parser = argparse.ArgumentParser(
        description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter
    )
    parser.add_argument("--version", required=True, help="label versi, mis. 0.1.0-pre (nama berkas laporan)")
    parser.add_argument("--only", nargs="*", default=(), help="hanya id tertentu")
    parser.add_argument("--reps", type=int, default=1, help="pengulangan per gambar (waktu = median)")
    parser.add_argument("--threads", type=int, default=0, help="thread ONNX (0 = otomatis, seperti layanan)")
    parser.add_argument("--provider", choices=[p.value for p in Provider], default=Provider.CPU.value)
    parser.add_argument("--no-lama", action="store_true", help="lewati tahap LaMa (K1b)")
    parser.add_argument("--overwrite", action="store_true", help="timpa docs/qa/<versi>.md yang sudah ada")
    args = parser.parse_args(argv)

    if not re.fullmatch(r"[0-9A-Za-z][0-9A-Za-z.\-]{0,40}", args.version):
        parser.error("--version hanya boleh huruf, angka, titik, dan tanda hubung")
    doc = DOCS_QA / f"{args.version}.md"
    if doc.exists() and not args.overwrite and not args.only:
        parser.error(f"{doc.relative_to(ROOT)} sudah ada (berisi penilaian manual); pakai --overwrite")

    manifest = qaset.load_manifest()
    problems = qaset.validate_manifest(manifest)
    if problems:
        print("Manifest tidak valid:\n  " + "\n  ".join(problems), file=sys.stderr)
        return 2
    manifest = _ensure_generated(manifest)
    entries = [e for e in manifest["images"] if not args.only or e["id"] in args.only]

    engines = load_engines(Provider(args.provider), args.threads, not args.no_lama)
    out_dir = RESULTS / args.version
    first = next((e for e in entries if (qaset.QA_SET / e["file"]).is_file()), None)
    if first is not None:
        run_once((qaset.QA_SET / first["file"]).read_bytes(), engines)  # pemanasan

    results: list[ImageResult] = []
    for e in entries:
        r = run_image(e, engines, args.reps, out_dir)
        results.append(r)
        status = (
            "tidak ada" if not r.available else (r.error or f"K1 {_s(r.k1_ms)} dtk, K1b {_s(r.k1b_ms)} dtk")
        )
        lines = f"{r.lines_found}/{len(r.lines)} baris" if r.lines else ""
        print(f"  {r.id:<20} {status:<28} {lines}", flush=True)

    meta = {
        "date": dt.datetime.now().astimezone().strftime("%Y-%m-%d %H:%M"),
        "commit": git_commit(),
        "machine": machine_info(),
        "provider": args.provider,
        "threads": args.threads,
        "reps": args.reps,
        "load_ms": engines.load_ms,
        "manifest_version": manifest["version"],
    }
    out_dir.mkdir(parents=True, exist_ok=True)
    (out_dir / "hasil.json").write_text(
        json.dumps(
            {"meta": meta, "summary": asdict(summarize(results)), "images": [asdict(r) for r in results]},
            ensure_ascii=False,
            indent=2,
        ),
        encoding="utf-8",
    )
    report = render_report(args.version, results, meta)
    if args.only:
        target = out_dir / "laporan.md"
    else:
        DOCS_QA.mkdir(parents=True, exist_ok=True)
        target = doc
    target.write_text(report, encoding="utf-8", newline="\n")
    s = summarize(results)
    print(
        f"K1 median {_s(s.k1_median)} dtk (p90 {_s(s.k1_p90)}), K1b median {_s(s.k1b_median)} dtk, "
        f"K5 {_pct(s.k5)} -> {target.relative_to(ROOT)}"
    )
    return 0


if __name__ == "__main__":
    sys.exit(main())
