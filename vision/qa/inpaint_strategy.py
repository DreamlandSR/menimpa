"""QA T-16: pilih strategi potongan LaMa untuk pita teks lebar dengan bukti.

Set uji: 5 latar sintetis 1080p dari spike T-05 (gradien, tekstur, "foto", garis, gelap) dengan teks
meme atas & bawah. Latar tanpa teks disimpan sebagai kunci, jadi kualitas isian diukur langsung: MAE
(0..255) dan PSNR di dalam masker terhadap latar asli. Masker dibuat dengan pembuat masker T-15
(pelebaran 3 px) dari poligon ala OCR.

Strategi LaMa (input tetap 512x512):
  square  konteks diperluas menjadi persegi, diperkecil seragam ke 512 (tanpa distorsi)
  resize  potongan pita + margin diregangkan langsung ke 512x512
  tiles   ubin 512x512 bertumpuk pada skala asli
Pembanding: cv_ns, cv_telea (tahap cepat), flat.

    uv run python qa/inpaint_strategy.py [--reps 1] [--only square,cv_ns]
"""

from __future__ import annotations

import argparse
import json
import platform
import statistics
import sys
import time
from datetime import datetime
from pathlib import Path
from typing import cast

import numpy as np
from PIL import Image, ImageDraw

sys.path.insert(0, str(Path(__file__).resolve().parent))

from spike_k1 import CAPTIONS, HEIGHT, _background, _draw_caption

from menimpa_vision.config import Settings
from menimpa_vision.core.inpaint import (
    DEFAULT_STRATEGY,
    LAMA_STRATEGIES,
    InpaintResult,
    LamaEngine,
    Method,
    Strategy,
    composite,
    inpaint,
)
from menimpa_vision.core.text_mask import MaskRequest, build_mask
from menimpa_vision.runtime.onnx import create_session

VISION_DIR = Path(__file__).resolve().parent.parent
RESULTS = VISION_DIR / "qa" / "results"
CASES = ["square", "resize", "tiles", "cv_ns", "cv_telea", "flat"]


def scenes() -> list[tuple[np.ndarray, np.ndarray, list[list[tuple[float, float]]], str]]:
    """(rgb bertekst, latar kunci, poligon baris, nama)."""
    rng = np.random.default_rng(20261211)
    names = ["gradien", "tekstur", "foto", "garis", "gelap"]
    out = []
    for kind, (top, bottom) in enumerate(CAPTIONS):
        bg = _background(kind, rng)
        img = bg.copy()
        draw = ImageDraw.Draw(img)
        polys = []
        for text, y in ((top, 110), (bottom, HEIGHT - 110)):
            _draw_caption(draw, text, y)
            # Poligon ala OCR: kotak isi huruf (tanpa outline) dari selisih gambar.
        diff = np.abs(np.asarray(img, np.int16) - np.asarray(bg, np.int16)).sum(axis=2) > 30
        for y0, y1 in ((0, HEIGHT // 2), (HEIGHT // 2, HEIGHT)):
            ys, xs = np.nonzero(diff[y0:y1])
            polys.append(
                [
                    (float(xs.min()) + 4, float(ys.min() + y0) + 4),
                    (float(xs.max()) - 4, float(ys.min() + y0) + 4),
                    (float(xs.max()) - 4, float(ys.max() + y0) - 4),
                    (float(xs.min()) + 4, float(ys.max() + y0) - 4),
                ]
            )
        out.append((np.asarray(img), np.asarray(bg), polys, names[kind]))
    return out


def metrics(result: np.ndarray, bg: np.ndarray, mask: np.ndarray) -> tuple[float, float]:
    sel = mask > 0
    err = result[sel].astype(np.float32) - bg[sel].astype(np.float32)
    mae = float(np.abs(err).mean())
    mse = float((err**2).mean())
    return mae, (99.0 if mse == 0 else 10 * np.log10(255.0**2 / mse))


def main(argv: list[str] | None = None) -> int:
    p = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    p.add_argument("--reps", type=int, default=1)
    p.add_argument("--only", default=",".join(CASES))
    p.add_argument("--save", action="store_true", help="simpan PNG hasil ke qa/cache/inpaint/")
    args = p.parse_args(argv)
    cases = [c for c in args.only.split(",") if c]

    settings = Settings(models_dir=VISION_DIR / "models")
    engine = LamaEngine(create_session(VISION_DIR / "models" / "lama" / "lama_fp32.onnx", settings))
    engine.run(np.zeros((512, 512, 3), np.uint8), np.zeros((512, 512), np.uint8))  # pemanasan

    rows: dict[str, dict[str, list[float]]] = {
        c: {"mae": [], "psnr": [], "sec": [], "runs": []} for c in cases
    }
    per_scene: dict[str, dict[str, float]] = {}
    for rgb, bg, polys, name in scenes():
        mask = build_mask(
            rgb, [MaskRequest(i + 1, q) for i, q in enumerate(polys)], avoid=polys, dilate=3
        ).mask
        for case in cases:
            is_lama = case in LAMA_STRATEGIES
            method = cast("Method", "lama" if is_lama else case)
            strategy = cast("Strategy", case if is_lama else DEFAULT_STRATEGY)
            res, out, mae, psnr, sec = InpaintResult([]), rgb, 0.0, 0.0, 0.0
            for _ in range(max(1, args.reps)):
                t = time.perf_counter()
                res = inpaint(rgb, mask, method, lama=engine.run, strategy=strategy)
                sec = time.perf_counter() - t
                out = composite(rgb, res.patches)
                mae, psnr = metrics(out, bg, mask)
                rows[case]["mae"].append(mae)
                rows[case]["psnr"].append(psnr)
                rows[case]["sec"].append(sec)
                rows[case]["runs"].append(res.lama_runs)
            per_scene.setdefault(name, {})[case] = round(rows[case]["mae"][-1], 2)
            if args.save:
                d = VISION_DIR / "qa" / "cache" / "inpaint"
                d.mkdir(parents=True, exist_ok=True)
                Image.fromarray(out).save(d / f"{name}-{case}.png")
            print(
                f"{name:8s} {case:9s} MAE {mae:6.2f}  PSNR {psnr:5.1f}  {sec:5.2f} dtk  LaMax{res.lama_runs}",
                flush=True,
            )

    summary = {
        c: {
            "mae_median": round(statistics.median(v["mae"]), 2),
            "psnr_median": round(statistics.median(v["psnr"]), 1),
            "sec_median": round(statistics.median(v["sec"]), 2),
            "sec_max": round(max(v["sec"]), 2),
            "lama_runs_per_image": statistics.median(v["runs"]),
        }
        for c, v in rows.items()
    }
    print("\nRingkasan (median 5 gambar x 2 pita):")
    print(f"{'kasus':9s} {'MAE':>6s} {'PSNR':>6s} {'dtk':>6s} {'maks':>6s} {'LaMax':>6s}")
    for c, s in summary.items():
        print(
            f"{c:9s} {s['mae_median']:6.2f} {s['psnr_median']:6.1f} {s['sec_median']:6.2f} "
            f"{s['sec_max']:6.2f} {s['lama_runs_per_image']:6}"
        )

    RESULTS.mkdir(parents=True, exist_ok=True)
    out_path = RESULTS / f"inpaint_strategy-{datetime.now():%Y%m%d-%H%M%S}.json"
    out_path.write_text(
        json.dumps(
            {
                "machine": platform.processor(),
                "python": platform.python_version(),
                "summary": summary,
                "per_scene_mae": per_scene,
            },
            indent=2,
        ),
        encoding="utf-8",
    )
    print(f"\nHasil: {out_path.relative_to(VISION_DIR)}")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
