"""Render label "Editan / Parodi" ke piksel ekspor (PRD US-17, T-25)."""

from __future__ import annotations

import json
import math
from dataclasses import dataclass
from pathlib import Path
from typing import Literal

import numpy as np
import skia
from PIL import Image

LABEL_TEXTS: dict[str, str] = {
    "editan_parodi": "Editan / Parodi",
    "parodi": "Parodi",
    "edited": "Edited",
}


@dataclass(frozen=True)
class LabelSpec:
    enabled: bool = True
    x: float = 0.98
    y: float = 0.98
    anchor: Literal["tl", "tr", "bl", "br"] = "br"
    size: float = 0.02
    opacity: float = 0.7
    text_key: Literal["editan_parodi", "parodi", "edited"] = "editan_parodi"


def _load_label_typeface(fonts_dir: Path | None) -> skia.Typeface:
    if fonts_dir is not None:
        manifest_path = fonts_dir / "manifest.json"
        if manifest_path.is_file():
            try:
                data = json.loads(manifest_path.read_text(encoding="utf-8"))
                by_id = {e.get("id"): e.get("file") for e in data.get("fonts", [])}
                for preferred in ("lato-bold", "inter-regular", "arimo-regular", "noto-sans-regular"):
                    rel = by_id.get(preferred)
                    if isinstance(rel, str):
                        candidate = (fonts_dir / rel).resolve()
                        if candidate.is_file() and candidate.is_relative_to(fonts_dir.resolve()):
                            tf = skia.Typeface.MakeFromFile(str(candidate))
                            if tf is not None:
                                return tf
            except (OSError, ValueError):
                pass
    return skia.Typeface.MakeDefault()


def burn_label(image: Image.Image, spec: LabelSpec, fonts_dir: Path | None = None) -> Image.Image:
    """Gambar label ke piksel gambar RGBA bila `spec.enabled` aktif."""
    if not spec.enabled:
        return image

    base = image.convert("RGBA")
    img_w, img_h = base.size
    text = LABEL_TEXTS.get(spec.text_key, LABEL_TEXTS["editan_parodi"])

    height = max(10.0, float(spec.size) * img_h)
    padding = height * 0.18
    font_size = max(1.0, height - padding * 2.0)

    typeface = _load_label_typeface(fonts_dir)
    font = skia.Font(typeface, font_size)
    font.setEdging(skia.Font.Edging.kAntiAlias)
    font.setSubpixel(True)

    text_w = float(font.measureText(text))
    width = max(1.0, text_w + padding * 2.0)

    anchor_x = float(spec.x) * img_w
    anchor_y = float(spec.y) * img_h
    right = spec.anchor in ("tr", "br")
    bottom = spec.anchor in ("bl", "br")
    box_x = anchor_x - width if right else anchor_x
    box_y = anchor_y - height if bottom else anchor_y

    surf_w = max(1, math.ceil(width))
    surf_h = max(1, math.ceil(height))
    surface = skia.Surface(surf_w, surf_h)
    canvas = surface.getCanvas()
    canvas.clear(skia.ColorTRANSPARENT)

    opacity = max(0.0, min(1.0, float(spec.opacity)))
    bg_alpha = round(255 * 0.55 * opacity)
    bg_paint = skia.Paint(
        AntiAlias=True,
        Color=skia.ColorSetARGB(bg_alpha, 0, 0, 0),
    )
    radius = height * 0.15
    rrect = skia.RRect.MakeRectXY(skia.Rect.MakeWH(width, height), radius, radius)
    canvas.drawRRect(rrect, bg_paint)

    metrics = font.getMetrics()
    # Pusatkan teks secara vertikal di dalam kotak tinggi `height`.
    baseline_y = (height - (metrics.fAscent + metrics.fDescent)) / 2.0
    text_paint = skia.Paint(
        AntiAlias=True,
        Color=skia.ColorSetARGB(round(255 * opacity), 255, 255, 255),
    )
    canvas.drawString(text, padding, baseline_y, font, text_paint)

    raw = np.asarray(surface.makeImageSnapshot().toarray(colorType=skia.ColorType.kRGBA_8888_ColorType))
    pill = Image.fromarray(raw, mode="RGBA")

    overlay = Image.new("RGBA", (img_w, img_h), (0, 0, 0, 0))
    overlay.paste(pill, (round(box_x), round(box_y)))
    return Image.alpha_composite(base, overlay)

