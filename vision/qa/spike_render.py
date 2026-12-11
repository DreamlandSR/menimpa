"""Spike T-06: render teks dengan uharfbuzz + skia-python dibandingkan Pillow.

Merender "SAAT KAMU ÉNÄK" dengan Anton (OFL): kerning, stroke 6 px dengan join bulat, bayangan, anti-alias.
Hasil: gambar perbandingan + angka (kerning, waktu, diakritik) di qa/results/ (tidak di-commit).

Pemakaian (dari folder vision/):
  python qa/spike_render.py
Font diunduh sekali ke qa/cache/ dari google/fonts pada commit terkunci dan dicek SHA-256-nya.
"""

from __future__ import annotations

import hashlib
import json
import statistics
import time
import urllib.request
from dataclasses import dataclass
from pathlib import Path
from typing import Any

import numpy as np
import skia
import uharfbuzz as _hb
from PIL import Image, ImageDraw, ImageFilter, ImageFont, features

VISION_DIR = Path(__file__).resolve().parent.parent
CACHE = VISION_DIR / "qa" / "cache"
RESULTS = VISION_DIR / "qa" / "results"

FONT_COMMIT = "cee74d7ca45d66d5c1878c828645c862f2788d2d"
FONT_URL = f"https://raw.githubusercontent.com/google/fonts/{FONT_COMMIT}/ofl/anton/Anton-Regular.ttf"
FONT_SHA256 = "a4ba3a92350ebb031da0cb47630ac49eb265082ca1bc0450442f4a83ab947cab"
FONT_PATH = CACHE / "Anton-Regular.ttf"

# uharfbuzz adalah modul terkompilasi tanpa stub tipe.
hb: Any = _hb

TEXT = "SAAT KAMU ÉNÄK"
SIZE = 140
STROKE = 6
SHADOW_OFFSET = (6, 8)
SHADOW_BLUR = 4.0
FILL = (255, 255, 255)
OUTLINE = (0, 0, 0)
CANVAS = (1100, 260)
ORIGIN = (40, 200)  # titik awal baseline


def ensure_font() -> Path:
    if FONT_PATH.exists() and hashlib.sha256(FONT_PATH.read_bytes()).hexdigest() == FONT_SHA256:
        return FONT_PATH
    CACHE.mkdir(parents=True, exist_ok=True)
    with urllib.request.urlopen(FONT_URL, timeout=60) as resp:
        data = resp.read()
    digest = hashlib.sha256(data).hexdigest()
    if digest != FONT_SHA256:
        raise RuntimeError(f"Checksum font tidak cocok: {digest}")
    FONT_PATH.write_bytes(data)
    return FONT_PATH


def background() -> np.ndarray:
    """Latar gradien bertekstur agar bayangan & tepi terlihat."""
    w, h = CANVAS
    yy, xx = np.mgrid[0:h, 0:w].astype(np.float32)
    rng = np.random.default_rng(6)
    base = np.stack([90 + xx / w * 120, 140 + yy / h * 60, 200 - xx / w * 80], axis=-1)
    base += rng.normal(0, 6, base.shape)
    return np.clip(base, 0, 255).astype(np.uint8)


# ---------------------------------------------------------------- HarfBuzz + Skia


@dataclass
class Shaped:
    glyphs: list[int]
    xs: list[float]
    ys: list[float]
    advance: float


def shape(font_path: Path, text: str, size: float, kern: bool = True) -> Shaped:
    face = hb.Face(hb.Blob.from_file_path(str(font_path)))
    font = hb.Font(face)
    scale = size / face.upem
    buf = hb.Buffer()
    buf.add_str(text)
    buf.guess_segment_properties()
    hb.shape(font, buf, {"kern": kern, "liga": True})
    x = 0.0
    glyphs, xs, ys = [], [], []
    for info, pos in zip(buf.glyph_infos, buf.glyph_positions, strict=True):
        glyphs.append(info.codepoint)
        xs.append(x + pos.x_offset * scale)
        ys.append(-pos.y_offset * scale)  # sumbu y HarfBuzz ke atas, skia ke bawah
        x += pos.x_advance * scale
    return Shaped(glyphs, xs, ys, x)


def text_path(font_path: Path, shaped: Shaped, size: float, origin: tuple[float, float]) -> skia.Path:
    typeface = skia.Typeface.MakeFromFile(str(font_path))
    font = skia.Font(typeface, size)
    font.setSubpixel(True)
    font.setEdging(skia.Font.Edging.kAntiAlias)
    path = skia.Path()
    for gid, gx, gy in zip(shaped.glyphs, shaped.xs, shaped.ys, strict=True):
        glyph = font.getPath(gid)
        if glyph is not None:
            path.addPath(glyph, origin[0] + gx, origin[1] + gy)
    return path


def render_skia(bg: np.ndarray, font_path: Path, kern: bool = True) -> np.ndarray:
    h, w = bg.shape[:2]
    rgba = np.dstack([bg, np.full((h, w), 255, np.uint8)]).copy()
    surface = skia.Surface(rgba, colorType=skia.kRGBA_8888_ColorType, alphaType=skia.kPremul_AlphaType)
    canvas = surface.getCanvas()
    path = text_path(font_path, shape(font_path, TEXT, SIZE, kern), SIZE, ORIGIN)

    stroke = skia.Paint(
        AntiAlias=True,
        Style=skia.Paint.kStroke_Style,
        StrokeWidth=STROKE * 2,  # separuh lebar tertutup isi -> 6 px terlihat di luar
        StrokeJoin=skia.Paint.kRound_Join,
        StrokeCap=skia.Paint.kRound_Cap,
        Color=skia.Color(*OUTLINE),
    )
    shadow = skia.Paint(
        AntiAlias=True,
        Style=skia.Paint.kStrokeAndFill_Style,
        StrokeWidth=STROKE * 2,
        StrokeJoin=skia.Paint.kRound_Join,
        Color=skia.Color(0, 0, 0, 150),
        MaskFilter=skia.MaskFilter.MakeBlur(skia.kNormal_BlurStyle, SHADOW_BLUR),
    )
    fill = skia.Paint(AntiAlias=True, Style=skia.Paint.kFill_Style, Color=skia.Color(*FILL))

    canvas.save()
    canvas.translate(*SHADOW_OFFSET)
    canvas.drawPath(path, shadow)
    canvas.restore()
    canvas.drawPath(path, stroke)
    canvas.drawPath(path, fill)
    surface.flushAndSubmit()
    return rgba[:, :, :3].copy()


# ---------------------------------------------------------------- Pillow


def render_pillow(bg: np.ndarray, font_path: Path) -> np.ndarray:
    img = Image.fromarray(bg).convert("RGBA")
    font = ImageFont.truetype(str(font_path), SIZE, layout_engine=ImageFont.Layout.BASIC)
    ascent = font.getmetrics()[0]
    pos = (ORIGIN[0], ORIGIN[1] - ascent)

    shadow = Image.new("RGBA", img.size, (0, 0, 0, 0))
    ImageDraw.Draw(shadow).text(
        (pos[0] + SHADOW_OFFSET[0], pos[1] + SHADOW_OFFSET[1]),
        TEXT,
        font=font,
        fill=(0, 0, 0, 150),
        stroke_width=STROKE,
        stroke_fill=(0, 0, 0, 150),
    )
    img = Image.alpha_composite(img, shadow.filter(ImageFilter.GaussianBlur(SHADOW_BLUR)))
    ImageDraw.Draw(img).text(pos, TEXT, font=font, fill=FILL, stroke_width=STROKE, stroke_fill=OUTLINE)
    return np.asarray(img.convert("RGB"))


# ---------------------------------------------------------------- pengukuran


def timed(fn: Any, *args: Any, reps: int = 30) -> float:
    fn(*args)
    samples = []
    for _ in range(reps):
        s = time.perf_counter()
        fn(*args)
        samples.append((time.perf_counter() - s) * 1000)
    return round(statistics.median(samples), 2)


def ink_bbox(a: np.ndarray, b: np.ndarray) -> tuple[int, int, int, int]:
    diff = np.abs(a.astype(np.int16) - b.astype(np.int16)).sum(axis=2) > 30
    ys, xs = np.nonzero(diff)
    return int(xs.min()), int(ys.min()), int(xs.max()), int(ys.max())


def edge_levels(img: np.ndarray, bg: np.ndarray) -> int:
    """Jumlah tingkat abu-abu berbeda di tepi isi putih -> indikator anti-alias."""
    gray = img.mean(axis=2)
    changed = np.abs(img.astype(np.int16) - bg.astype(np.int16)).sum(axis=2) > 30
    edge = gray[changed & (gray > 20) & (gray < 235)]
    return len(np.unique(edge.astype(np.uint8)))


def comparison_image(rows: list[tuple[str, np.ndarray]], zoom_box: tuple[int, int, int, int]) -> Image.Image:
    x0, y0, x1, y1 = zoom_box
    zoomed = [
        Image.fromarray(r[y0:y1, x0:x1]).resize(((x1 - x0) * 4, (y1 - y0) * 4), Image.Resampling.NEAREST)
        for _, r in rows
    ]
    width = max(CANVAS[0], max(z.width for z in zoomed))
    label_h = 28
    height = sum(CANVAS[1] + label_h + z.height + 10 for z in zoomed)
    sheet = Image.new("RGB", (width, height), (245, 245, 245))
    draw = ImageDraw.Draw(sheet)
    y = 0
    for (label, arr), z in zip(rows, zoomed, strict=True):
        draw.text((8, y + 6), label, fill=(0, 0, 0), font=ImageFont.load_default(size=18))
        y += label_h
        sheet.paste(Image.fromarray(arr), (0, y))
        y += CANVAS[1]
        sheet.paste(z, (0, y))
        y += z.height + 10
    return sheet


def main() -> int:
    font_path = ensure_font()
    bg = background()

    skia_img = render_skia(bg, font_path)
    skia_nokern = render_skia(bg, font_path, kern=False)
    pil_img = render_pillow(bg, font_path)

    kern_on = shape(font_path, TEXT, SIZE, kern=True).advance
    kern_off = shape(font_path, TEXT, SIZE, kern=False).advance
    pil_font = ImageFont.truetype(str(font_path), SIZE, layout_engine=ImageFont.Layout.BASIC)
    pil_adv = pil_font.getlength(TEXT)
    pairs = {}
    for pair in ("AV", "To", "AT", "KA"):
        on, off = shape(font_path, pair, SIZE).advance, shape(font_path, pair, SIZE, kern=False).advance
        pairs[pair] = {
            "hb_kern": round(on, 1),
            "hb_tanpa_kern": round(off, 1),
            "pillow": pil_font.getlength(pair),
        }

    sb, pb = ink_bbox(skia_img, bg), ink_bbox(pil_img, bg)
    report = {
        "versi": {
            "uharfbuzz": hb.__version__,
            "skia-python": skia.__version__,
            "pillow": Image.__version__,
            "pillow_raqm": features.check_feature("raqm"),
            "freetype": features.version("freetype2"),
        },
        "font": {
            "file": "Anton-Regular.ttf",
            "commit": FONT_COMMIT,
            "sha256": FONT_SHA256,
            "lisensi": "OFL-1.1",
        },
        "lebar_teks_px": {
            "harfbuzz_kern": round(kern_on, 1),
            "harfbuzz_tanpa_kern": round(kern_off, 1),
            "pillow_basic": pil_adv,
        },
        "pasangan_kern_px": pairs,
        "bbox_tinta": {"skia": sb, "pillow": pb},
        "diakritik_di_atas_huruf_kapital_px": {
            "skia": ORIGIN[1] - sb[1],
            "pillow": ORIGIN[1] - pb[1],
        },
        "tingkat_abu_tepi": {"skia": edge_levels(skia_img, bg), "pillow": edge_levels(pil_img, bg)},
        "waktu_ms_median": {
            "skia_render_penuh": timed(render_skia, bg, font_path),
            "pillow_render_penuh": timed(render_pillow, bg, font_path),
            "harfbuzz_shape": timed(shape, font_path, TEXT, SIZE),
        },
    }

    RESULTS.mkdir(parents=True, exist_ok=True)
    zoom = (ORIGIN[0] - 10, ORIGIN[1] - 170, ORIGIN[0] + 250, ORIGIN[1] + 30)
    sheet = comparison_image(
        [
            ("skia + harfbuzz (kern aktif)", skia_img),
            ("skia + harfbuzz (kern dimatikan)", skia_nokern),
            ("Pillow (layout BASIC, tanpa raqm)", pil_img),
        ],
        zoom,
    )
    sheet.save(RESULTS / "spike_render.png")
    (RESULTS / "spike_render.json").write_text(
        json.dumps(report, indent=2, ensure_ascii=False), encoding="utf-8"
    )
    print(json.dumps(report, indent=2, ensure_ascii=False))
    print("gambar: qa/results/spike_render.png")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
