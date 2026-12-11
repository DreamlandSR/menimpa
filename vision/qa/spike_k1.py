"""Spike T-05: ukur jalur kritis K1 (deteksi + hapus teks) pada gambar 1080p.

Tahap yang diukur per gambar (meniru ARSITEKTUR §4.1, tanpa HTTP/antrean):
  normalize  dekode PNG -> RGB -> enkode ulang PNG (pengganti /v1/image/normalize)
  ocr_det    PP-OCRv5 det, sisi terpanjang <= 960 px, pascaproses DB (kontur + skor + unclip)
  ocr_rec    PP-OCRv5 rec Latin, semua baris dalam satu batch, dekode CTC
  mask       k-means warna (k=3) per area teks + dilasi (perkiraan kasar biaya /v1/mask/text)
  inpaint    LaMa pada 2 potongan 512 x 512 (atas & bawah), komposit hanya di dalam masker

Gambar uji dibuat sintetis dan deterministik (tidak ada gambar berlisensi tak jelas di repo).

Pemakaian (dari folder vision/):
  python qa/spike_k1.py --threads 4 --opt all --reps 10            # satu konfigurasi
  python qa/spike_k1.py --sweep --reps 3                            # bandingkan beberapa konfigurasi
  python qa/spike_k1.py --provider directml --reps 10               # bila onnxruntime-directml terpasang
Hasil JSON ditulis ke qa/results/ (tidak di-commit).
"""

from __future__ import annotations

import argparse
import difflib
import io
import json
import math
import os
import platform
import statistics
import subprocess
import sys
import time
from dataclasses import dataclass, field
from pathlib import Path
from typing import Any

import cv2
import numpy as np
import onnxruntime as ort
import psutil
from PIL import Image, ImageDraw, ImageFilter, ImageFont

VISION_DIR = Path(__file__).resolve().parent.parent
MODELS = VISION_DIR / "models"
RESULTS = VISION_DIR / "qa" / "results"
DET_MODEL = MODELS / "ocr" / "ch_PP-OCRv5_det_mobile.onnx"
REC_MODEL = MODELS / "ocr" / "latin_PP-OCRv5_rec_mobile.onnx"
LAMA_MODELS = {
    "carve": MODELS / "lama" / "lama_fp32.onnx",
    "opencv": MODELS / "lama" / "inpainting_lama_2025jan.onnx",
}

WIDTH, HEIGHT = 1920, 1080
DET_LIMIT = 960
REC_HEIGHT = 48
LAMA_SIZE = 512
STAGES = ("normalize", "ocr_det", "ocr_rec", "mask", "inpaint")

CAPTIONS: list[tuple[str, str]] = [
    ("WHEN THE CODE WORKS", "ON THE FIRST TRY"),
    ("NOBODY:", "ABSOLUTELY NOBODY: ME AT 3 AM"),
    ("ONE DOES NOT SIMPLY", "SKIP THE UNIT TESTS"),
    ("SAYA KETIKA GAJIAN", "TIGA HARI KEMUDIAN"),
    ("THIS IS FINE", "EVERYTHING IS UNDER CONTROL"),
]

OPT_LEVELS = {
    "basic": ort.GraphOptimizationLevel.ORT_ENABLE_BASIC,
    "extended": ort.GraphOptimizationLevel.ORT_ENABLE_EXTENDED,
    "all": ort.GraphOptimizationLevel.ORT_ENABLE_ALL,
}
PROVIDERS = {"cpu": "CPUExecutionProvider", "directml": "DmlExecutionProvider"}


# ---------------------------------------------------------------- gambar uji sintetis


def _background(kind: int, rng: np.random.Generator) -> Image.Image:
    yy, xx = np.mgrid[0:HEIGHT, 0:WIDTH].astype(np.float32)
    if kind == 0:  # gradien halus
        base = np.stack([xx / WIDTH * 200 + 30, yy / HEIGHT * 160 + 60, 180 - xx / WIDTH * 120], axis=-1)
    elif kind == 1:  # tekstur derau (mirip kain/aspal)
        noise = rng.normal(0, 1, (HEIGHT // 8, WIDTH // 8, 3)).astype(np.float32)
        noise = cv2.resize(noise, (WIDTH, HEIGHT), interpolation=cv2.INTER_CUBIC)
        base = 120 + noise * 45 + rng.normal(0, 12, (HEIGHT, WIDTH, 3))
    elif kind == 2:  # "foto": bentuk-bentuk kabur
        img = Image.new("RGB", (WIDTH, HEIGHT), (90, 120, 150))
        draw = ImageDraw.Draw(img)
        for _ in range(40):
            x, y = int(rng.integers(0, WIDTH)), int(rng.integers(0, HEIGHT))
            r = int(rng.integers(40, 260))
            color = tuple(int(c) for c in rng.integers(0, 255, 3))
            draw.ellipse((x - r, y - r, x + r, y + r), fill=color)
        return img.filter(ImageFilter.GaussianBlur(6))
    elif kind == 3:  # pola garis frekuensi tinggi
        stripes = (np.sin(xx / 7.0) * np.cos(yy / 11.0)) * 70
        base = np.stack([140 + stripes, 110 + stripes * 0.6, 90 - stripes * 0.4], axis=-1)
    else:  # adegan gelap
        base = np.stack([yy / HEIGHT * 50 + 10, yy / HEIGHT * 40 + 15, xx / WIDTH * 60 + 20], axis=-1)
        base += rng.normal(0, 6, (HEIGHT, WIDTH, 3))
    return Image.fromarray(np.clip(base, 0, 255).astype(np.uint8))


def _draw_caption(draw: ImageDraw.ImageDraw, text: str, y_center: int) -> None:
    size = 110
    font = ImageFont.load_default(size=size)
    while draw.textlength(text, font=font) > WIDTH * 0.9 and size > 40:
        size -= 6
        font = ImageFont.load_default(size=size)
    width = draw.textlength(text, font=font)
    draw.text(
        ((WIDTH - width) / 2, y_center),
        text,
        font=font,
        fill=(255, 255, 255),
        stroke_width=max(3, size // 18),
        stroke_fill=(0, 0, 0),
        anchor="lm",
    )


def make_images() -> list[tuple[bytes, str]]:
    """5 gambar 1080p bergaya meme (teks atas & bawah) sebagai PNG + teks kunci jawaban."""
    rng = np.random.default_rng(20261211)
    images: list[tuple[bytes, str]] = []
    for kind, (top, bottom) in enumerate(CAPTIONS):
        img = _background(kind, rng)
        draw = ImageDraw.Draw(img)
        _draw_caption(draw, top, 110)
        _draw_caption(draw, bottom, HEIGHT - 110)
        buf = io.BytesIO()
        img.save(buf, format="PNG")
        images.append((buf.getvalue(), f"{top} {bottom}"))
    return images


# ---------------------------------------------------------------- model


@dataclass
class Config:
    provider: str = "cpu"
    threads: int = 0
    opt: str = "all"
    lama_batch: bool = False
    lama: str = "carve"

    @property
    def label(self) -> str:
        batch = " batch" if self.lama_batch else ""
        return f"{self.provider} t={self.threads} {self.opt} lama={self.lama}{batch}"


def make_session(path: Path, cfg: Config) -> ort.InferenceSession:
    opts = ort.SessionOptions()
    opts.graph_optimization_level = OPT_LEVELS[cfg.opt]
    opts.intra_op_num_threads = cfg.threads
    opts.inter_op_num_threads = 1
    opts.execution_mode = ort.ExecutionMode.ORT_SEQUENTIAL
    opts.log_severity_level = 3  # sembunyikan peringatan "Removing initializer"
    providers = [PROVIDERS[cfg.provider]]
    if cfg.provider == "directml":
        opts.enable_mem_pattern = False  # disyaratkan DirectML
        providers.append("CPUExecutionProvider")
    return ort.InferenceSession(str(path), sess_options=opts, providers=providers)


@dataclass
class Models:
    det: ort.InferenceSession
    rec: ort.InferenceSession
    lama: ort.InferenceSession
    charset: list[str] = field(default_factory=list)

    @classmethod
    def load(cls, cfg: Config) -> Models:
        rec = make_session(REC_MODEL, cfg)
        chars = rec.get_modelmeta().custom_metadata_map["character"].splitlines()
        classes = rec.get_outputs()[0].shape[-1]
        charset = ["", *chars]
        if len(charset) < classes:
            charset.append(" ")
        return cls(
            det=make_session(DET_MODEL, cfg),
            rec=rec,
            lama=make_session(LAMA_MODELS[cfg.lama], cfg),
            charset=charset,
        )


# ---------------------------------------------------------------- tahap pipeline


def _run(sess: ort.InferenceSession, feed: dict[str, np.ndarray]) -> np.ndarray:
    """Jalankan sesi dan kembalikan keluaran pertama sebagai ndarray padat."""
    return np.asarray(sess.run(None, feed)[0])


def normalize(png: bytes) -> np.ndarray:
    img = Image.open(io.BytesIO(png)).convert("RGB")
    out = io.BytesIO()
    img.save(out, format="PNG", compress_level=1)
    return np.asarray(img)


def detect(models: Models, rgb: np.ndarray) -> list[np.ndarray]:
    h, w = rgb.shape[:2]
    scale = min(1.0, DET_LIMIT / max(h, w))
    nh, nw = (max(32, round(h * scale / 32) * 32), max(32, round(w * scale / 32) * 32))
    resized = cv2.resize(rgb, (nw, nh))
    x = (resized.astype(np.float32) / 255.0 - 0.5) / 0.5
    x = x.transpose(2, 0, 1)[None]
    pred = _run(models.det, {"x": x})[0, 0]
    bitmap = (pred > 0.3).astype(np.uint8)
    contours, _ = cv2.findContours(bitmap, cv2.RETR_LIST, cv2.CHAIN_APPROX_SIMPLE)
    boxes: list[np.ndarray] = []
    for cnt in contours:
        rect = cv2.minAreaRect(cnt)
        if min(rect[1]) < 3:
            continue
        mask = np.zeros_like(bitmap)
        cv2.drawContours(mask, [cnt], -1, 1, -1)
        if float(pred[mask > 0].mean()) < 0.6:
            continue
        (cx, cy), (rw, rh), angle = rect
        area, perim = rw * rh, 2 * (rw + rh)
        grow = area * 1.5 / perim  # unclip ala DBNet
        pts = cv2.boxPoints(((cx, cy), (rw + 2 * grow, rh + 2 * grow), angle))
        pts[:, 0] *= w / nw
        pts[:, 1] *= h / nh
        boxes.append(pts.astype(np.float32))
    boxes.sort(key=lambda b: (float(b[:, 1].min()), float(b[:, 0].min())))
    return boxes


def _order(pts: np.ndarray) -> np.ndarray:
    s, d = pts.sum(axis=1), np.diff(pts, axis=1).ravel()
    return np.array([pts[np.argmin(s)], pts[np.argmin(d)], pts[np.argmax(s)], pts[np.argmax(d)]], np.float32)


def recognize(models: Models, rgb: np.ndarray, boxes: list[np.ndarray]) -> list[str]:
    if not boxes:
        return []
    crops = []
    for box in boxes:
        tl, tr, br, bl = _order(box)
        cw = int(max(np.linalg.norm(tr - tl), np.linalg.norm(br - bl)))
        ch = int(max(np.linalg.norm(bl - tl), np.linalg.norm(br - tr)))
        dst = np.array([[0, 0], [cw, 0], [cw, ch], [0, ch]], np.float32)
        warp = cv2.getPerspectiveTransform(np.array([tl, tr, br, bl]), dst)
        crops.append(cv2.warpPerspective(rgb, warp, (cw, ch), borderMode=cv2.BORDER_REPLICATE))
    max_ratio = max(c.shape[1] / c.shape[0] for c in crops)
    width = max(320, math.ceil(REC_HEIGHT * max_ratio))
    batch = np.zeros((len(crops), 3, REC_HEIGHT, width), np.float32)
    for i, crop in enumerate(crops):
        cw = min(width, math.ceil(REC_HEIGHT * crop.shape[1] / crop.shape[0]))
        r = cv2.resize(crop, (cw, REC_HEIGHT)).astype(np.float32)
        batch[i, :, :, :cw] = ((r / 255.0 - 0.5) / 0.5).transpose(2, 0, 1)
    probs = _run(models.rec, {"x": batch})
    texts = []
    for seq in probs.argmax(axis=2):
        chars, prev = [], 0
        for idx in seq:
            if idx != prev and idx != 0:
                chars.append(models.charset[idx])
            prev = idx
        texts.append("".join(chars))
    return texts


def group_regions(boxes: list[np.ndarray], h: int) -> list[tuple[int, int, int, int]]:
    """Gabungkan kotak baris yang berdekatan menjadi area (x0, y0, x1, y1)."""
    rects = [(*b.min(axis=0), *b.max(axis=0)) for b in boxes]
    regions: list[list[float]] = []
    for x0, y0, x1, y1 in sorted(rects, key=lambda r: r[1]):
        if regions and y0 - regions[-1][3] < (y1 - y0) * 0.5:
            r = regions[-1]
            regions[-1] = [min(r[0], x0), min(r[1], y0), max(r[2], x1), max(r[3], y1)]
        else:
            regions.append([x0, y0, x1, y1])
    return [(int(max(0, a)), int(max(0, b)), int(c), int(min(h, d))) for a, b, c, d in regions]


def build_masks(rgb: np.ndarray, regions: list[tuple[int, int, int, int]]) -> np.ndarray:
    mask = np.zeros(rgb.shape[:2], np.uint8)
    criteria = (cv2.TERM_CRITERIA_EPS + cv2.TERM_CRITERIA_MAX_ITER, 10, 1.0)
    for x0, y0, x1, y1 in regions:
        crop = rgb[y0:y1, x0:x1]
        if crop.size == 0:
            continue
        lab = cv2.cvtColor(crop, cv2.COLOR_RGB2LAB).reshape(-1, 3).astype(np.float32)
        _, labels, centers = cv2.kmeans(lab, 3, None, criteria, 1, cv2.KMEANS_PP_CENTERS)  # type: ignore[call-overload]
        light = int(np.argmax(centers[:, 0]))
        dark = int(np.argmin(centers[:, 0]))
        sel = np.isin(labels.reshape(crop.shape[:2]), [light, dark]).astype(np.uint8)
        mask[y0:y1, x0:x1] = cv2.dilate(sel, np.ones((5, 5), np.uint8))
    return mask


def lama_crops(
    rgb: np.ndarray, mask: np.ndarray, regions: list[tuple[int, int, int, int]]
) -> list[tuple[int, int, int, int]]:
    """Potongan konteks (area + margin setinggi area) per area; maksimal 2 sesuai kasus meme atas/bawah."""
    h, w = mask.shape
    crops = []
    for x0, y0, x1, y1 in regions[:2]:
        m = y1 - y0
        crops.append((max(0, x0 - m), max(0, y0 - m), min(w, x1 + m), min(h, y1 + m)))
    return crops


def inpaint(
    models: Models, rgb: np.ndarray, mask: np.ndarray, crops: list[tuple[int, int, int, int]], batch: bool
) -> np.ndarray:
    out = rgb.copy()
    imgs, masks = [], []
    for x0, y0, x1, y1 in crops:
        img = cv2.resize(rgb[y0:y1, x0:x1], (LAMA_SIZE, LAMA_SIZE), interpolation=cv2.INTER_AREA)
        msk = cv2.resize(mask[y0:y1, x0:x1], (LAMA_SIZE, LAMA_SIZE), interpolation=cv2.INTER_NEAREST)
        imgs.append(img.astype(np.float32).transpose(2, 0, 1) / 255.0)
        masks.append((msk > 0).astype(np.float32)[None])
    if not imgs:
        return out
    if batch:
        results = list(_run(models.lama, {"image": np.stack(imgs), "mask": np.stack(masks)}))
    else:
        results = [
            _run(models.lama, {"image": i[None], "mask": m[None]})[0]
            for i, m in zip(imgs, masks, strict=True)
        ]
    for (x0, y0, x1, y1), res in zip(crops, results, strict=True):
        patch = np.clip(res.transpose(1, 2, 0), 0, 255).astype(np.uint8)
        patch = cv2.resize(patch, (x1 - x0, y1 - y0), interpolation=cv2.INTER_CUBIC)
        region_mask = mask[y0:y1, x0:x1, None] > 0
        out[y0:y1, x0:x1] = np.where(region_mask, patch, out[y0:y1, x0:x1])
    return out


# ---------------------------------------------------------------- pengukuran


def peak_rss_mb() -> float:
    info = psutil.Process().memory_info()
    peak = getattr(info, "peak_wset", None) or info.rss  # peak_wset hanya ada di Windows
    return peak / 1024 / 1024


def run_once(models: Models, png: bytes, cfg: Config) -> tuple[dict[str, float], str]:
    t: dict[str, float] = {}
    s = time.perf_counter()
    rgb = normalize(png)
    t["normalize"] = time.perf_counter() - s
    s = time.perf_counter()
    boxes = detect(models, rgb)
    t["ocr_det"] = time.perf_counter() - s
    s = time.perf_counter()
    texts = recognize(models, rgb, boxes)
    t["ocr_rec"] = time.perf_counter() - s
    s = time.perf_counter()
    regions = group_regions(boxes, rgb.shape[0])
    mask = build_masks(rgb, regions)
    t["mask"] = time.perf_counter() - s
    s = time.perf_counter()
    inpaint(models, rgb, mask, lama_crops(rgb, mask, regions), cfg.lama_batch)
    t["inpaint"] = time.perf_counter() - s
    t["total"] = sum(t[k] for k in STAGES)
    return t, " ".join(texts)


def pct(values: list[float], q: float) -> float:
    ordered = sorted(values)
    k = (len(ordered) - 1) * q
    lo, hi = math.floor(k), math.ceil(k)
    return ordered[lo] + (ordered[hi] - ordered[lo]) * (k - lo)


def benchmark(cfg: Config, reps: int) -> dict[str, Any]:
    images = make_images()
    rss_before = psutil.Process().memory_info().rss / 1024 / 1024
    s = time.perf_counter()
    models = Models.load(cfg)
    load_s = time.perf_counter() - s
    s = time.perf_counter()
    run_once(models, images[0][0], cfg)  # warm-up (tidak dihitung)
    warmup_s = time.perf_counter() - s

    samples: dict[str, list[float]] = {k: [] for k in (*STAGES, "total")}
    accuracy: list[float] = []
    for _ in range(reps):
        for png, truth in images:
            t, text = run_once(models, png, cfg)
            for k, v in t.items():
                samples[k].append(v)
            accuracy.append(difflib.SequenceMatcher(None, text.upper(), truth).ratio())
    return {
        "config": cfg.__dict__ | {"label": cfg.label},
        "providers": models.lama.get_providers(),
        "reps": reps,
        "images": len(images),
        "load_s": round(load_s, 3),
        "warmup_s": round(warmup_s, 3),
        "median": {k: round(statistics.median(v), 3) for k, v in samples.items()},
        "p90": {k: round(pct(v, 0.9), 3) for k, v in samples.items()},
        "ocr_text_similarity_min": round(min(accuracy), 3),
        "ocr_text_similarity_mean": round(statistics.mean(accuracy), 3),
        "rss_before_mb": round(rss_before, 1),
        "peak_rss_mb": round(peak_rss_mb(), 1),
    }


def machine_info() -> dict[str, Any]:
    return {
        "platform": platform.platform(),
        "processor": platform.processor(),
        "physical_cores": psutil.cpu_count(logical=False),
        "logical_cores": psutil.cpu_count(logical=True),
        "ram_gb": round(psutil.virtual_memory().total / 1024**3, 1),
        "python": platform.python_version(),
        "onnxruntime": ort.__version__,
        "available_providers": ort.get_available_providers(),
    }


def print_table(results: list[dict[str, Any]]) -> None:
    head = (
        f"{'konfigurasi':<34}"
        + "".join(f"{k:>11}" for k in (*STAGES, "total"))
        + f"{'p90 total':>11}{'RAM MB':>9}{'OCR':>6}"
    )
    print(head)
    print("-" * len(head))
    for r in results:
        med = r["median"]
        print(
            f"{r['config']['label']:<34}"
            + "".join(f"{med[k]:>11.3f}" for k in (*STAGES, "total"))
            + f"{r['p90']['total']:>11.3f}{r['peak_rss_mb']:>9.0f}{r['ocr_text_similarity_mean']:>6.2f}"
        )


def main(argv: list[str] | None = None) -> int:
    p = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    p.add_argument("--provider", choices=sorted(PROVIDERS), default="cpu")
    p.add_argument("--threads", type=int, default=0, help="intra_op_num_threads (0 = bawaan ORT)")
    p.add_argument("--opt", choices=sorted(OPT_LEVELS), default="all")
    p.add_argument("--lama-batch", action="store_true", help="jalankan 2 potongan LaMa dalam satu batch")
    p.add_argument("--lama", choices=sorted(LAMA_MODELS), default="carve")
    p.add_argument("--reps", type=int, default=10)
    p.add_argument("--sweep", action="store_true", help="jalankan beberapa konfigurasi CPU, tiap satu proses")
    p.add_argument("--json", action="store_true", help="cetak hasil sebagai JSON saja (dipakai --sweep)")
    args = p.parse_args(argv)

    for model in (DET_MODEL, REC_MODEL, LAMA_MODELS[args.lama]):
        if not model.exists():
            print(f"Model tidak ada: {model.relative_to(VISION_DIR)}. Jalankan scripts/download-models.ps1.")
            return 1

    if args.sweep:
        physical = psutil.cpu_count(logical=False) or 4
        logical = psutil.cpu_count(logical=True) or physical
        configs = [
            ["--threads", "0", "--opt", "all"],
            ["--threads", str(physical), "--opt", "all"],
            ["--threads", str(logical), "--opt", "all"],
            ["--threads", str(physical), "--opt", "basic"],
            ["--threads", str(physical), "--opt", "all", "--lama-batch"],
            ["--threads", str(physical), "--opt", "all", "--lama", "opencv"],
        ]
        results = []
        for extra in configs:
            cmd = [
                sys.executable,
                __file__,
                "--json",
                "--reps",
                str(args.reps),
                "--provider",
                args.provider,
                *extra,
            ]
            proc = subprocess.run(cmd, capture_output=True, text=True, check=False)  # noqa: S603
            if proc.returncode != 0:
                print(proc.stderr[-2000:])
                return proc.returncode
            results.append(json.loads(proc.stdout.strip().splitlines()[-1]))
            print(f"selesai: {results[-1]['config']['label']}", file=sys.stderr)
        report: dict[str, Any] = {"machine": machine_info(), "results": results}
    else:
        cfg = Config(
            provider=args.provider,
            threads=args.threads,
            opt=args.opt,
            lama_batch=args.lama_batch,
            lama=args.lama,
        )
        result = benchmark(cfg, args.reps)
        if args.json:
            print(json.dumps(result))
            return 0
        report = {"machine": machine_info(), "results": [result]}

    RESULTS.mkdir(parents=True, exist_ok=True)
    stamp = time.strftime("%Y%m%d-%H%M%S")
    out = RESULTS / f"spike_k1-{args.provider}-{stamp}.json"
    out.write_text(json.dumps(report, indent=2), encoding="utf-8")
    print(json.dumps(report["machine"], indent=2))
    print_table(report["results"])
    for r in report["results"]:
        label = r["config"]["label"]
        print(f"{label}: muat model {r['load_s']} dtk, warm-up {r['warmup_s']} dtk, p90 {r['p90']}")
    print(f"hasil: {out.relative_to(VISION_DIR)}")
    return 0


if __name__ == "__main__":
    os.environ.setdefault("OMP_WAIT_POLICY", "PASSIVE")
    raise SystemExit(main())
