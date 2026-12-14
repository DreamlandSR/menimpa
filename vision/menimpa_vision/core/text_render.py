"""Render teks akurat di server dengan uharfbuzz + skia-python + warp perspektif (T-23, ARSITEKTUR §4.2).

Logika pematahan baris (`wrap_lines`) & pencarian biner auto-fit (`fit_text`) mencerminkan
`resources/js/lib/fit-text.ts` dan dijaga test kontrak bersama.
Fungsi murni: tidak menulis berkas atau mencatat teks/isi gambar.
"""

from __future__ import annotations

import math
import re
import time
from collections.abc import Callable, Sequence
from dataclasses import dataclass, field
from functools import lru_cache
from pathlib import Path
from typing import Any

import cv2
import numpy as np
import skia
import uharfbuzz as _hb

from menimpa_vision.core.texture import TextureProfile, apply_texture

hb: Any = _hb

Point = tuple[float, float]


@dataclass(frozen=True)
class StrokeSpec:
    color: str
    width: float


@dataclass(frozen=True)
class ShadowSpec:
    color: str
    dx: float
    dy: float
    blur: float


@dataclass(frozen=True)
class TextRenderSpec:
    text: str
    quad: Sequence[Point]
    font_path: Path
    fill: str
    stroke: StrokeSpec | None = None
    shadow: ShadowSpec | None = None
    align: str = "center"
    uppercase: bool = False
    tracking: float = 0.0
    line_height: float = 1.1
    fit_mode: str = "auto"
    fit_size: float = 32.0
    fit_min_size: float = 12.0
    texture_strength: float = 0.0
    texture_profile: TextureProfile | None = None
    background_rgb: np.ndarray | None = None


@dataclass(frozen=True)
class FitTextResult:
    size: float
    lines: list[str]
    text: str
    overflow: bool
    missing_glyphs: list[str]


@dataclass
class TextRenderResult:
    png: bytes
    x: int
    y: int
    width: int
    height: int
    font_size: float
    lines: list[str]
    overflow: bool
    missing_glyphs: list[str]
    timings: dict[str, int] = field(default_factory=dict)


@dataclass
class _ShapedLine:
    glyphs: list[int]
    xs: list[float]
    ys: list[float]
    advance: float
    missing: list[str]


@lru_cache(maxsize=64)
def _load_hb_font(path_str: str) -> tuple[Any, int]:
    face = hb.Face(hb.Blob.from_file_path(path_str))
    font = hb.Font(face)
    return font, int(face.upem)


@lru_cache(maxsize=64)
def _load_skia_typeface(path_str: str) -> Any:
    return skia.Typeface.MakeFromFile(path_str)


def _shape_line(font_path: Path, text: str, size: float, tracking: float) -> _ShapedLine:
    if not text:
        return _ShapedLine([], [], [], 0.0, [])
    hb_font, upem = _load_hb_font(str(font_path))
    scale = size / max(1, upem)
    buf = hb.Buffer()
    buf.add_str(text)
    buf.guess_segment_properties()
    hb.shape(hb_font, buf, {"kern": True, "liga": True})

    x = 0.0
    glyphs: list[int] = []
    xs: list[float] = []
    ys: list[float] = []
    missing: list[str] = []
    seen_missing: set[str] = set()
    infos = list(buf.glyph_infos)
    positions = list(buf.glyph_positions)
    track_px = tracking * size

    for idx, (info, pos) in enumerate(zip(infos, positions, strict=True)):
        gid = int(info.codepoint)
        glyphs.append(gid)
        xs.append(x + float(pos.x_offset) * scale)
        ys.append(-float(pos.y_offset) * scale)
        x += float(pos.x_advance) * scale
        if idx < len(infos) - 1:
            x += track_px
        if gid == 0:
            cluster = int(info.cluster)
            if 0 <= cluster < len(text):
                ch = text[cluster]
                if not ch.isspace() and ch not in seen_missing:
                    seen_missing.add(ch)
                    missing.append(ch)

    return _ShapedLine(glyphs, xs, ys, max(0.0, x), missing)


def wrap_lines(
    text: str,
    max_width: float,
    measure: Callable[[str], float],
) -> tuple[list[str], float]:
    """Pecah teks menjadi baris-baris yang muat di `max_width`, menghormati `\\n` manual."""
    paragraphs = re.split(r"\r?\n", text)
    lines: list[str] = []
    max_line_width = 0.0

    for para in paragraphs:
        trimmed = para.strip()
        if trimmed == "":
            lines.append("")
            continue
        words = trimmed.split()
        current = ""

        for word in words:
            candidate = f"{current} {word}" if current else word
            if measure(candidate) <= max_width + 0.5:
                current = candidate
                continue
            if current:
                lines.append(current)
                max_line_width = max(max_line_width, measure(current))
                current = ""
            if measure(word) <= max_width + 0.5:
                current = word
                continue
            chunk = ""
            for ch in word:
                nxt = chunk + ch
                if chunk and measure(nxt) > max_width + 0.5:
                    lines.append(chunk)
                    max_line_width = max(max_line_width, measure(chunk))
                    chunk = ch
                else:
                    chunk = nxt
            current = chunk

        if current:
            lines.append(current)
            max_line_width = max(max_line_width, measure(current))

    return lines, max_line_width


def fit_text(
    text: str,
    width: float,
    height: float,
    *,
    mode: str,
    size: float,
    min_size: float,
    line_height: float,
    tracking: float,
    uppercase: bool,
    measure_width: Callable[[str, float, float], float],
) -> FitTextResult:
    """Hitung ukuran font (auto-fit pencarian biner atau tetap), pematahan baris, dan status overflow."""
    display = text.upper() if uppercase else text
    w = max(8.0, width)
    h = max(8.0, height)
    lh = max(0.5, line_height)
    min_sz = max(4.0, min_size)

    def evaluate(sz: float) -> tuple[list[str], float, bool]:
        lines, max_lw = wrap_lines(display, w, lambda line: measure_width(line, sz, tracking))
        total_h = len(lines) * sz * lh
        fits = total_h <= h + 0.5 and max_lw <= w + 0.5
        return lines, max_lw, fits

    if mode == "fixed":
        sz = max(4.0, size)
        lines, _max_lw, fits = evaluate(sz)
        return FitTextResult(
            size=round(sz, 1),
            lines=lines,
            text="\n".join(lines),
            overflow=not fits,
            missing_glyphs=[],
        )

    lo = min_sz
    hi = max(lo, min(2000.0, h))
    best_size = lo
    _, _, initial_fits = evaluate(lo)

    if initial_fits:
        for _ in range(18):
            mid = (lo + hi) / 2.0
            _, _, fits = evaluate(mid)
            if fits:
                best_size = mid
                lo = mid
            else:
                hi = mid

    final_size = math.floor(best_size * 10.0) / 10.0
    final_lines, _max_lw, final_fits = evaluate(final_size)
    return FitTextResult(
        size=final_size,
        lines=final_lines,
        text="\n".join(final_lines),
        overflow=not final_fits,
        missing_glyphs=[],
    )


def _parse_hex(hex_color: str) -> tuple[int, int, int, int]:
    raw = hex_color.lstrip("#")
    r = int(raw[0:2], 16)
    g = int(raw[2:4], 16)
    b = int(raw[4:6], 16)
    a = int(raw[6:8], 16) if len(raw) == 8 else 255
    return r, g, b, a


def _frame_size(quad: Sequence[Point]) -> tuple[float, float]:
    tl, tr, br, bl = quad[0], quad[1], quad[2], quad[3]
    w = (math.hypot(tr[0] - tl[0], tr[1] - tl[1]) + math.hypot(br[0] - bl[0], br[1] - bl[1])) / 2.0
    h = (math.hypot(bl[0] - tl[0], bl[1] - tl[1]) + math.hypot(br[0] - tr[0], br[1] - tr[1])) / 2.0
    return max(8.0, w), max(8.0, h)


def render_text(spec: TextRenderSpec) -> TextRenderResult:
    """Render teks dengan uharfbuzz + skia, lalu warp ke perspektif `spec.quad` menjadi PNG RGBA."""
    t0 = time.perf_counter()
    box_w, box_h = _frame_size(spec.quad)

    def measure(line: str, sz: float, tr: float) -> float:
        return _shape_line(spec.font_path, line, sz, tr).advance

    fit = fit_text(
        spec.text,
        box_w,
        box_h,
        mode=spec.fit_mode,
        size=spec.fit_size,
        min_size=spec.fit_min_size,
        line_height=spec.line_height,
        tracking=spec.tracking,
        uppercase=spec.uppercase,
        measure_width=measure,
    )

    shaped_lines = [_shape_line(spec.font_path, ln, fit.size, spec.tracking) for ln in fit.lines]
    missing: list[str] = []
    seen_m: set[str] = set()
    for sl in shaped_lines:
        for ch in sl.missing:
            if ch not in seen_m:
                seen_m.add(ch)
                missing.append(ch)

    typeface = _load_skia_typeface(str(spec.font_path))
    sk_font = skia.Font(typeface, fit.size)
    sk_font.setSubpixel(True)
    sk_font.setEdging(skia.Font.Edging.kAntiAlias)
    metrics = sk_font.getMetrics()
    ascent = abs(float(metrics.fAscent))
    descent = abs(float(metrics.fDescent))

    step = fit.size * max(0.5, spec.line_height)
    total_h = max(0, len(shaped_lines) - 1) * step + ascent + descent
    start_y = (box_h - total_h) / 2.0 + ascent

    path = skia.Path()
    for i, sl in enumerate(shaped_lines):
        if spec.align == "left":
            ox = 0.0
        elif spec.align == "right":
            ox = box_w - sl.advance
        else:
            ox = (box_w - sl.advance) / 2.0
        oy = start_y + i * step
        for gid, gx, gy in zip(sl.glyphs, sl.xs, sl.ys, strict=True):
            glyph = sk_font.getPath(gid)
            if glyph is not None:
                path.addPath(glyph, ox + gx, oy + gy)

    uw = max(1, math.ceil(box_w))
    uh = max(1, math.ceil(box_h))
    rgba = np.zeros((uh, uw, 4), dtype=np.uint8)
    surface = skia.Surface(rgba, colorType=skia.kRGBA_8888_ColorType, alphaType=skia.kPremul_AlphaType)
    canvas = surface.getCanvas()

    if spec.shadow is not None:
        sr, sg, sb, sa = _parse_hex(spec.shadow.color)
        blur_sigma = max(0.0, spec.shadow.blur * 0.5)
        sh_paint = skia.Paint(
            AntiAlias=True,
            Style=skia.Paint.kStrokeAndFill_Style if spec.stroke else skia.Paint.kFill_Style,
            StrokeWidth=(spec.stroke.width * 2.0) if spec.stroke else 0.0,
            StrokeJoin=skia.Paint.kRound_Join,
            Color=skia.Color(sr, sg, sb, sa),
            MaskFilter=skia.MaskFilter.MakeBlur(skia.kNormal_BlurStyle, blur_sigma)
            if blur_sigma > 0.05
            else None,
        )
        canvas.save()
        canvas.translate(spec.shadow.dx, spec.shadow.dy)
        canvas.drawPath(path, sh_paint)
        canvas.restore()

    if spec.stroke is not None and spec.stroke.width > 0:
        tr, tg, tb, ta = _parse_hex(spec.stroke.color)
        st_paint = skia.Paint(
            AntiAlias=True,
            Style=skia.Paint.kStroke_Style,
            StrokeWidth=spec.stroke.width * 2.0,
            StrokeJoin=skia.Paint.kRound_Join,
            StrokeCap=skia.Paint.kRound_Cap,
            Color=skia.Color(tr, tg, tb, ta),
        )
        canvas.drawPath(path, st_paint)

    fr, fg, fb, fa = _parse_hex(spec.fill)
    fill_paint = skia.Paint(AntiAlias=True, Style=skia.Paint.kFill_Style, Color=skia.Color(fr, fg, fb, fa))
    canvas.drawPath(path, fill_paint)
    surface.flushAndSubmit()

    # Un-premultiply alpha sebelum warp agar tepi tidak menghitam.
    alpha = rgba[:, :, 3:4].astype(np.float32) / 255.0
    straight = rgba.astype(np.float32)
    mask_nz = alpha[:, :, 0] > 0
    straight[mask_nz, :3] = np.clip(straight[mask_nz, :3] / alpha[mask_nz], 0, 255)

    min_x = math.floor(min(p[0] for p in spec.quad))
    min_y = math.floor(min(p[1] for p in spec.quad))
    max_x = math.ceil(max(p[0] for p in spec.quad))
    max_y = math.ceil(max(p[1] for p in spec.quad))
    out_w = max(1, max_x - min_x)
    out_h = max(1, max_y - min_y)

    src = np.array([[0.0, 0.0], [box_w, 0.0], [box_w, box_h], [0.0, box_h]], dtype=np.float32)
    dst = np.array([[p[0] - min_x, p[1] - min_y] for p in spec.quad], dtype=np.float32)
    homography = cv2.getPerspectiveTransform(src, dst)
    warped = cv2.warpPerspective(
        straight.astype(np.uint8),
        homography,
        (out_w, out_h),
        flags=cv2.INTER_LINEAR,
        borderMode=cv2.BORDER_CONSTANT,
        borderValue=(0, 0, 0, 0),
    )

    if spec.texture_profile is not None and spec.background_rgb is not None and spec.texture_strength > 0:
        warped = apply_texture(warped, spec.background_rgb, spec.texture_profile, spec.texture_strength)

    ok, encoded = cv2.imencode(".png", cv2.cvtColor(warped, cv2.COLOR_RGBA2BGRA))
    if not ok:
        raise RuntimeError("gagal mengodekan PNG")

    render_ms = round((time.perf_counter() - t0) * 1000)
    return TextRenderResult(
        png=encoded.tobytes(),
        x=min_x,
        y=min_y,
        width=out_w,
        height=out_h,
        font_size=fit.size,
        lines=fit.lines,
        overflow=fit.overflow,
        missing_glyphs=missing,
        timings={"render_ms": render_ms},
    )
