"""Set uji kualitas T-18 (US-24): pembuat gambar sintetis berkunci + manifest `qa-set/manifest.json`.

Semua gambar "generated" dibuat sendiri oleh skrip ini secara deterministik (seed tetap) dan berlisensi
CC0-1.0. Untuk tiap gambar disimpan juga **kunci**: latar asli tanpa teks (`*.clean.png`) dan masker piksel
teks sebenarnya (`*.text.png`, termasuk garis tepi & bayangan), sehingga hasil hapus bisa diukur objektif.
Gambar tidak di-commit (folder `qa-set/generated/` di-.gitignore); manifest mencatat SHA-256 tiap berkas agar
perbedaan hasil buatan antarmesin/versi Pillow terlihat. Entri `source: "local"` (foto asli milik sendiri)
disimpan di `qa-set/local/` dan juga tidak di-commit ("lokal saja").

Font yang dipakai diunduh dari commit google/fonts yang dipatok + SHA-256 (OFL-1.1 / Apache-2.0) ke
`vision/qa/cache/` (tidak di-commit); teks yang dirender ke gambar tidak membawa kewajiban lisensi font.

Pemakaian (dari folder vision/):
  uv run python qa/make_qa_set.py                   # buat semua gambar + kunci, tulis manifest
  uv run python qa/make_qa_set.py --only foto-bokeh  # hanya id tertentu (entri lain dipertahankan)
  uv run python qa/make_qa_set.py --check           # hanya periksa SHA-256 terhadap manifest
"""

from __future__ import annotations

import argparse
import hashlib
import io
import json
import math
import sys
import urllib.request
from collections.abc import Callable, Sequence
from dataclasses import dataclass, field
from pathlib import Path
from typing import Any

import cv2
import numpy as np
from PIL import Image, ImageDraw, ImageFilter, ImageFont

VISION_DIR = Path(__file__).resolve().parent.parent
ROOT = VISION_DIR.parent
QA_SET = ROOT / "qa-set"
GENERATED = QA_SET / "generated"
MANIFEST = QA_SET / "manifest.json"
FONT_CACHE = VISION_DIR / "qa" / "cache"
MANIFEST_VERSION = 1
# Piksel dengan alpha teks di atas ambang ini masuk masker teks acuan (tepi anti-alias ikut).
TEXT_ALPHA = 0.03
GENERATOR = "vision/qa/make_qa_set.py"
LICENSE = "CC0-1.0"
AUTHOR = "Proyek Menimpa (dibuat sendiri oleh vision/qa/make_qa_set.py)"

CATEGORIES: dict[str, str] = {
    "latar_polos": "Latar polos",
    "foto": "Foto",
    "bergaris_tepi": "Teks bergaris tepi",
    "miring": "Teks miring/perspektif",
    "bertekstur": "Latar bertekstur",
    "wajah": "Teks di atas wajah",
    "resolusi_rendah": "Resolusi rendah",
    "jpeg_rendah": "JPEG berkualitas rendah",
}

FONT_COMMIT = "cee74d7ca45d66d5c1878c828645c862f2788d2d"


@dataclass(frozen=True)
class FontSource:
    path: str  # relatif terhadap akar repo google/fonts
    sha256: str
    license: str


FONTS: dict[str, FontSource] = {
    "Anton": FontSource(
        "ofl/anton/Anton-Regular.ttf",
        "a4ba3a92350ebb031da0cb47630ac49eb265082ca1bc0450442f4a83ab947cab",
        "OFL-1.1",
    ),
    "Bebas Neue": FontSource(
        "ofl/bebasneue/BebasNeue-Regular.ttf",
        "08e4623805102d819f58601e46e345648846075e363b2ceb23313c2d1c83ec73",
        "OFL-1.1",
    ),
    "Archivo Black": FontSource(
        "ofl/archivoblack/ArchivoBlack-Regular.ttf",
        "dd9a89a019b4849f66ab75455fe7bdf931311042cbb0f0f97acc061539703180",
        "OFL-1.1",
    ),
    "Permanent Marker": FontSource(
        "apache/permanentmarker/PermanentMarker-Regular.ttf",
        "28f82c8a7943cb8e9d599f8554da1d4fc75dbcf69b9885ad6c0611d20c6946c5",
        "Apache-2.0",
    ),
}

RGB = tuple[int, int, int]
FloatImage = np.ndarray  # float32 HxWx3, 0..255
FontLoader = Callable[[str, int], Any]


def font_file(name: str) -> Path:
    """Unduh (sekali) dan verifikasi font `name`; gagal bila checksum tidak cocok."""
    src = FONTS[name]
    path = FONT_CACHE / Path(src.path).name
    if path.is_file() and hashlib.sha256(path.read_bytes()).hexdigest() == src.sha256:
        return path
    url = f"https://raw.githubusercontent.com/google/fonts/{FONT_COMMIT}/{src.path}"
    with urllib.request.urlopen(url, timeout=60) as resp:
        data = resp.read()
    digest = hashlib.sha256(data).hexdigest()
    if digest != src.sha256:
        raise RuntimeError(f"Checksum font {name} tidak cocok: {digest}")
    FONT_CACHE.mkdir(parents=True, exist_ok=True)
    path.write_bytes(data)
    return path


def truetype(name: str, size: int) -> Any:
    return ImageFont.truetype(str(font_file(name)), size)


# ---------------------------------------------------------------- spesifikasi


@dataclass(frozen=True)
class TextSpec:
    text: str
    center: tuple[float, float]  # pecahan lebar/tinggi gambar
    size: float  # tinggi font sebagai pecahan tinggi gambar
    font: str = "Anton"
    fill: RGB = (255, 255, 255)
    stroke: float = 0.0  # tebal garis tepi sebagai pecahan ukuran font
    stroke_fill: RGB = (0, 0, 0)
    shadow: float = 0.0  # geser bayangan (pecahan ukuran font); 0 = tanpa bayangan
    angle: float = 0.0  # derajat, berlawanan jarum jam
    perspective: float = 0.0  # 0..0.4: sisi kanan diperkecil (seperti papan dilihat miring)


@dataclass(frozen=True)
class Spec:
    id: str
    category: str
    description: str
    size: tuple[int, int]
    background: str  # nama fungsi latar di BACKGROUNDS
    lines: tuple[TextSpec, ...]
    seed: int
    bg_args: dict[str, Any] = field(default_factory=dict)
    scale: float = 1.0  # < 1: dirender penuh lalu diperkecil (resolusi rendah)
    jpeg: tuple[int, ...] = ()  # kualitas JPEG berurutan (kompresi ulang); kosong = PNG


# ---------------------------------------------------------------- latar


def _noise(rng: np.random.Generator, h: int, w: int, octaves: int = 5, base: int = 4) -> np.ndarray:
    """Noise fraktal 0..1 (jumlah grid acak yang diperbesar bikubik)."""
    acc = np.zeros((h, w), np.float32)
    total = 0.0
    for o in range(octaves):
        cells = base * 2**o
        grid = rng.random((cells + 1, max(2, round(cells * w / h)) + 1)).astype(np.float32)
        acc += cv2.resize(grid, (w, h), interpolation=cv2.INTER_CUBIC) / 2**o
        total += 1 / 2**o
    acc /= total
    return np.clip((acc - acc.min()) / max(1e-6, float(acc.max() - acc.min())), 0, 1)


def _grid(h: int, w: int) -> tuple[np.ndarray, np.ndarray]:
    yy, xx = np.mgrid[0:h, 0:w].astype(np.float32)
    return yy / max(1, h - 1), xx / max(1, w - 1)


def _mix(a: Sequence[float], b: Sequence[float], t: np.ndarray) -> np.ndarray:
    t3 = t[..., None]
    return np.asarray(a, np.float32) * (1 - t3) + np.asarray(b, np.float32) * t3


def _grain(img: np.ndarray, rng: np.random.Generator, amount: float) -> np.ndarray:
    return img + rng.normal(0, amount, img.shape).astype(np.float32)


def bg_solid(rng: np.random.Generator, h: int, w: int, color: RGB = (255, 255, 255)) -> FloatImage:
    return np.broadcast_to(np.asarray(color, np.float32), (h, w, 3)).copy()


def bg_gradient(
    rng: np.random.Generator, h: int, w: int, top: RGB = (40, 70, 140), bottom: RGB = (230, 120, 80)
) -> FloatImage:
    yy, xx = _grid(h, w)
    return _mix(top, bottom, np.clip(0.8 * yy + 0.2 * xx, 0, 1))


def bg_landscape(rng: np.random.Generator, h: int, w: int, dusk: bool = False) -> FloatImage:
    yy, xx = _grid(h, w)
    sky = _mix(
        (250, 170, 110) if dusk else (120, 175, 235), (70, 60, 130) if dusk else (210, 230, 250), yy * 1.6
    )
    sun = np.exp(-(((xx - 0.7) * w / h) ** 2 + (yy - 0.35) ** 2) / 0.01)[..., None]
    img = sky + sun * np.asarray((255, 220, 160) if dusk else (255, 250, 230), np.float32) * 0.8
    palettes = [((95, 120, 150), 0.45), ((60, 100, 70), 0.6), ((35, 70, 40), 0.78)]
    for i, (color, level) in enumerate(palettes):
        ridge = _noise(rng, 1, w, octaves=6, base=3)[0]
        top = level + (ridge - 0.5) * (0.25 - i * 0.05)
        hill = (yy >= top[None, :]).astype(np.float32)
        hill = cv2.GaussianBlur(hill, (0, 0), 1.2)[..., None]
        shade = 0.85 + 0.3 * _noise(rng, h, w, octaves=4, base=8)[..., None]
        img = img * (1 - hill) + np.asarray(color, np.float32) * shade * hill
    img = cv2.GaussianBlur(img, (0, 0), 0.8)
    return _grain(img, rng, 4.0)


BOKEH_COLORS: tuple[RGB, ...] = ((255, 200, 120), (255, 120, 90), (140, 180, 255), (255, 240, 200))


def bg_bokeh(rng: np.random.Generator, h: int, w: int) -> FloatImage:
    img = bg_gradient(rng, h, w, (20, 20, 45), (60, 30, 40))
    layer = np.zeros_like(img)
    for _ in range(60):
        cx, cy = int(rng.integers(0, w)), int(rng.integers(0, h))
        r = int(rng.integers(h // 30, h // 8))
        color = BOKEH_COLORS[int(rng.integers(0, len(BOKEH_COLORS)))]
        cv2.circle(layer, (cx, cy), r, tuple(float(c) * float(rng.uniform(0.2, 0.6)) for c in color), -1)
    layer = cv2.GaussianBlur(layer, (0, 0), h / 120)
    return _grain(img + layer, rng, 5.0)


def bg_city(rng: np.random.Generator, h: int, w: int) -> FloatImage:
    img = bg_gradient(rng, h, w, (15, 20, 50), (80, 60, 110))
    x = 0
    while x < w:
        bw = int(rng.integers(w // 30, w // 10))
        bh = int(rng.integers(h // 5, int(h * 0.75)))
        shade = float(rng.uniform(15, 40))
        img[h - bh :, x : x + bw] = (shade, shade, shade + 8)
        for wy in range(h - bh + 10, h - 8, max(8, h // 50)):
            for wx in range(x + 6, x + bw - 6, max(8, w // 120)):
                if rng.random() < 0.35:
                    s = max(2, h // 200)
                    img[wy : wy + s * 2, wx : wx + s] = (255, 220, 140)
        x += bw + int(rng.integers(0, w // 80 + 1))
    img = cv2.GaussianBlur(img, (0, 0), 0.7)
    return _grain(img, rng, 6.0)


def bg_beach(rng: np.random.Generator, h: int, w: int) -> FloatImage:
    yy, xx = _grid(h, w)
    sky = _mix((255, 190, 120), (120, 150, 210), 1 - yy * 2)
    sea = _mix((40, 90, 140), (90, 150, 180), (yy - 0.5) * 3)
    sand = np.asarray((225, 200, 150), np.float32) * (0.9 + 0.2 * _noise(rng, h, w, base=12))[..., None]
    shore = 0.72 + 0.03 * np.sin(xx * 18)
    img = np.where((yy < 0.5)[..., None], sky, np.where((yy < shore)[..., None], sea, sand))
    waves = (_noise(rng, h, w, octaves=3, base=20) * 25)[..., None] * ((yy > 0.5) & (yy < shore))[..., None]
    img = cv2.GaussianBlur(img + waves, (0, 0), 1.0)
    return _grain(img, rng, 4.0)


def bg_marble(rng: np.random.Generator, h: int, w: int) -> FloatImage:
    yy, xx = _grid(h, w)
    n = _noise(rng, h, w, octaves=6, base=3)
    veins = np.abs(np.sin((xx * 6 + yy * 3 + n * 5) * math.pi))
    return _mix((95, 90, 85), (235, 232, 225), veins**0.4)


def bg_wood(rng: np.random.Generator, h: int, w: int) -> FloatImage:
    yy, xx = _grid(h, w)
    n = _noise(rng, h, w, octaves=5, base=4)
    rings = (np.sin((yy * 40 + n * 8) * math.pi) + 1) / 2
    img = _mix((120, 70, 35), (190, 130, 75), rings * 0.7 + _noise(rng, h, w, base=30) * 0.3)
    planks = (np.mod(xx * 5, 1) < 0.01).astype(np.float32)[..., None]
    return img * (1 - 0.5 * planks)


def bg_bricks(rng: np.random.Generator, h: int, w: int) -> FloatImage:
    img = np.full((h, w, 3), (190, 185, 175), np.float32)
    bh = h // 14
    bw = bh * 2
    for row, y in enumerate(range(0, h, bh)):
        off = (bw // 2) * (row % 2)
        for x in range(-off, w, bw):
            c = np.asarray((150, 60, 45), np.float32) * float(rng.uniform(0.8, 1.15))
            img[y + 3 : y + bh - 3, max(0, x + 3) : max(0, x + bw - 3)] = c
    img *= (0.85 + 0.3 * _noise(rng, h, w, base=40))[..., None]
    return _grain(img, rng, 6.0)


def bg_fabric(rng: np.random.Generator, h: int, w: int) -> FloatImage:
    yy, xx = _grid(h, w)
    weave = (np.sin(xx * w / 3) * np.sin(yy * h / 3) + 1) / 2
    base = _mix((40, 70, 120), (70, 110, 170), _noise(rng, h, w, base=6))
    return _grain(base * (0.8 + 0.25 * weave[..., None]), rng, 5.0)


def _face(img: np.ndarray, rng: np.random.Generator, cx: int, cy: int, r: int, skin: RGB) -> None:
    h, w = img.shape[:2]
    yy, xx = np.mgrid[0:h, 0:w].astype(np.float32)
    d = ((xx - cx) / (r * 0.8)) ** 2 + ((yy - cy) / r) ** 2
    hair = (((xx - cx) / (r * 0.9)) ** 2 + ((yy - cy + r * 0.25) / (r * 0.95)) ** 2 < 1) & (
        yy < cy - r * 0.35
    )
    img[hair] = (40, 28, 22)
    inside = d < 1
    light = np.clip(
        1.15 - 0.35 * np.sqrt(np.clip(((xx - cx + r * 0.3) / r) ** 2 + ((yy - cy + r * 0.3) / r) ** 2, 0, 4)),
        0.6,
        1.1,
    )
    face = np.asarray(skin, np.float32)[None, None] * light[..., None]
    img[inside] = face[inside]
    for ex in (-0.3, 0.3):
        cv2.ellipse(
            img,
            (int(cx + ex * r), int(cy - 0.1 * r)),
            (int(r * 0.11), int(r * 0.07)),
            0,
            0,
            360,
            (250, 250, 250),
            -1,
        )
        cv2.circle(img, (int(cx + ex * r), int(cy - 0.1 * r)), int(r * 0.05), (50, 35, 30), -1)
        cv2.line(
            img,
            (int(cx + (ex - 0.12) * r), int(cy - 0.25 * r)),
            (int(cx + (ex + 0.12) * r), int(cy - 0.27 * r)),
            (60, 40, 30),
            max(2, r // 30),
        )
    cv2.ellipse(
        img,
        (cx, int(cy + 0.42 * r)),
        (int(r * 0.25), int(r * 0.1)),
        0,
        0,
        180,
        (150, 60, 60),
        max(2, r // 25),
    )
    cv2.line(
        img,
        (cx, int(cy)),
        (int(cx - 0.05 * r), int(cy + 0.2 * r)),
        tuple(float(c) * 0.75 for c in skin),
        max(2, r // 40),
    )


def bg_face(rng: np.random.Generator, h: int, w: int, faces: int = 1) -> FloatImage:
    img = bg_gradient(rng, h, w, (160, 190, 200), (90, 110, 130))
    img = np.ascontiguousarray(img * (0.92 + 0.12 * _noise(rng, h, w, base=6))[..., None])
    skins: list[RGB] = [(225, 180, 150), (170, 120, 90), (240, 200, 170)]
    for i in range(faces):
        cx = int(w * (0.5 if faces == 1 else 0.3 + 0.4 * i))
        _face(img, rng, cx, int(h * 0.55), int(h * (0.38 if faces == 1 else 0.3)), skins[i % len(skins)])
    img = cv2.GaussianBlur(img, (0, 0), 1.0)
    return _grain(img, rng, 3.0)


BACKGROUNDS: dict[str, Callable[..., FloatImage]] = {
    "solid": bg_solid,
    "gradient": bg_gradient,
    "landscape": bg_landscape,
    "bokeh": bg_bokeh,
    "city": bg_city,
    "beach": bg_beach,
    "marble": bg_marble,
    "wood": bg_wood,
    "bricks": bg_bricks,
    "fabric": bg_fabric,
    "face": bg_face,
}


# ---------------------------------------------------------------- teks


def _matrix(
    spec: TextSpec, center: tuple[float, float], box: tuple[float, float, float, float]
) -> np.ndarray:
    """Matriks 3x3 rotasi (+ perspektif) di sekitar pusat teks."""
    cx, cy = center
    rot = cv2.getRotationMatrix2D((cx, cy), spec.angle, 1.0)
    m = np.vstack([rot, [0, 0, 1]]).astype(np.float64)
    if spec.perspective > 0:
        x0, y0, x1, y1 = box
        k = spec.perspective * (y1 - y0) / 2
        src = np.array([[x0, y0], [x1, y0], [x1, y1], [x0, y1]], np.float32)
        dst = np.array([[x0, y0], [x1, y0 + k], [x1, y1 - k], [x0, y1]], np.float32)
        m = m @ cv2.getPerspectiveTransform(src, dst)
    return m


def render_line(
    w: int, h: int, spec: TextSpec, load: FontLoader
) -> tuple[np.ndarray, np.ndarray, list[tuple[float, float]]]:
    """Render satu baris: (warna RGB float, alpha 0..1 termasuk garis tepi & bayangan, poligon 4 titik)."""
    px = max(6, round(spec.size * h))
    font = load(spec.font, px)
    stroke = round(spec.stroke * px)
    center = (spec.center[0] * w, spec.center[1] * h)
    layer = Image.new("RGBA", (w, h), (0, 0, 0, 0))
    draw = ImageDraw.Draw(layer)
    draw.text(
        center,
        spec.text,
        font=font,
        fill=(*spec.fill, 255),
        anchor="mm",
        stroke_width=stroke,
        stroke_fill=(*spec.stroke_fill, 255),
    )
    box = draw.textbbox(center, spec.text, font=font, anchor="mm", stroke_width=stroke)
    if spec.shadow > 0:
        off = max(1, round(spec.shadow * px))
        alpha = layer.getchannel("A")
        shadow = Image.new("RGBA", (w, h), (0, 0, 0, 0))
        moved = alpha.transform(alpha.size, Image.Transform.AFFINE, (1, 0, -off, 0, 1, -off))
        shadow.putalpha(moved.filter(ImageFilter.GaussianBlur(off / 2)))
        layer = Image.alpha_composite(shadow, layer)
        box = (box[0], box[1], box[2] + off * 2, box[3] + off * 2)
    rgba = np.asarray(layer, np.float32)
    m = _matrix(spec, center, box)
    if spec.angle or spec.perspective:
        rgba = cv2.warpPerspective(rgba, m, (w, h), flags=cv2.INTER_LINEAR)
    corners = np.array([[box[0], box[1]], [box[2], box[1]], [box[2], box[3]], [box[0], box[3]]], np.float64)
    pts = cv2.perspectiveTransform(corners[None], m)[0]
    polygon = [(round(float(x), 1), round(float(y), 1)) for x, y in pts]
    alpha = rgba[..., 3] / 255.0
    return rgba[..., :3], alpha, polygon


@dataclass
class Rendered:
    image: np.ndarray  # uint8 HxWx3 (setelah perkecil, sebelum JPEG)
    clean: np.ndarray  # uint8 HxWx3
    text_mask: np.ndarray  # uint8 HxW 0/255
    lines: list[dict[str, Any]]
    encoded: bytes  # berkas gambar uji (PNG atau JPEG)
    ext: str


def render(spec: Spec, load: FontLoader = truetype) -> Rendered:
    w, h = spec.size
    if spec.scale < 1:
        w, h = round(w / spec.scale), round(h / spec.scale)
    rng = np.random.default_rng(spec.seed)
    clean = np.clip(BACKGROUNDS[spec.background](rng, h, w, **spec.bg_args), 0, 255).astype(np.float32)
    img = clean.copy()
    coverage = np.zeros((h, w), np.float32)
    lines: list[dict[str, Any]] = []
    for line in spec.lines:
        color, alpha, polygon = render_line(w, h, line, load)
        img = img * (1 - alpha[..., None]) + color * alpha[..., None]
        coverage = np.maximum(coverage, alpha)
        lines.append({"text": line.text, "polygon": polygon})

    out = np.clip(np.rint(img), 0, 255).astype(np.uint8)
    clean_u8 = np.clip(np.rint(clean), 0, 255).astype(np.uint8)
    text = (coverage > TEXT_ALPHA).astype(np.uint8) * 255
    if spec.scale < 1:
        tw, th = spec.size
        out = cv2.resize(out, (tw, th), interpolation=cv2.INTER_AREA)
        clean_u8 = cv2.resize(clean_u8, (tw, th), interpolation=cv2.INTER_AREA)
        small = cv2.resize(coverage, (tw, th), interpolation=cv2.INTER_AREA)
        text = (small > TEXT_ALPHA).astype(np.uint8) * 255
        for line in lines:
            line["polygon"] = [
                (round(x * spec.scale, 1), round(y * spec.scale, 1)) for x, y in line["polygon"]
            ]

    if spec.jpeg:
        pil = Image.fromarray(out)
        buf = io.BytesIO()
        for q in spec.jpeg:
            buf = io.BytesIO()
            pil.save(buf, "JPEG", quality=q, subsampling=2)
            pil = Image.open(io.BytesIO(buf.getvalue())).convert("RGB")
        encoded, ext = buf.getvalue(), ".jpg"
        out = np.asarray(pil)
    else:
        encoded, ext = _png(out), ".png"
    return Rendered(out, clean_u8, text, lines, encoded, ext)


def _png(arr: np.ndarray) -> bytes:
    buf = io.BytesIO()
    Image.fromarray(arr).save(buf, "PNG", optimize=False, compress_level=6)
    return buf.getvalue()


# ---------------------------------------------------------------- daftar gambar

W, H = 1920, 1080
CLASSIC = {"stroke": 0.06, "fill": (255, 255, 255), "stroke_fill": (0, 0, 0)}


def _top_bottom(
    top: str, bottom: str, size: float = 0.11, font: str = "Anton", **kw: Any
) -> tuple[TextSpec, ...]:
    style = {**CLASSIC, **kw}
    return (
        TextSpec(top, (0.5, 0.11), size, font, **style),
        TextSpec(bottom, (0.5, 0.89), size, font, **style),
    )


SPECS: tuple[Spec, ...] = (
    # --- latar polos
    Spec(
        "polos-putih",
        "latar_polos",
        "Judul hitam tanpa garis tepi di atas putih (gaya tangkapan layar)",
        (W, H),
        "solid",
        (
            TextSpec("KETIKA DEPLOY HARI JUMAT", (0.5, 0.2), 0.08, "Archivo Black", fill=(20, 20, 20)),
            TextSpec("dan semua baik-baik saja", (0.5, 0.32), 0.06, "Archivo Black", fill=(60, 60, 60)),
        ),
        101,
    ),
    Spec(
        "polos-gelap",
        "latar_polos",
        "Teks putih di atas latar gelap rata",
        (W, H),
        "solid",
        (TextSpec("SAYA SETELAH NGOPI", (0.5, 0.5), 0.12, "Bebas Neue"),),
        102,
        {"color": (30, 32, 38)},
    ),
    Spec(
        "polos-gradien",
        "latar_polos",
        "Teks klasik atas-bawah di atas gradien halus",
        (W, H),
        "gradient",
        _top_bottom("WHEN THE CODE WORKS", "ON THE FIRST TRY"),
        103,
    ),
    Spec(
        "polos-warna",
        "latar_polos",
        "Dua baris kuning bergaris tepi di latar biru rata, persegi",
        (1080, 1080),
        "solid",
        (
            TextSpec("SENIN LAGI", (0.5, 0.4), 0.12, fill=(255, 220, 0), stroke=0.05),
            TextSpec("SENIN LAGI", (0.5, 0.6), 0.12, fill=(255, 220, 0), stroke=0.05),
        ),
        104,
        {"color": (40, 90, 200)},
    ),
    # --- foto
    Spec(
        "foto-pemandangan",
        "foto",
        "Pemandangan bukit sintetis, teks klasik atas-bawah",
        (W, H),
        "landscape",
        _top_bottom("ONE DOES NOT SIMPLY", "SKIP THE UNIT TESTS"),
        201,
    ),
    Spec(
        "foto-bokeh",
        "foto",
        "Lampu bokeh malam, satu baris bawah",
        (W, H),
        "bokeh",
        (TextSpec("TIGA HARI SEBELUM GAJIAN", (0.5, 0.88), 0.1, **CLASSIC),),
        202,
    ),
    Spec(
        "foto-kota",
        "foto",
        "Kota malam berjendela terang, teks atas",
        (W, H),
        "city",
        (
            TextSpec("NOBODY:", (0.5, 0.1), 0.1, **CLASSIC),
            TextSpec("ME AT 3 AM:", (0.5, 0.22), 0.1, **CLASSIC),
        ),
        203,
    ),
    Spec(
        "foto-pantai",
        "foto",
        "Pantai senja potret 4:5, teks atas-bawah",
        (1080, 1350),
        "beach",
        _top_bottom("LIBURAN", "TINGGAL KENANGAN", size=0.08),
        204,
    ),
    # --- bergaris tepi
    Spec(
        "tepi-tebal",
        "bergaris_tepi",
        "Garis tepi sangat tebal di atas gradien",
        (W, H),
        "gradient",
        (TextSpec("THIS IS FINE", (0.5, 0.5), 0.16, stroke=0.12),),
        301,
        {"top": (200, 90, 40), "bottom": (240, 190, 60)},
    ),
    Spec(
        "tepi-berwarna",
        "bergaris_tepi",
        "Teks hitam dengan garis tepi kuning di atas pemandangan",
        (W, H),
        "landscape",
        (
            TextSpec(
                "PLOT TWIST",
                (0.5, 0.2),
                0.14,
                "Archivo Black",
                fill=(10, 10, 10),
                stroke=0.08,
                stroke_fill=(255, 210, 0),
            ),
        ),
        302,
    ),
    Spec(
        "tepi-bayangan",
        "bergaris_tepi",
        "Garis tepi + bayangan jatuh",
        (W, H),
        "bokeh",
        (TextSpec("EVERYTHING IS UNDER CONTROL", (0.5, 0.85), 0.09, stroke=0.06, shadow=0.08),),
        303,
    ),
    Spec(
        "tepi-spidol",
        "bergaris_tepi",
        "Huruf spidol (Permanent Marker) bergaris tepi putih",
        (W, H),
        "marble",
        (
            TextSpec(
                "jangan lupa makan",
                (0.5, 0.3),
                0.1,
                "Permanent Marker",
                fill=(200, 30, 30),
                stroke=0.06,
                stroke_fill=(255, 255, 255),
            ),
        ),
        304,
    ),
    # --- miring / perspektif
    Spec(
        "miring-8",
        "miring",
        "Teks miring 8 derajat",
        (W, H),
        "gradient",
        (TextSpec("SEDIKIT MIRING", (0.5, 0.3), 0.12, angle=8, **CLASSIC),),
        401,
    ),
    Spec(
        "miring-25",
        "miring",
        "Teks miring -25 derajat di atas kota",
        (W, H),
        "city",
        (TextSpec("SALAH FOKUS", (0.45, 0.5), 0.12, angle=-25, **CLASSIC),),
        402,
    ),
    Spec(
        "miring-perspektif",
        "miring",
        "Teks dengan perspektif (papan dilihat miring)",
        (W, H),
        "landscape",
        (
            TextSpec(
                "TOKO SEBELAH",
                (0.5, 0.35),
                0.13,
                "Archivo Black",
                fill=(250, 250, 250),
                stroke=0.04,
                perspective=0.3,
            ),
        ),
        403,
    ),
    Spec(
        "miring-dua",
        "miring",
        "Dua baris dengan sudut berbeda, persegi",
        (1080, 1080),
        "beach",
        (
            TextSpec("KIRI", (0.3, 0.3), 0.12, angle=12, **CLASSIC),
            TextSpec("KANAN", (0.68, 0.72), 0.12, angle=-10, **CLASSIC),
        ),
        404,
    ),
    # --- bertekstur
    Spec(
        "tekstur-kayu",
        "bertekstur",
        "Teks di atas serat kayu",
        (W, H),
        "wood",
        _top_bottom("PAPAN PENGUMUMAN", "BACA SAMPAI HABIS"),
        501,
    ),
    Spec(
        "tekstur-bata",
        "bertekstur",
        "Teks di atas dinding bata",
        (W, H),
        "bricks",
        (TextSpec("DINDING PUNYA TELINGA", (0.5, 0.5), 0.11, **CLASSIC),),
        502,
    ),
    Spec(
        "tekstur-marmer",
        "bertekstur",
        "Teks hitam tanpa garis tepi di atas marmer",
        (W, H),
        "marble",
        (TextSpec("ELEGAN TAPI LAPAR", (0.5, 0.75), 0.11, "Bebas Neue", fill=(25, 25, 25)),),
        503,
    ),
    Spec(
        "tekstur-kain",
        "bertekstur",
        "Teks putih di atas tenun kain",
        (W, H),
        "fabric",
        (TextSpec("SERAT HALUS", (0.5, 0.25), 0.12, "Archivo Black", stroke=0.03),),
        504,
    ),
    # --- wajah
    Spec(
        "wajah-dahi",
        "wajah",
        "Teks melintang di dahi",
        (W, H),
        "face",
        (TextSpec("BERPIKIR KERAS", (0.5, 0.33), 0.1, **CLASSIC),),
        601,
    ),
    Spec(
        "wajah-mulut",
        "wajah",
        "Teks bawah menutup mulut & dagu",
        (W, H),
        "face",
        _top_bottom("SAAT DITANYA KAPAN NIKAH", "SENYUM SAJA", size=0.1),
        602,
    ),
    Spec(
        "wajah-dua",
        "wajah",
        "Dua wajah, label di atas masing-masing",
        (W, H),
        "face",
        (TextSpec("SAYA", (0.3, 0.5), 0.09, **CLASSIC), TextSpec("TEMAN SAYA", (0.7, 0.5), 0.09, **CLASSIC)),
        603,
        {"faces": 2},
    ),
    # --- resolusi rendah
    Spec(
        "kecil-480",
        "resolusi_rendah",
        "480x270, teks atas-bawah",
        (480, 270),
        "landscape",
        _top_bottom("WHEN IT COMPILES", "BUT YOU DON'T KNOW WHY"),
        701,
        scale=0.25,
    ),
    Spec(
        "kecil-persegi",
        "resolusi_rendah",
        "400x400 dengan teks kecil",
        (400, 400),
        "bricks",
        (
            TextSpec("KUALITAS GAMBAR", (0.5, 0.15), 0.08, **CLASSIC),
            TextSpec("SUDAH DIUNGGAH ULANG 9 KALI", (0.5, 0.87), 0.06, **CLASSIC),
        ),
        702,
        scale=0.25,
    ),
    Spec(
        "kecil-640",
        "resolusi_rendah",
        "640x360, satu baris",
        (640, 360),
        "bokeh",
        (TextSpec("BURAM TAPI TERBACA", (0.5, 0.5), 0.1, **CLASSIC),),
        703,
        scale=1 / 3,
    ),
    Spec(
        "kecil-320",
        "resolusi_rendah",
        "320x240, huruf hanya ~14 px",
        (320, 240),
        "gradient",
        (TextSpec("TERLALU KECIL", (0.5, 0.2), 0.07, **CLASSIC),),
        704,
        scale=0.25,
    ),
    # --- JPEG rendah
    Spec(
        "jpeg-q12",
        "jpeg_rendah",
        "JPEG kualitas 12",
        (W, H),
        "landscape",
        _top_bottom("KOMPRESI", "MAKSIMAL"),
        801,
        jpeg=(12,),
    ),
    Spec(
        "jpeg-q25",
        "jpeg_rendah",
        "JPEG kualitas 25 di atas kota",
        (W, H),
        "city",
        (TextSpec("ARTEFAK DI MANA-MANA", (0.5, 0.85), 0.1, **CLASSIC),),
        802,
        jpeg=(25,),
    ),
    Spec(
        "jpeg-ulang",
        "jpeg_rendah",
        "JPEG dikompres ulang 60 -> 35 -> 20",
        (W, H),
        "beach",
        _top_bottom("DIBAGIKAN DARI GRUP", "KELUARGA"),
        803,
        jpeg=(60, 35, 20),
    ),
    Spec(
        "jpeg-kecil",
        "jpeg_rendah",
        "640x360 + JPEG 30 (gabungan terburuk)",
        (640, 360),
        "face",
        (TextSpec("HAPUS AKU", (0.5, 0.15), 0.11, **CLASSIC),),
        804,
        scale=1 / 3,
        jpeg=(30,),
    ),
)

LOCAL_TEMPLATE: tuple[dict[str, Any], ...] = (
    {"id": "lokal-foto-1", "file": "local/foto-1.jpg", "category": "foto"},
    {"id": "lokal-foto-2", "file": "local/foto-2.jpg", "category": "foto"},
    {"id": "lokal-wajah-1", "file": "local/wajah-1.jpg", "category": "wajah"},
    {"id": "lokal-wajah-2", "file": "local/wajah-2.jpg", "category": "wajah"},
)


# ---------------------------------------------------------------- manifest


def sha256_bytes(data: bytes) -> str:
    return hashlib.sha256(data).hexdigest()


def _fonts_of(spec: Spec) -> list[str]:
    names = sorted({line.font for line in spec.lines})
    return [f"{n} ({FONTS[n].license})" for n in names]


def entry_for(spec: Spec, rendered: Rendered) -> dict[str, Any]:
    h, w = rendered.image.shape[:2]
    return {
        "id": spec.id,
        "file": f"generated/{spec.id}{rendered.ext}",
        "category": spec.category,
        "description": spec.description,
        "source": "generated",
        "license": LICENSE,
        "author": AUTHOR,
        "fonts": _fonts_of(spec),
        "width": w,
        "height": h,
        "seed": spec.seed,
        "sha256": sha256_bytes(rendered.encoded),
        "key": {
            "clean": f"generated/{spec.id}.clean.png",
            "clean_sha256": sha256_bytes(_png(rendered.clean)),
            "text_mask": f"generated/{spec.id}.text.png",
            "text_mask_sha256": sha256_bytes(_png(rendered.text_mask)),
        },
        "lines": rendered.lines,
    }


def local_entries(existing: Sequence[dict[str, Any]]) -> list[dict[str, Any]]:
    """Entri `local` dari manifest lama dipertahankan (pengguna boleh mengisinya); sisanya dari templat."""
    kept = [e for e in existing if e.get("source") == "local"]
    if kept:
        return kept
    return [
        {
            **t,
            "description": "Foto asli milik sendiri (isi sendiri). Lokal saja: tidak di-commit.",
            "source": "local",
            "license": "lokal saja: milik pengguna, tidak di-commit",
            "author": None,
            "lines": [],
        }
        for t in LOCAL_TEMPLATE
    ]


def build_manifest(entries: list[dict[str, Any]], existing: Sequence[dict[str, Any]]) -> dict[str, Any]:
    return {
        "version": MANIFEST_VERSION,
        "generator": GENERATOR,
        "categories": CATEGORIES,
        "notes": (
            "Gambar 'generated' dibuat ulang dengan `uv run --directory vision python qa/make_qa_set.py` "
            "(tidak di-commit). Entri 'local' = berkas di qa-set/local/ (di-.gitignore); isi `lines` dengan "
            '[{"text": "..."}] per baris teks agar K5 terhitung. '
            "Poligon dalam piksel gambar (tl, tr, br, bl)."
        ),
        "images": entries + local_entries(existing),
    }


def load_manifest(path: Path = MANIFEST) -> dict[str, Any]:
    return json.loads(path.read_text(encoding="utf-8"))


def validate_manifest(manifest: dict[str, Any]) -> list[str]:
    """Daftar masalah manifest (kosong = valid)."""
    problems: list[str] = []
    cats = manifest.get("categories", {})
    if set(cats) != set(CATEGORIES):
        problems.append("kategori tidak sama dengan 8 kategori PRD")
    ids: set[str] = set()
    seen: set[str] = set()
    for e in manifest.get("images", []):
        eid = str(e.get("id"))
        if eid in ids:
            problems.append(f"id ganda: {eid}")
        ids.add(eid)
        if e.get("category") not in CATEGORIES:
            problems.append(f"{eid}: kategori tidak dikenal")
        seen.add(str(e.get("category")))
        if not e.get("license"):
            problems.append(f"{eid}: lisensi kosong")
        file = str(e.get("file", ""))
        if e.get("source") == "generated":
            if not file.startswith("generated/") or e.get("license") != LICENSE or "key" not in e:
                problems.append(f"{eid}: entri generated harus di generated/, CC0, dan berkunci")
        elif e.get("source") == "local":
            if not file.startswith("local/"):
                problems.append(f"{eid}: berkas lokal harus di local/ (tidak di-commit)")
        else:
            problems.append(f"{eid}: source harus generated atau local")
        if ".." in Path(file).parts or Path(file).is_absolute():
            problems.append(f"{eid}: path berkas tidak aman")
        for line in e.get("lines", []):
            if not isinstance(line.get("text"), str) or not line["text"].strip():
                problems.append(f"{eid}: baris tanpa teks")
            poly = line.get("polygon")
            if poly is not None and len(poly) != 4:
                problems.append(f"{eid}: poligon harus 4 titik")
    missing = set(CATEGORIES) - seen
    if missing:
        problems.append(f"kategori tanpa gambar: {sorted(missing)}")
    return problems


def write_outputs(spec: Spec, rendered: Rendered, folder: Path = GENERATED) -> None:
    folder.mkdir(parents=True, exist_ok=True)
    (folder / f"{spec.id}{rendered.ext}").write_bytes(rendered.encoded)
    (folder / f"{spec.id}.clean.png").write_bytes(_png(rendered.clean))
    (folder / f"{spec.id}.text.png").write_bytes(_png(rendered.text_mask))


def check(manifest: dict[str, Any], root: Path = QA_SET) -> list[str]:
    """Berkas generated yang hilang atau berbeda SHA-256 dari manifest."""
    bad: list[str] = []
    for e in manifest["images"]:
        if e["source"] != "generated":
            continue
        pairs = [
            (e["file"], e["sha256"]),
            (e["key"]["clean"], e["key"]["clean_sha256"]),
            (e["key"]["text_mask"], e["key"]["text_mask_sha256"]),
        ]
        for rel, sha in pairs:
            path = root / rel
            if not path.is_file() or sha256_bytes(path.read_bytes()) != sha:
                bad.append(rel)
    return bad


def generate(only: Sequence[str] = ()) -> dict[str, Any]:
    existing = load_manifest()["images"] if MANIFEST.is_file() else []
    entries: list[dict[str, Any]] = []
    for spec in SPECS:
        if only and spec.id not in only:
            prev = next((e for e in existing if e.get("id") == spec.id), None)
            if prev is not None:
                entries.append(prev)
                continue
        rendered = render(spec)
        write_outputs(spec, rendered)
        entries.append(entry_for(spec, rendered))
        print(
            f"  {spec.id:<20} {spec.category:<16} {rendered.image.shape[1]}x{rendered.image.shape[0]}",
            flush=True,
        )
    manifest = build_manifest(entries, existing)
    problems = validate_manifest(manifest)
    if problems:
        raise SystemExit("Manifest tidak valid:\n  " + "\n  ".join(problems))
    MANIFEST.write_text(
        json.dumps(manifest, ensure_ascii=False, indent=2) + "\n", encoding="utf-8", newline="\n"
    )
    return manifest


def main(argv: Sequence[str] | None = None) -> int:
    parser = argparse.ArgumentParser(
        description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter
    )
    parser.add_argument("--check", action="store_true", help="hanya periksa SHA-256 terhadap manifest")
    parser.add_argument("--only", nargs="*", default=(), help="hanya id tertentu")
    args = parser.parse_args(argv)
    if args.check:
        bad = check(load_manifest())
        print("Set uji cocok dengan manifest." if not bad else "Berbeda/hilang:\n  " + "\n  ".join(bad))
        return 1 if bad else 0
    manifest = generate(args.only)
    print(f"{len(manifest['images'])} entri ditulis ke {MANIFEST.relative_to(ROOT)}")
    return 0


if __name__ == "__main__":
    sys.exit(main())
