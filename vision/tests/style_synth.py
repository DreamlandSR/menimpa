"""Gambar teks sintetis berkunci untuk test estimasi gaya (T-20): gaya sebenarnya diketahui."""

from __future__ import annotations

import io
import math
from dataclasses import dataclass, field
from pathlib import Path

import cv2
import numpy as np
from PIL import Image, ImageDraw, ImageFilter, ImageFont

FONTS = Path(__file__).resolve().parents[2] / "fonts" / "files"
ANTON = FONTS / "anton" / "anton-regular.ttf"
TINOS = FONTS / "tinos" / "tinos-regular.ttf"


@dataclass
class Synth:
    lines: list[str]
    font: Path = ANTON
    size: int = 64
    fill: tuple[int, int, int] = (255, 255, 255)
    stroke: tuple[tuple[int, int, int], int] | None = None
    shadow: tuple[tuple[int, int, int], int, int, float] | None = None  # warna, dx, dy, blur (sigma)
    angle: float = 0.0  # derajat, positif = searah jarum jam
    align: str = "center"
    spacing: float = 1.15  # jarak garis dasar / ukuran
    background: tuple[int, int, int] = (40, 90, 160)
    canvas: tuple[int, int] = (900, 520)
    gradient: bool = False
    perspective: float = 1.0  # lebar tepi atas / lebar tepi bawah blok (trapesium), 1 = tanpa perspektif
    jpeg: int | None = None  # kualitas JPEG (artefak kompresi), None = tanpa


@dataclass
class Rendered:
    image: np.ndarray
    polygons: list[list[tuple[float, float]]]
    quad: list[tuple[float, float]]
    extra: dict[str, float] = field(default_factory=dict)


def _rotate(points: np.ndarray, angle: float, center: tuple[float, float]) -> np.ndarray:
    t = math.radians(angle)
    c, s = math.cos(t), math.sin(t)
    d = points - np.asarray(center)
    return np.stack([d[:, 0] * c - d[:, 1] * s, d[:, 0] * s + d[:, 1] * c], axis=1) + np.asarray(center)


def _apply(homography: np.ndarray, points: np.ndarray) -> np.ndarray:
    return cv2.perspectiveTransform(points.reshape(-1, 1, 2).astype(np.float64), homography).reshape(-1, 2)


def _warp(layer: Image.Image, homography: np.ndarray) -> Image.Image:
    arr = np.asarray(layer)
    out = cv2.warpPerspective(arr, homography, (arr.shape[1], arr.shape[0]), flags=cv2.INTER_CUBIC)
    return Image.fromarray(out, "RGBA")


def render(spec: Synth) -> Rendered:
    w, h = spec.canvas
    font = ImageFont.truetype(str(spec.font), spec.size)
    stroke_w = spec.stroke[1] if spec.stroke else 0
    boxes = [font.getbbox(t) for t in spec.lines]  # x0, y0, x1, y1 relatif titik asal (atas)
    widths = [b[2] - b[0] for b in boxes]
    block_w = max(widths)
    step = spec.size * spec.spacing
    total_h = step * (len(spec.lines) - 1) + (boxes[-1][3] - boxes[0][1])
    left = (w - block_w) / 2
    top = (h - total_h) / 2 - boxes[0][1]

    text_layer = Image.new("RGBA", (w, h), (0, 0, 0, 0))
    shadow_layer = Image.new("RGBA", (w, h), (0, 0, 0, 0))
    draw = ImageDraw.Draw(text_layer)
    sdraw = ImageDraw.Draw(shadow_layer)
    rects = []
    for i, (line, box, lw) in enumerate(zip(spec.lines, boxes, widths, strict=True)):
        if spec.align == "left":
            x = left
        elif spec.align == "right":
            x = left + block_w - lw
        else:
            x = left + (block_w - lw) / 2
        x -= box[0]
        y = top + i * step
        kwargs = {}
        if spec.stroke:
            kwargs = {"stroke_width": stroke_w, "stroke_fill": spec.stroke[0]}
        draw.text((x, y), line, font=font, fill=spec.fill, **kwargs)
        if spec.shadow:
            color, dx, dy, _ = spec.shadow
            sdraw.text((x + dx, y + dy), line, font=font, fill=color, **kwargs)
        rects.append((x + box[0], y + box[1], x + box[2], y + box[3]))

    if spec.shadow and spec.shadow[3] > 0:
        shadow_layer = shadow_layer.filter(ImageFilter.GaussianBlur(spec.shadow[3]))
    homography = np.eye(3)
    if spec.perspective != 1.0:
        qx0, qy0 = min(r[0] for r in rects), rects[0][1]
        qx1, qy1 = max(r[2] for r in rects), rects[-1][3]
        inset = (1 - spec.perspective) * (qx1 - qx0) / 2
        src = np.array([[qx0, qy0], [qx1, qy0], [qx1, qy1], [qx0, qy1]], np.float32)
        dst = np.array([[qx0 + inset, qy0], [qx1 - inset, qy0], [qx1, qy1], [qx0, qy1]], np.float32)
        homography = cv2.getPerspectiveTransform(src, dst)
        text_layer = _warp(text_layer, homography)
        shadow_layer = _warp(shadow_layer, homography)
    center = (w / 2, h / 2)
    if spec.angle:
        text_layer = text_layer.rotate(-spec.angle, Image.Resampling.BICUBIC, center=center)
        shadow_layer = shadow_layer.rotate(-spec.angle, Image.Resampling.BICUBIC, center=center)

    if spec.gradient:
        ramp = np.linspace(0, 1, h)[:, None, None]
        a = np.array(spec.background, np.float32)
        b = np.clip(a + 60, 0, 255)
        bg = np.broadcast_to(a * (1 - ramp) + b * ramp, (h, w, 3)).astype(np.uint8)
        base = Image.fromarray(np.ascontiguousarray(bg)).convert("RGBA")
    else:
        base = Image.new("RGBA", (w, h), (*spec.background, 255))
    base.alpha_composite(shadow_layer)
    base.alpha_composite(text_layer)

    pad = 0.12 * spec.size + stroke_w
    polygons = []
    for x0, y0, x1, y1 in rects:
        corners = np.array(
            [[x0 - pad, y0 - pad], [x1 + pad, y0 - pad], [x1 + pad, y1 + pad], [x0 - pad, y1 + pad]]
        )
        corners = _apply(homography, corners)
        polygons.append([(float(x), float(y)) for x, y in _rotate(corners, spec.angle, center)])
    qx0 = min(r[0] for r in rects)
    qx1 = max(r[2] for r in rects)
    quad = np.array([[qx0, rects[0][1]], [qx1, rects[0][1]], [qx1, rects[-1][3]], [qx0, rects[-1][3]]])
    quad = _apply(homography, quad)
    image = base.convert("RGB")
    if spec.jpeg is not None:
        buf = io.BytesIO()
        image.save(buf, "JPEG", quality=spec.jpeg)
        image = Image.open(io.BytesIO(buf.getvalue())).convert("RGB")
    return Rendered(
        np.asarray(image),
        polygons,
        [(float(x), float(y)) for x, y in _rotate(quad, spec.angle, center)],
    )
