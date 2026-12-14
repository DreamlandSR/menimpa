"""Indeks fitur & pencocokan font lokal (T-21, ARSITEKTUR §4.2).

Alur dua tahap agar cepat (≤ 2 dtk/area) namun akurat:
1. Indeks fitur per font (`build_font_index` → `/v1/fonts/index`): rasio x-height/cap-height, rasio tebal
   goresan, kepadatan tinta, lebar rata-rata & lebar per karakter ASCII, indikasi serif, dan miring.
2. Pencocokan (`match_fonts` → `/v1/fonts/match`):
   - Ambil masker isi (`analyze_region`) lalu luruskan (dewarp) sesuai sudut poligon.
   - Prafilter 219 font menjadi 30 kandidat terdekat berdasarkan fitur + perkiraan rasio aspek teks.
   - Render teks OCR pada 30 kandidat, samakan ukuran, lalu hitung skor IoU + jarak chamfer tepi.
   - Kembalikan top-5 beserta skor dan penanda `low_confidence`.

Fungsi murni: tidak menulis berkas atau mencatat isi gambar/teks.
"""

from __future__ import annotations

import json
import math
import time
from collections.abc import Sequence
from dataclasses import dataclass, field
from functools import lru_cache
from pathlib import Path

import cv2
import numpy as np
from PIL import Image, ImageDraw, ImageFont

from menimpa_vision.core.text_mask import Point, analyze_region

DEFAULT_TOP_K = 5
DEFAULT_PREFILTER = 30
TARGET_HEIGHT = 44
MAX_TARGET_WIDTH = 420
INDEX_RENDER_SIZE = 64
LOW_CONFIDENCE_SCORE = 0.42
ASCII_CHARS = "".join(chr(c) for c in range(32, 127))
_GRADIENT_KERNEL = np.ones((3, 3), dtype=np.uint8)


@dataclass(frozen=True)
class MatchLine:
    id: int
    polygon: Sequence[Point]
    text: str | None = None


@dataclass(frozen=True)
class MatchGroup:
    id: int
    lines: Sequence[MatchLine]


@dataclass(frozen=True)
class FontCandidate:
    id: str
    score: float


@dataclass
class GroupMatch:
    id: int
    candidates: list[FontCandidate]
    low_confidence: bool
    reason: str | None = None


@dataclass
class MatchResult:
    groups: list[GroupMatch]
    timings: dict[str, int] = field(default_factory=dict)


@dataclass(frozen=True)
class FontFeature:
    id: str
    path: Path
    category: str
    italic: bool
    weight: int
    x_cap_ratio: float
    desc_ratio: float
    stroke_ratio: float
    avg_width_ratio: float
    fill_density: float
    has_serif: float
    char_widths: dict[str, float]


@dataclass
class FontIndex:
    fonts: list[FontFeature]
    by_id: dict[str, FontFeature]
    feature_matrix: np.ndarray  # Nx4: stroke_ratio, fill_density, x_cap_ratio, has_serif
    built_ms: int


@lru_cache(maxsize=512)
def _load_font(path_str: str, size: int) -> ImageFont.FreeTypeFont:
    return ImageFont.truetype(path_str, size=size)


def _render_tight(font: ImageFont.FreeTypeFont, text: str) -> np.ndarray | None:
    """Render teks putih di latar hitam dan potong ketat ke piksel tinta."""
    if not text.strip():
        return None
    bbox = font.getbbox(text)
    if bbox is None:
        return None
    x0, y0, x1, y1 = bbox
    w = max(1, math.ceil(x1 - x0) + 4)
    h = max(1, math.ceil(y1 - y0) + 4)
    img = Image.new("L", (w, h), 0)
    draw = ImageDraw.Draw(img)
    draw.text((2 - x0, 2 - y0), text, fill=255, font=font)
    arr = np.asarray(img, dtype=np.uint8)
    ys, xs = np.where(arr >= 128)
    if ys.size == 0 or xs.size == 0:
        return None
    return (arr[ys.min() : ys.max() + 1, xs.min() : xs.max() + 1] >= 128).astype(np.uint8)


def _measure_font(entry: dict[str, object], fonts_dir: Path) -> FontFeature | None:
    rel = str(entry.get("file", ""))
    path = (fonts_dir / rel).resolve()
    if not path.is_file():
        return None
    font = _load_font(str(path), INDEX_RENDER_SIZE)

    cap_mask = _render_tight(font, "HOE")
    if cap_mask is None or cap_mask.shape[0] < 6:
        return None
    cap_h = float(cap_mask.shape[0])

    x_mask = _render_tight(font, "x")
    x_cap = float(x_mask.shape[0]) / cap_h if x_mask is not None else 0.72

    desc_mask = _render_tight(font, "Hpg")
    desc_ratio = max(0.0, (float(desc_mask.shape[0]) - cap_h) / cap_h) if desc_mask is not None else 0.24

    # Rasio tebal goresan dari distance transform pada huruf dasar.
    dt = cv2.distanceTransform(cap_mask, cv2.DIST_L2, 5)
    fg = dt[cap_mask > 0]
    stroke_ratio = float(2.0 * np.percentile(fg, 75) / cap_h) if fg.size > 0 else 0.14

    sample_mask = _render_tight(font, "HAMBURGEFONTS")
    fill_density = float(np.mean(sample_mask > 0)) if sample_mask is not None else 0.35

    char_widths: dict[str, float] = {}
    letters_w: list[float] = []
    for ch in ASCII_CHARS:
        adv = float(font.getlength(ch)) / cap_h
        char_widths[ch] = adv
        if ch.isalpha():
            letters_w.append(adv)
    avg_w = float(np.mean(letters_w)) if letters_w else 0.6

    category = str(entry.get("category", "sans"))
    has_serif = 1.0 if category == "serif" else 0.0

    return FontFeature(
        id=str(entry["id"]),
        path=path,
        category=category,
        italic=bool(entry.get("italic", False)),
        weight=int(entry.get("weight", 400) or 400),  # type: ignore[arg-type]
        x_cap_ratio=x_cap,
        desc_ratio=desc_ratio,
        stroke_ratio=stroke_ratio,
        avg_width_ratio=avg_w,
        fill_density=fill_density,
        has_serif=has_serif,
        char_widths=char_widths,
    )


def build_font_index(fonts_dir: Path) -> FontIndex:
    """Bangun indeks fitur untuk seluruh font aktif di `fonts/manifest.json`."""
    t0 = time.perf_counter()
    manifest_path = fonts_dir / "manifest.json"
    data = json.loads(manifest_path.read_text(encoding="utf-8"))
    features: list[FontFeature] = []
    for entry in data.get("fonts", []):
        feat = _measure_font(entry, fonts_dir)
        if feat is not None:
            features.append(feat)

    matrix = np.array(
        [[f.stroke_ratio, f.fill_density, f.x_cap_ratio, f.has_serif] for f in features],
        dtype=np.float32,
    )
    by_id = {f.id: f for f in features}
    built_ms = round((time.perf_counter() - t0) * 1000)
    return FontIndex(fonts=features, by_id=by_id, feature_matrix=matrix, built_ms=built_ms)


def _deskew_mask(mask: np.ndarray, polygon: Sequence[Point]) -> np.ndarray | None:
    """Putar masker isi agar mendatar sesuai sisi atas poligon, lalu potong ketat."""
    p0, p1 = polygon[0], polygon[1]
    angle_deg = math.degrees(math.atan2(p1[1] - p0[1], p1[0] - p0[0]))
    h, w = mask.shape[:2]
    if abs(angle_deg) > 0.5:
        rad = math.radians(abs(angle_deg))
        cos_a, sin_a = math.cos(rad), math.sin(rad)
        nw = max(w, math.ceil(w * cos_a + h * sin_a) + 2)
        nh = max(h, math.ceil(w * sin_a + h * cos_a) + 2)
        mat = cv2.getRotationMatrix2D((w / 2.0, h / 2.0), angle_deg, 1.0)
        mat[0, 2] += (nw - w) / 2.0
        mat[1, 2] += (nh - h) / 2.0
        rotated = cv2.warpAffine((mask * 255).astype(np.uint8), mat, (nw, nh), flags=cv2.INTER_LINEAR)
        binary = (rotated >= 128).astype(np.uint8)
    else:
        binary = (mask > 0).astype(np.uint8)

    ys, xs = np.where(binary > 0)
    if ys.size < 16 or xs.size < 16:
        return None
    cropped = binary[ys.min() : ys.max() + 1, xs.min() : xs.max() + 1]
    if cropped.shape[0] < 8 or cropped.shape[1] < 8:
        return None
    return cropped


def _text_height_scale(text: str, x_cap_ratio: float = 0.72, desc_ratio: float = 0.24) -> float:
    """Perkiraan tinggi kotak pembatas teks relatif terhadap tinggi huruf kapital."""
    has_upper_or_asc = any(c.isupper() or c.isdigit() or c in "bdfhklt!" for c in text)
    has_desc = any(c in "gjpqy," for c in text)
    base = 1.0 if has_upper_or_asc else x_cap_ratio
    return base + (desc_ratio if has_desc else 0.0)


def _is_slanted(mask: np.ndarray) -> bool:
    """Deteksi cepat apakah huruf miring/italic dari selisih ketajaman proyeksi vertikal saat digeser."""
    h, w = mask.shape[:2]
    if h < 12 or w < 12:
        return False
    upright = float(np.var(np.sum(mask, axis=0)))
    shear = np.array([[1.0, 0.20, 0.0], [0.0, 1.0, 0.0]], dtype=np.float32)
    sheared = cv2.warpAffine(mask, shear, (w + int(0.25 * h), h), flags=cv2.INTER_NEAREST)
    slanted = float(np.var(np.sum(sheared, axis=0)))
    return slanted > upright * 1.15


def _query_features(mask: np.ndarray, text: str) -> tuple[float, float, bool]:
    """Kembalikan (stroke_ratio_raw, aspect_ratio_raw, slanted) dari masker datar."""
    h, w = mask.shape[:2]
    dt = cv2.distanceTransform(mask, cv2.DIST_L2, 5)
    fg = dt[mask > 0]
    stroke_ratio = float(2.0 * np.percentile(fg, 75) / h) if fg.size > 0 else 0.14
    aspect = float(w / h)
    return stroke_ratio, aspect, _is_slanted(mask)


def _expected_aspect(feature: FontFeature, text: str) -> float:
    total = sum(feature.char_widths.get(ch, feature.avg_width_ratio) for ch in text)
    scale = _text_height_scale(text, feature.x_cap_ratio, feature.desc_ratio)
    return max(0.3, total / scale)


def _prefilter(
    index: FontIndex,
    pool: list[FontFeature],
    q_stroke: float,
    q_aspect: float,
    q_slanted: bool,
    text: str,
    limit: int,
) -> list[FontFeature]:
    if len(pool) <= limit:
        return pool
    scores: list[tuple[float, int]] = []
    for i, feat in enumerate(pool):
        exp_aspect = _expected_aspect(feat, text)
        scale = _text_height_scale(text, feat.x_cap_ratio, feat.desc_ratio)
        exp_stroke = feat.stroke_ratio / scale
        stroke_err = abs(exp_stroke - q_stroke) / max(q_stroke, 0.05)
        aspect_err = abs(exp_aspect - q_aspect) / max(q_aspect, 0.50)
        italic_err = 0.0 if feat.italic == q_slanted else 0.5
        dist = 0.75 * aspect_err + 0.15 * stroke_err + 0.10 * italic_err
        scores.append((dist, i))
    scores.sort(key=lambda item: item[0])
    return [pool[i] for _, i in scores[:limit]]


def _compare_pair(
    q_bin: np.ndarray,
    q_edges: np.ndarray,
    dt_q: np.ndarray,
    q_aspect: float,
    cand_mask: np.ndarray,
) -> float:
    ch, cw = cand_mask.shape[:2]
    th, tw = q_bin.shape[:2]
    c_aspect = float(cw / max(1, ch))
    c_resized = cv2.resize((cand_mask * 255).astype(np.uint8), (tw, th), interpolation=cv2.INTER_AREA)
    c_bin = (c_resized >= 128).astype(np.uint8)

    union = int(np.sum(q_bin | c_bin))
    if union == 0:
        return 0.0
    iou = float(np.sum(q_bin & c_bin)) / union

    c_edges = cv2.morphologyEx(c_bin, cv2.MORPH_GRADIENT, _GRADIENT_KERNEL)
    q_edge_px = q_edges > 0
    c_edge_px = c_edges > 0
    if not np.any(q_edge_px) or not np.any(c_edge_px):
        return iou * 0.5

    fwd = float(np.mean(dt_q[c_edge_px]))
    dt_c = cv2.distanceTransform(1 - c_edges, cv2.DIST_L2, 3)
    bwd = float(np.mean(dt_c[q_edge_px]))
    chamfer = 0.5 * (fwd + bwd)
    chamfer_score = math.exp(-chamfer / (0.09 * th))

    aspect_diff = abs(c_aspect - q_aspect) / max(q_aspect, 0.5)
    aspect_penalty = 0.15 * min(1.0, aspect_diff)
    return max(0.0, min(1.0, 0.35 * iou + 0.65 * chamfer_score - aspect_penalty))


def _match_line(
    rgb: np.ndarray,
    line: MatchLine,
    avoid: Sequence[Point] | Sequence[Sequence[Point]],
    index: FontIndex,
    pool: list[FontFeature],
    prefilter_k: int,
) -> tuple[dict[str, float] | None, str | None]:
    text = (line.text or "").strip()
    if not text:
        return None, "no_text"

    crop = analyze_region(rgb, line.polygon, avoid)  # type: ignore[arg-type]
    if crop is None or crop.fill is None:
        return None, (crop.reason if crop is not None else None) or "no_fill"

    q_mask = _deskew_mask(crop.fill, line.polygon)
    if q_mask is None:
        return None, "too_small"

    q_stroke, q_aspect, q_slanted = _query_features(q_mask, text)
    shortlisted = _prefilter(index, pool, q_stroke, q_aspect, q_slanted, text, prefilter_k)

    qh, qw = q_mask.shape[:2]
    q_raw_aspect = float(qw / max(1, qh))
    tw = max(16, min(MAX_TARGET_WIDTH, round(TARGET_HEIGHT * qw / max(1, qh))))
    q_resized = cv2.resize((q_mask * 255).astype(np.uint8), (tw, TARGET_HEIGHT), interpolation=cv2.INTER_AREA)
    q_bin = (q_resized >= 128).astype(np.uint8)
    q_edges = cv2.morphologyEx(q_bin, cv2.MORPH_GRADIENT, _GRADIENT_KERNEL)
    dt_q = cv2.distanceTransform(1 - q_edges, cv2.DIST_L2, 3)

    scores: dict[str, float] = {}
    for feat in shortlisted:
        font = _load_font(str(feat.path), INDEX_RENDER_SIZE)
        cand_mask = _render_tight(font, text)
        if cand_mask is None:
            continue
        scores[feat.id] = _compare_pair(q_bin, q_edges, dt_q, q_raw_aspect, cand_mask)

    if not scores:
        return None, "render_empty"
    return scores, None


def match_fonts(
    rgb: np.ndarray,
    groups: Sequence[MatchGroup],
    index: FontIndex,
    *,
    avoid: Sequence[Sequence[Point]] = (),
    font_ids: Sequence[str] | None = None,
    top_k: int = DEFAULT_TOP_K,
    prefilter_k: int = DEFAULT_PREFILTER,
) -> MatchResult:
    """Cocokkan font untuk tiap kelompok teks → top-k kandidat + skor + `low_confidence`."""
    t0 = time.perf_counter()
    if font_ids is not None:
        allowed = set(font_ids)
        pool = [f for f in index.fonts if f.id in allowed]
    else:
        pool = list(index.fonts)

    fallback_ids = [f.id for f in pool[:top_k]]
    out: list[GroupMatch] = []

    for group in groups:
        if not pool:
            out.append(GroupMatch(id=group.id, candidates=[], low_confidence=True, reason="no_fonts"))
            continue

        # Pilih maksimal 2 baris terpanjang yang memiliki teks agar waktu tetap ≤ 2 dtk/area.
        candidates_lines = sorted(
            [ln for ln in group.lines if (ln.text or "").strip()],
            key=lambda ln: len((ln.text or "").strip()),
            reverse=True,
        )[:2]

        line_scores: list[dict[str, float]] = []
        last_reason: str | None = None
        for ln in candidates_lines:
            sc, reason = _match_line(rgb, ln, avoid, index, pool, prefilter_k)
            if sc is not None:
                line_scores.append(sc)
            elif reason is not None:
                last_reason = reason

        if not line_scores:
            out.append(
                GroupMatch(
                    id=group.id,
                    candidates=[FontCandidate(id=fid, score=0.0) for fid in fallback_ids],
                    low_confidence=True,
                    reason=last_reason or "no_text",
                )
            )
            continue

        combined: dict[str, float] = {}
        all_ids = {fid for sc in line_scores for fid in sc}
        for fid in all_ids:
            vals = [sc[fid] for sc in line_scores if fid in sc]
            combined[fid] = sum(vals) / len(vals)

        ranked = sorted(combined.items(), key=lambda item: item[1], reverse=True)[:top_k]
        top_score = ranked[0][1] if ranked else 0.0
        low_conf = top_score < LOW_CONFIDENCE_SCORE
        out.append(
            GroupMatch(
                id=group.id,
                candidates=[FontCandidate(id=fid, score=round(sc, 4)) for fid, sc in ranked],
                low_confidence=low_conf,
                reason="low_similarity" if low_conf else None,
            )
        )

    match_ms = round((time.perf_counter() - t0) * 1000)
    return MatchResult(groups=out, timings={"match_ms": match_ms})
