"""Masker teks per huruf (T-15, ARSITEKTUR §4.1).

Per area: potong dengan margin, klasterisasi warna (k-means di Lab) di sekitar poligon, lalu bandingkan tiap
klaster dengan pita latar di luar poligon. Klaster yang hampir tidak muncul di pita latar = bagian teks: isi
huruf, outline (cincin di sekeliling isi), serta bayangan jatuh/glow (piksel bukan-latar yang menempel pada
huruf). Gabungan klaster teks = masker per huruf; komponen yang tidak menyentuh poligon dibuang (huruf area
tetangga, bintik derau).

Bila keyakinan rendah (huruf terlalu kecil, tidak ada klaster yang tegas berbeda dari latar, atau
cakupan tidak wajar) masker jatuh ke "kotak" = poligon area, ditandai `low_confidence`, dan warna
dominan latar dilaporkan untuk metode Warna rata (T-16).

Fungsi murni: tidak menyimpan berkas atau log isi gambar.
"""

from __future__ import annotations

import math
import time
from collections.abc import Sequence
from dataclasses import dataclass, field

import cv2
import numpy as np

Point = tuple[float, float]

MAX_DILATE = 32
MIN_TEXT_HEIGHT = 10.0  # px; di bawah ini klaster warna tidak bisa dipercaya (ARSITEKTUR: huruf < ±10 px)
CLUSTERS = 6  # sengaja berlebih: latar gradien & tepi anti-alias boleh terpecah, pemisahnya rasio pita
MAX_SAMPLES = 30_000
TEXT_RATIO = 0.3  # klaster teks: frekuensi relatif di pita latar < 30 % frekuensinya di sekitar huruf
FAR_FROM_CLUSTERS = 30.0  # ΔE; piksel pita yang jauh dari semua klaster tidak ikut menghitung rasio
MIN_CONTRAST = 10.0  # ΔE minimum antara klaster teks dan latar
SMOOTH_BACKGROUND = (
    8.0  # ΔE median sisa pita latar terhadap permukaan kuadratik; di atas ini latar dianggap ramai
)
MIN_COVERAGE = 0.04
MAX_COVERAGE = 0.92


@dataclass(frozen=True)
class MaskRequest:
    id: int
    polygon: Sequence[Point]


@dataclass
class RegionMask:
    id: int
    bbox: tuple[int, int, int, int]  # x0, y0, x1, y1 (eksklusif), dalam piksel gambar
    low_confidence: bool
    reason: str | None
    parts: list[str]
    background: str  # warna dominan pita latar, #rrggbb
    pixels: int


@dataclass
class MaskResult:
    mask: np.ndarray  # uint8 HxW, 0/255
    regions: list[RegionMask]
    timings: dict[str, int] = field(default_factory=dict)


@dataclass
class _Analysis:
    text: np.ndarray | None  # uint8 0/1 pada potongan; None = jatuh ke kotak
    reason: str | None
    parts: list[str]
    background: str
    fill: np.ndarray | None = None  # uint8 0/1: klaster isi huruf (bagian dari `text`)


@dataclass
class CropAnalysis:
    """Hasil analisis satu area pada potongannya (dipakai estimasi gaya T-20)."""

    x0: int
    y0: int
    crop: np.ndarray  # RGB potongan asli
    poly: np.ndarray  # uint8 0/1 poligon area
    text: np.ndarray | None  # uint8 0/1 masker huruf (isi + outline + bayangan); None = keyakinan rendah
    fill: np.ndarray | None  # uint8 0/1 isi huruf
    reason: str | None
    parts: list[str]
    background: str
    height: float


def _disk(radius: int) -> np.ndarray:
    r = max(0, int(radius))
    return cv2.getStructuringElement(cv2.MORPH_ELLIPSE, (2 * r + 1, 2 * r + 1))


def _dilate(mask: np.ndarray, radius: int) -> np.ndarray:
    """Lebarkan masker 0/1 sejauh `radius` px (lingkaran). Jari-jari besar lewat distance transform: biayanya
    tidak bergantung pada jari-jari, jauh lebih cepat dari kernel elips besar untuk teks tinggi."""
    if radius <= 0:
        return mask
    if radius <= 4:
        return cv2.dilate(mask, _disk(radius))
    dist = cv2.distanceTransform((mask == 0).astype(np.uint8), cv2.DIST_L2, cv2.DIST_MASK_PRECISE)
    return (dist <= radius).astype(np.uint8)


def text_height(polygon: Sequence[Point]) -> float:
    """Sisi pendek persegi berotasi terkecil = perkiraan tinggi baris/kata."""
    (_, _), (w, h), _ = cv2.minAreaRect(np.asarray(polygon, np.float32))
    return float(min(w, h))


def _hex(rgb: np.ndarray) -> str:
    r, g, b = (int(np.clip(round(float(v)), 0, 255)) for v in rgb)
    return f"#{r:02x}{g:02x}{b:02x}"


def _fill(shape: tuple[int, int], polygons: Sequence[np.ndarray]) -> np.ndarray:
    out = np.zeros(shape, np.uint8)
    if polygons:
        cv2.fillPoly(out, [np.round(p).astype(np.int32) for p in polygons], 1)
    return out


def _kmeans(samples: np.ndarray, k: int) -> np.ndarray:
    cv2.setRNGSeed(12345)  # deterministik: masker yang sama untuk masukan yang sama
    criteria = (cv2.TERM_CRITERIA_EPS | cv2.TERM_CRITERIA_MAX_ITER, 25, 0.2)
    _, _, centers = cv2.kmeans(samples, k, None, criteria, 2, cv2.KMEANS_PP_CENTERS)  # type: ignore[call-overload]
    return centers.astype(np.float32)


def _nearest(lab: np.ndarray, centers: np.ndarray) -> tuple[np.ndarray, np.ndarray]:
    d = np.linalg.norm(lab[:, None, :] - centers[None, :, :], axis=2)
    return d.argmin(axis=1), d.min(axis=1)


def _background_fit(lab: np.ndarray, band: np.ndarray) -> np.ndarray:
    """Permukaan warna latar (kuadratik di x, y per kanal Lab) yang dipas dari pita latar.

    Latar gradien (umum di meme) membuat warna latar di tengah poligon tidak muncul di pita atas/bawah;
    dengan bekerja pada selisih terhadap permukaan ini, latar halus menjadi satu klaster dekat nol.
    """
    h, w = band.shape
    ys, xs = np.nonzero(band)
    if xs.size > 20_000:
        pick = np.random.default_rng(1).choice(xs.size, 20_000, replace=False)
        ys, xs = ys[pick], xs[pick]
    scale = float(max(h, w))

    def design(x: np.ndarray, y: np.ndarray) -> np.ndarray:
        x, y = x / scale, y / scale
        return np.stack([np.ones_like(x), x, y, x * x, x * y, y * y], axis=-1)

    coef, *_ = np.linalg.lstsq(design(xs.astype(np.float32), ys.astype(np.float32)), lab[ys, xs], rcond=None)
    gy, gx = np.mgrid[0:h, 0:w].astype(np.float32)
    return (design(gx, gy) @ coef.astype(np.float32)).astype(np.float32)


def _analyze(
    crop: np.ndarray, poly: np.ndarray, avoid: np.ndarray, height: float, pad: int, ring: int
) -> _Analysis:
    """Klasterisasi satu potongan. `poly`/`avoid` = masker 0/1 seukuran potongan."""
    near = _dilate(poly, pad)
    outer = _dilate(poly, pad + ring)
    band_all = (outer > 0) & (near == 0)
    band = band_all & (_dilate(avoid, pad) == 0)
    if band.sum() < max(60, 0.2 * band_all.sum()):
        band = band_all  # area lain menutupi hampir seluruh pita: pakai pita penuh

    lab = cv2.cvtColor(crop.astype(np.float32) / 255.0, cv2.COLOR_RGB2Lab).astype(np.float32)
    band_rgb = crop[band]
    background = _hex(np.median(band_rgb, axis=0)) if band_rgb.size else "#808080"

    if height < MIN_TEXT_HEIGHT:
        return _Analysis(None, "too_small", [], background)
    if band.sum() < 20:
        return _Analysis(None, "no_background", [], background)

    if band.sum() >= 30:
        # Latar halus (gradien): bekerja pada selisih terhadap permukaan latar. Latar ramai (foto,
        # bentuk-bentuk): permukaan tidak menjelaskan pita latar dan selisihnya justru memecah warna teks
        # yang sama, jadi pakai Lab mentah.
        residual = lab - _background_fit(lab, band)
        if float(np.median(np.linalg.norm(residual[band], axis=1))) <= SMOOTH_BACKGROUND:
            lab = residual
    near_px = lab[near > 0]
    band_px = lab[band]
    rng = np.random.default_rng(0)
    sample = (
        near_px
        if len(near_px) <= MAX_SAMPLES
        else near_px[rng.choice(len(near_px), MAX_SAMPLES, replace=False)]
    )
    k = max(2, min(CLUSTERS, len(sample) // 40))
    centers = _kmeans(np.ascontiguousarray(sample, np.float32), k)

    near_lbl, _ = _nearest(near_px, centers)
    band_lbl, band_dist = _nearest(band_px, centers)
    band_lbl = band_lbl[band_dist < FAR_FROM_CLUSTERS]
    if band_lbl.size < 20:
        return _Analysis(None, "no_background", [], background)

    f_near = np.bincount(near_lbl, minlength=k) / max(1, near_lbl.size)
    f_band = np.bincount(band_lbl, minlength=k) / max(1, band_lbl.size)
    ratio = f_band / np.maximum(f_near, 1e-9)
    is_text = (ratio < TEXT_RATIO) & (f_near > 0.002)
    if not is_text.any() or is_text.all():
        return _Analysis(None, "no_contrast", [], background)

    bg_centers = centers[~is_text]
    contrast = float(np.linalg.norm(centers[is_text][:, None] - bg_centers[None], axis=2).min(axis=1).max())
    if contrast < MIN_CONTRAST:
        return _Analysis(None, "no_contrast", [], background)

    labels = np.full(poly.shape, -1, np.int16)
    labels[near > 0] = near_lbl
    text = (np.isin(labels, np.flatnonzero(is_text)) & (near > 0)).astype(np.uint8)

    # Buang komponen yang tidak menyentuh poligon (huruf area tetangga) dan bintik derau.
    min_area = max(3, round((height / 25) ** 2))
    n, cc_raw, stats_raw, _ = cv2.connectedComponentsWithStats(text, connectivity=8)
    cc = np.asarray(cc_raw, np.int32)
    stats = np.asarray(stats_raw, np.int64)
    touching = np.zeros(n, bool)
    touching[np.unique(cc[(poly > 0) & (text > 0)])] = True
    keep = touching & (stats[:, cv2.CC_STAT_AREA] >= min_area)
    keep[0] = False
    text = keep[cc].astype(np.uint8)

    poly_area = max(1, int(poly.sum()))
    coverage = float((text & poly).sum()) / poly_area
    if coverage < MIN_COVERAGE or coverage > MAX_COVERAGE:
        return _Analysis(None, "unclear", [], background)

    parts, fill = _parts(text, labels, centers, np.flatnonzero(is_text), height)
    return _Analysis(text, None, parts, background, fill)


def _parts(
    text: np.ndarray, labels: np.ndarray, centers: np.ndarray, text_ids: np.ndarray, height: float
) -> tuple[list[str], np.ndarray]:
    """Bagian masker: isi (klaster paling 'dalam'), outline (cincin di sekeliling isi), bayangan/glow."""
    depth = cv2.distanceTransform(text, cv2.DIST_L2, 3)
    sizes = [int(((labels == c) & (text > 0)).sum()) for c in text_ids]
    # Klaster kecil (tepi anti-alias isi↔outline) bisa tampak "dalam" bila outline huruf rapat menyatu:
    # isi hanya dipilih dari klaster yang cukup besar.
    big = 0.2 * max(sizes)
    scores = []
    for c, n in zip(text_ids, sizes, strict=True):
        m = (labels == c) & (text > 0)
        scores.append(float(depth[m].mean()) if n >= big and n > 0 else -1.0)
    fill_id = int(text_ids[int(np.argmax(scores))])
    similar = [int(c) for c in text_ids if np.linalg.norm(centers[c] - centers[fill_id]) < 15.0]
    fill = (np.isin(labels, similar) & (text > 0)).astype(np.uint8)
    other = (text > 0) & (fill == 0)
    parts = ["fill"]
    if not other.any():
        return parts, fill

    ring_r = max(2, round(height * 0.12))
    ring = (_dilate(fill, ring_r) > 0) & (fill == 0)
    hug = (_dilate(fill, 2) > 0) & (fill == 0)
    if hug.any() and float((other & hug).sum()) / float(hug.sum()) > 0.4:
        parts.append("outline")
        rest = other & ~ring
    else:
        rest = other
    if rest.sum() > 0.05 * fill.sum():
        parts.append("shadow")
    return parts, fill


def _box(
    polygon: Sequence[Point], shape: tuple[int, int], dilate: int
) -> tuple[int, int, int, int, int, int, float]:
    """Potongan kerja satu area: (x0, y0, x1, y1, pad, ring, tinggi teks)."""
    pts = np.asarray(polygon, np.float32)
    h_img, w_img = shape
    height = text_height(polygon)
    pad = round(0.25 * height) + 2
    ring = max(6, round(0.35 * height))
    margin = pad + ring + dilate + 2
    x0 = max(0, math.floor(float(pts[:, 0].min())) - margin)
    y0 = max(0, math.floor(float(pts[:, 1].min())) - margin)
    x1 = min(w_img, math.ceil(float(pts[:, 0].max())) + margin + 1)
    y1 = min(h_img, math.ceil(float(pts[:, 1].max())) + margin + 1)
    return x0, y0, x1, y1, pad, ring, height


def analyze_region(
    rgb: np.ndarray, polygon: Sequence[Point], avoid: Sequence[Sequence[Point]] = ()
) -> CropAnalysis | None:
    """Analisis klaster satu area (tanpa pelebaran). None bila potongan kosong (area di luar gambar)."""
    x0, y0, x1, y1, pad, ring, height = _box(polygon, rgb.shape[:2], 0)
    if x1 - x0 < 2 or y1 - y0 < 2:
        return None
    offset = np.array([x0, y0], np.float32)
    shape = (y1 - y0, x1 - x0)
    poly = _fill(shape, [np.asarray(polygon, np.float32) - offset])
    avoid_mask = _fill(shape, [np.asarray(p, np.float32) - offset for p in avoid])
    crop = rgb[y0:y1, x0:x1]
    a = _analyze(crop, poly, avoid_mask, height, pad, ring)
    return CropAnalysis(x0, y0, crop, poly, a.text, a.fill, a.reason, a.parts, a.background, height)


def build_mask(
    rgb: np.ndarray,
    regions: Sequence[MaskRequest],
    avoid: Sequence[Sequence[Point]] = (),
    dilate: int = 0,
) -> MaskResult:
    """Masker biner seukuran gambar (gabungan semua area) + ringkasan per area."""
    t0 = time.perf_counter()
    h_img, w_img = rgb.shape[:2]
    dilate = int(np.clip(dilate, 0, MAX_DILATE))
    full = np.zeros((h_img, w_img), np.uint8)
    avoid_polys = [np.asarray(p, np.float32) for p in avoid]
    out: list[RegionMask] = []

    for region in regions:
        poly_pts = np.asarray(region.polygon, np.float32)
        x0, y0, x1, y1, pad, ring, height = _box(region.polygon, (h_img, w_img), dilate)
        if x1 - x0 < 2 or y1 - y0 < 2:
            out.append(RegionMask(region.id, (x0, y0, x0, y0), True, "empty", [], "#808080", 0))
            continue

        offset = np.array([x0, y0], np.float32)
        shape = (y1 - y0, x1 - x0)
        poly = _fill(shape, [poly_pts - offset])
        others = [p - offset for p in avoid_polys]
        avoid_mask = _fill(shape, others)
        analysis = _analyze(rgb[y0:y1, x0:x1], poly, avoid_mask, height, pad, ring)

        local = poly if analysis.text is None else analysis.text
        local = (_dilate(local, dilate) > 0).astype(np.uint8) * 255
        np.maximum(full[y0:y1, x0:x1], local, out=full[y0:y1, x0:x1])

        ys, xs = np.nonzero(local)
        bbox = (
            (x0 + int(xs.min()), y0 + int(ys.min()), x0 + int(xs.max()) + 1, y0 + int(ys.max()) + 1)
            if xs.size
            else (x0, y0, x0, y0)
        )
        out.append(
            RegionMask(
                id=region.id,
                bbox=bbox,
                low_confidence=analysis.text is None,
                reason=analysis.reason,
                parts=analysis.parts,
                background=analysis.background,
                pixels=int(xs.size),
            )
        )

    return MaskResult(full, out, {"mask_ms": round((time.perf_counter() - t0) * 1000)})
