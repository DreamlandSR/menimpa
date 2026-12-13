"""Estimasi gaya teks (T-20, ARSITEKTUR §4.2).

Per kelompok (satu lapisan teks = satu baris atau blok beberapa baris) memperkirakan atribut US-08 dari gambar
asli: warna isi, outline (warna + tebal), bayangan (warna, offset, blur), tinggi huruf & ukuran font,
tracking, line-height, rotasi, quad perspektif, perataan, dan kapitalisasi.

Masker huruf diambil dari analisis klaster `text_mask` (sama dengan masker hapus), lalu:

- **Isi** = klaster paling "dalam" pada huruf; warnanya median piksel isi (tepi anti-alias dibuang).
- **Outline** = lapisan pekat berwarna rata yang menempel pada isi di *keempat* sisi; tebalnya (sub-piksel) =
  rata-rata dua sisi tertipis, sehingga bayangan jatuh yang hanya menebalkan dua sisi tidak terhitung. Lapisan
  yang hanya memudar (tanpa inti pekat) = glow, bukan outline.
- **Bayangan** = piksel teks sisanya; offset = pergeseran siluet (isi + outline) yang paling menjelaskan
  bayangan (korelasi silang via FFT), blur dari profil pudarannya. Bayangan simetris = glow.
- **Geometri** = garis amplop atas & bawah huruf (median per pita kolom, kemiringan Theil-Sen) pada bingkai
  yang diputar sesuai poligon. Kemiringan rata-rata = sisa rotasi; selisih kemiringan = perspektif; tepi tegak
  huruf yang mengerucut sepanjang baris = perspektif "keystone" (sisi kiri/kanan quad).
- **Perataan** dari sebaran tepi kiri/tengah/kanan antarbaris, **line-height** dari jarak garis dasar.

Konvensi: rotasi dalam derajat, positif = searah jarum jam (sumbu y ke bawah, sama dengan Konva). `quad` =
4 titik [kiri-atas, kanan-atas, kanan-bawah, kiri-bawah] yang membatasi isi huruf (tanpa outline/bayangan).
`stroke.width` = tebal outline yang terlihat di luar isi huruf (px gambar). Ukuran font & tracking adalah
perkiraan tanpa mengetahui fontnya (T-21 memperbaikinya setelah font cocok).

Fungsi murni: tidak menyimpan berkas atau log isi gambar.
"""

from __future__ import annotations

import math
import time
from collections.abc import Sequence
from dataclasses import dataclass, field
from statistics import NormalDist

import cv2
import numpy as np

from menimpa_vision.core.text_mask import CropAnalysis, Point, analyze_region, text_height

# Rasio tinggi huruf terhadap ukuran font (rata-rata font meme/umum): cap-height & x-height.
CAP_RATIO = 0.70
X_RATIO = 0.48
# Celah tinta antarhuruf "normal" (sidebearing kiri + kanan), dalam em; tracking = selisih terhadap ini.
NORMAL_GAP_EM = 0.08
MAX_RESIDUAL_DEG = 30.0
MIN_SHADOW_SHARE = 0.04  # piksel bayangan minimal relatif terhadap piksel isi
AA_COLOR_DISTANCE = 12.0  # ΔE: "outline" tipis yang warnanya di antara isi & latar = anti-alias
MIN_OUTLINE_SOLIDITY = 0.85  # fraksi warna outline rata-rata pada lapisan terpekatnya; kurang = glow
MIN_SHADOW_CONTRAST = 25.0  # ΔE inti bayangan terhadap latar; di bawahnya = artefak (mis. ringing JPEG)


@dataclass(frozen=True)
class StyleLine:
    id: int
    polygon: Sequence[Point]
    text: str | None = None


@dataclass(frozen=True)
class StyleGroup:
    id: int
    lines: Sequence[StyleLine]


@dataclass
class Stroke:
    color: str
    width: float


@dataclass
class Shadow:
    color: str
    dx: float
    dy: float
    blur: float


@dataclass
class GroupStyle:
    id: int
    low_confidence: bool
    reason: str | None
    fill: str
    stroke: Stroke | None
    shadow: Shadow | None
    letter_height: float
    font_size: float
    tracking: float
    line_height: float | None
    rotation: float
    quad: list[list[float]]
    align: str
    uppercase: bool | None
    background: str
    lines: int


@dataclass
class StyleResult:
    groups: list[GroupStyle]
    timings: dict[str, int] = field(default_factory=dict)


@dataclass
class _Line:
    line: StyleLine
    analysis: CropAnalysis | None
    fill_xy: np.ndarray | None = None  # Nx2 koordinat gambar (pusat piksel) isi huruf
    theta: float = 0.0  # rad
    width: float = 0.0


@dataclass
class _Envelope:
    s_top: float
    a_top: float
    s_bot: float
    a_bot: float
    top_off: float  # ≤ 0: geser garis atas agar membatasi semua kolom
    bot_off: float  # ≥ 0
    u_min: float
    u_max: float
    columns: np.ndarray  # u kolom terisi (bilangan bulat relatif)

    def top(self, u: float) -> float:
        return self.a_top + self.s_top * u

    def bottom(self, u: float) -> float:
        return self.a_bot + self.s_bot * u

    @property
    def u_mid(self) -> float:
        return (self.u_min + self.u_max) / 2

    @property
    def height(self) -> float:
        return self.bottom(self.u_mid) - self.top(self.u_mid)


# ------------------------------------------------------------------ utilitas


def _hex(rgb: np.ndarray) -> str:
    r, g, b = (int(np.clip(round(float(v)), 0, 255)) for v in rgb)
    return f"#{r:02x}{g:02x}{b:02x}"


def _rgb(hex_color: str) -> np.ndarray:
    return np.array([int(hex_color[i : i + 2], 16) for i in (1, 3, 5)], np.float32)


def _lab(rgb: np.ndarray) -> np.ndarray:
    px = np.asarray(rgb, np.float32).reshape(1, 1, 3) / 255.0
    return cv2.cvtColor(px, cv2.COLOR_RGB2Lab).reshape(3)


def _median_color(pixels: np.ndarray) -> np.ndarray:
    return np.median(pixels.reshape(-1, 3).astype(np.float32), axis=0)


def _theil_sen(x: np.ndarray, y: np.ndarray) -> tuple[float, float]:
    """Garis robust y = a + s·x (median kemiringan semua pasangan)."""
    if x.size < 2:
        return 0.0, float(np.median(y)) if y.size else 0.0
    i, j = np.triu_indices(x.size, 1)
    dx = x[j] - x[i]
    ok = np.abs(dx) > 1e-6
    if not ok.any():
        return 0.0, float(np.median(y))
    s = float(np.median((y[j] - y[i])[ok] / dx[ok]))
    return s, float(np.median(y - s * x))


def _to_frame(xy: np.ndarray, theta: float, origin: np.ndarray) -> tuple[np.ndarray, np.ndarray]:
    c, s = math.cos(theta), math.sin(theta)
    d = xy - origin
    return d[:, 0] * c + d[:, 1] * s, -d[:, 0] * s + d[:, 1] * c


def _from_frame(u: float, v: float, theta: float, origin: np.ndarray) -> list[float]:
    c, s = math.cos(theta), math.sin(theta)
    return [float(origin[0] + u * c - v * s), float(origin[1] + u * s + v * c)]


def _polygon_angle(polygon: Sequence[Point]) -> float:
    """Arah baris dari poligon [kiri-atas, kanan-atas, kanan-bawah, kiri-bawah] (rad, -90°..90°)."""
    p = np.asarray(polygon, np.float64)
    if p.shape != (4, 2):
        return 0.0
    v = (p[1] - p[0]) + (p[2] - p[3])
    if float(np.hypot(*v)) < 1e-6:
        return 0.0
    angle = math.atan2(float(v[1]), float(v[0]))
    if angle > math.pi / 2:
        angle -= math.pi
    elif angle <= -math.pi / 2:
        angle += math.pi
    return angle


def _envelope(u: np.ndarray, v: np.ndarray) -> _Envelope | None:
    """Garis amplop atas/bawah dari titik isi huruf pada bingkai baris (u sepanjang baris, v ke bawah)."""
    if u.size < 10:
        return None
    base = math.floor(float(u.min()))
    col = np.floor(u - base).astype(np.int64)
    n = int(col.max()) + 1
    top = np.full(n, np.inf)
    bot = np.full(n, -np.inf)
    np.minimum.at(top, col, v)
    np.maximum.at(bot, col, v)
    filled = np.isfinite(top)
    cols = np.flatnonzero(filled)
    cu = cols + base + 0.5
    ct, cb = top[filled], bot[filled]
    h_est = float(np.median(cb - ct)) if cols.size else 0.0
    if cols.size < 3 or h_est <= 0:
        return None

    width = float(cu.max() - cu.min())
    bins = int(np.clip(round(width / max(1.0, 0.8 * h_est)), 1, 24))
    edges = np.linspace(cu.min(), cu.max() + 1e-6, bins + 1)
    which = np.clip(np.searchsorted(edges, cu, side="right") - 1, 0, bins - 1)
    bu, bt, bb = [], [], []
    for b in range(bins):
        m = which == b
        if m.sum() >= 2:
            bu.append(float(cu[m].mean()))
            bt.append(float(np.median(ct[m])))
            bb.append(float(np.median(cb[m])))
    if not bu:
        return None
    s_top, a_top = _theil_sen(np.array(bu), np.array(bt))
    s_bot, a_bot = _theil_sen(np.array(bu), np.array(bb))
    top_off = float(np.percentile(ct - (a_top + s_top * cu), 3)) - 0.5
    bot_off = float(np.percentile(cb - (a_bot + s_bot * cu), 97)) + 0.5
    return _Envelope(
        s_top, a_top, s_bot, a_bot, min(0.0, top_off), max(0.0, bot_off),
        float(u.min()) - 0.5, float(u.max()) + 0.5, cu,
    )  # fmt: skip


def _side_thickness(
    fill: np.ndarray, weight: np.ndarray, kmax: int, through: np.ndarray | None = None
) -> list[float]:
    """Median ketebalan lapisan yang menempel pada tepi isi, per arah (kiri, kanan, atas, bawah).

    `weight` = bobot tiap piksel (1 = sepenuhnya warna outline, pecahan = piksel tepi campuran); sinar dari
    tepi isi berhenti di piksel isi atau piksel berbobot ≤ 0,1 (kecuali piksel `through`, mis. piksel teks
    ber-noise JPEG di tepi isi), jadi ketebalannya sub-piksel.
    """
    pad = kmax + 1
    f = np.pad(fill.astype(bool), pad)
    wgt = np.pad(np.where(fill > 0, 0.0, weight).astype(np.float32), pad)
    alive_px = wgt > 0.1
    if through is not None:
        alive_px |= np.pad(through.astype(bool) & (fill == 0), pad)
    out = []
    for dx, dy in ((-1, 0), (1, 0), (0, -1), (0, 1)):
        by, bx = np.nonzero(f & ~np.roll(f, (-dy, -dx), axis=(0, 1)))
        if by.size == 0:
            out.append(0.0)
            continue
        alive = np.ones(by.size, bool)
        total = np.zeros(by.size, np.float32)
        for k in range(1, kmax + 1):
            yy, xx = by + k * dy, bx + k * dx
            alive &= alive_px[yy, xx]
            if not alive.any():
                break
            total += np.where(alive, wgt[yy, xx], 0.0)
        out.append(float(np.median(total)))
    return out


def _mix_weight(crop: np.ndarray, target: np.ndarray, others: Sequence[np.ndarray]) -> np.ndarray:
    """Fraksi warna `target` per piksel, dengan asumsi piksel = campuran target dan salah satu `others`."""
    px = crop.reshape(-1, 3).astype(np.float32)
    best_t = np.zeros(len(px), np.float32)
    best_r = np.full(len(px), np.inf, np.float32)
    for x in others:
        seg = target - x
        norm = float(np.dot(seg, seg))
        if norm < 1e-6:
            continue
        t = np.clip(((px - x) @ seg) / norm, 0.0, 1.0)
        r = np.linalg.norm(px - (x + t[:, None] * seg), axis=1)
        better = r < best_r
        best_t[better] = t[better]
        best_r[better] = r[better]
    return best_t.reshape(crop.shape[:2])


def _segment_distance(p: np.ndarray, a: np.ndarray, b: np.ndarray) -> float:
    ab = b - a
    t = float(np.clip(np.dot(p - a, ab) / max(1e-9, float(np.dot(ab, ab))), 0.0, 1.0))
    return float(np.linalg.norm(p - (a + t * ab)))


def _shadow_offset(silhouette: np.ndarray, weight: np.ndarray, radius: int) -> tuple[int, int, bool]:
    """Pergeseran (dx, dy) siluet yang paling menjelaskan bayangan; glow (simetris) → (0, 0, True).

    `weight` per piksel = 2alpha - 1 (alpha = fraksi warna bayangan; +1 bayangan pekat, -1 latar, 0 = tidak
    diketahui, mis. tertutup huruf). Skor[d] = Σ weight[p] · siluet[p - d]. Karena tepi Gaussian ber-alpha 0,5
    tepat di tepi bentuk aslinya, bayangan kabur tidak menggeser estimasi.
    """
    h, w = silhouette.shape
    ph, pw = h + radius + 1, w + radius + 1
    sil = np.zeros((ph, pw), np.float32)
    sil[:h, :w] = silhouette
    wgt = np.zeros((ph, pw), np.float32)
    wgt[:h, :w] = weight
    score = np.fft.irfft2(np.fft.rfft2(wgt) * np.conj(np.fft.rfft2(sil)), s=(ph, pw))
    best = (-np.inf, 0, 0)
    for dy in range(-radius, radius + 1):
        for dx in range(-radius, radius + 1):
            value = float(score[dy % ph, dx % pw])
            if value > best[0]:
                best = (value, dx, dy)
    value, dx, dy = best
    if dx == 0 and dy == 0:
        return 0, 0, True
    base = float(score[0, 0])
    opposite = float(score[(-dy) % ph, (-dx) % pw])
    glow = opposite - base >= 0.7 * (value - base)
    return (0, 0, True) if glow else (dx, dy, False)


def _shadow_blur(alpha: np.ndarray, predicted: np.ndarray, silhouette: np.ndarray, height: float) -> float:
    """Blur bayangan sebagai `shadowBlur` kanvas (= 2 sigma Gaussian), dari profil pudaran di luar siluet.

    Tepi bentuk yang dikaburkan Gaussian ber-sigma: fraksi warna bayangan pada jarak x dari tepi =
    1 - Φ(x/sigma), jadi sigma = x / Φ⁻¹(1 - alpha). Diukur per lapisan jarak (rata-rata alpha), hanya di
    bagian yang tidak tertutup huruf.
    """
    reach = max(4, round(0.5 * height))
    outside = cv2.distanceTransform((predicted == 0).astype(np.uint8), cv2.DIST_L2, 3)
    visible = cv2.dilate(silhouette, np.ones((3, 3), np.uint8)) == 0
    zone = (predicted == 0) & (outside <= reach) & visible
    if zone.sum() < 20:
        return 0.0
    layer = np.round(outside[zone]).astype(np.int64)
    values = alpha[zone]
    normal = NormalDist()
    sigmas = []
    first = None
    for d in range(1, reach + 1):
        m = layer == d
        if m.sum() < 10:
            continue
        a = float(values[m].mean())
        first = a if first is None else first
        if 0.03 < a < 0.45:
            sigmas.append((d - 0.5) / normal.inv_cdf(1 - a))
    if not sigmas:
        return 0.0 if first is None or first <= 0.03 else float(2 * reach)
    sigma = float(np.median(sigmas))
    return 0.0 if sigma < 0.6 else 2 * sigma


# ------------------------------------------------------------------ warna per baris


@dataclass
class _Colors:
    fill: list[np.ndarray] = field(default_factory=list)
    outline: list[np.ndarray] = field(default_factory=list)
    outline_widths: list[float] = field(default_factory=list)
    shadow: list[np.ndarray] = field(default_factory=list)
    offsets: list[tuple[int, int, bool, float, int]] = field(default_factory=list)  # dx, dy, glow, blur, px
    fill_px: int = 0
    shadow_px: int = 0


def _line_colors(a: CropAnalysis, acc: _Colors) -> None:
    if a.text is None or a.fill is None:
        return
    fill = a.fill.astype(np.uint8)
    text = a.text.astype(np.uint8)
    other = (text > 0) & (fill == 0)
    crop = a.crop

    # Warna isi: buang tepi anti-alias bila huruf cukup tebal.
    core = cv2.erode(fill, np.ones((3, 3), np.uint8)) if a.height >= 16 else fill
    if core.sum() < 0.25 * fill.sum():
        core = fill
    acc.fill.append(crop[core > 0])
    acc.fill_px += int(fill.sum())

    dist = cv2.distanceTransform((fill == 0).astype(np.uint8), cv2.DIST_L2, 3)
    kmax = max(3, round(0.4 * a.height))
    fill_rgb = _median_color(crop[core > 0])
    bg_rgb = _rgb(a.background)

    # Tahap 1 (biner): adakah lapisan yang menempel di keempat sisi, dan apa warnanya?
    sides = sorted(_side_thickness(fill, other.astype(np.float32), kmax))
    rough = (sides[0] + sides[1]) / 2
    outline_zone = np.zeros_like(other)
    width = 0.0
    if sides[0] >= 1.0:  # outline menutup keempat sisi; bayangan jatuh/kabur tidak
        ring = other & (dist <= rough + 1.0)
        solid = ring & (dist >= 1.5)
        color = _median_color(crop[solid] if solid.sum() >= 10 else crop[ring])
        # Tahap 2 (sub-piksel): tebal = jumlah fraksi warna outline sepanjang sinar dari tepi isi.
        weight = _mix_weight(crop, color, [fill_rgb, bg_rgb])
        fine = sorted(_side_thickness(fill, weight, kmax, through=other))
        width = (fine[0] + fine[1]) / 2
        aa_like = (
            width < 2.5 and _segment_distance(_lab(color), _lab(fill_rgb), _lab(bg_rgb)) < AA_COLOR_DISTANCE
        )
        # Outline punya inti pekat (lapisan jarak dengan fraksi warna ≈ 1); glow hanya memudar.
        layers = [weight[(np.round(dist) == d) & (fill == 0)] for d in range(1, math.ceil(width) + 2)]
        solidity = max((float(v.mean()) for v in layers if v.size >= 10), default=0.0)
        if width >= 1.0 and not aa_like and solidity >= MIN_OUTLINE_SOLIDITY:
            outline_zone = other & (dist <= width + 2.0)
            acc.outline.append(crop[solid] if solid.sum() >= 10 else crop[ring])
            acc.outline_widths.append(width)
        else:
            width = 0.0

    # Piksel tepi isi (anti-alias) & di dalam outline tidak dihitung sebagai bayangan maupun latar.
    near = other & ~outline_zone & (dist <= (width + 2.5 if width else 1.5))
    shadow = other & ~outline_zone & ~near
    if shadow.sum() < MIN_SHADOW_SHARE * max(1, fill.sum()):
        return
    silhouette = ((fill > 0) | outline_zone).astype(np.uint8)
    # Bayangan kabur memudar ke tepinya: warna intinya = piksel paling kontras terhadap latar.
    pool = crop[shadow]
    contrast = np.linalg.norm(pool.astype(np.float32) - bg_rgb, axis=1)
    core_px = pool[contrast >= np.percentile(contrast, 70)]
    core = _median_color(core_px)
    if float(np.linalg.norm(_lab(core) - _lab(bg_rgb))) < MIN_SHADOW_CONTRAST:
        return
    alpha = _mix_weight(crop, core, [bg_rgb])
    weight = np.where((silhouette > 0) | near | outline_zone, 0.0, 2 * alpha - 1).astype(np.float32)
    radius = max(2, round(0.6 * a.height))
    dx, dy, glow = _shadow_offset(silhouette, weight, radius)
    predicted = np.roll(silhouette, (dy, dx), axis=(0, 1)) if not glow else silhouette
    blur = _shadow_blur(alpha, predicted, silhouette, a.height)
    acc.shadow.append(core_px)
    acc.offsets.append((dx, dy, glow, blur, int(shadow.sum())))
    acc.shadow_px += int(shadow.sum())


# ------------------------------------------------------------------ kelompok


def _keystone(good: Sequence[_Line], theta: float, origin: np.ndarray) -> float:
    """Perubahan kemiringan tepi tegak huruf sepanjang baris, k = d(du/dv)/du (perspektif "keystone").

    Kemiringan lokal t = du/dv tepi yang hampir tegak diambil dari gradien isi huruf; t = t₀ + k·u. t₀ (huruf
    miring/italic) sengaja tidak dipakai: itu sifat font, bukan perspektif.
    """
    c, s_ = math.cos(theta), math.sin(theta)
    us, ts = [], []
    for ln in good:
        a = ln.analysis
        if a is None or a.fill is None:
            continue
        f = cv2.GaussianBlur(a.fill.astype(np.float32), (0, 0), 1.0)
        gx = cv2.Sobel(f, cv2.CV_32F, 1, 0, ksize=3)
        gy = cv2.Sobel(f, cv2.CV_32F, 0, 1, ksize=3)
        mag = np.hypot(gx, gy)
        if float(mag.max()) <= 0:
            continue
        ys, xs = np.nonzero(mag > 0.3 * float(mag.max()))
        gu = gx[ys, xs] * c + gy[ys, xs] * s_
        gv = -gx[ys, xs] * s_ + gy[ys, xs] * c
        keep = np.abs(gu) > 2.5 * np.abs(gv)
        if keep.sum() < 20:
            continue
        xy = np.stack([xs[keep] + a.x0 + 0.5, ys[keep] + a.y0 + 0.5], axis=1).astype(np.float64)
        u, _ = _to_frame(xy, theta, origin)
        us.append(u)
        ts.append(-gv[keep] / gu[keep])
    if not us:
        return 0.0
    u = np.concatenate(us)
    t = np.concatenate(ts)
    bins = int(np.clip(u.size // 60, 2, 16))
    edges = np.quantile(u, np.linspace(0, 1, bins + 1))
    bu, bt = [], []
    for i in range(bins):
        m = (u >= edges[i]) & (u <= edges[i + 1])
        if m.sum() >= 15:
            bu.append(float(np.median(u[m])))
            bt.append(float(np.median(t[m])))
    if len(bu) < 3:
        return 0.0
    k, _ = _theil_sen(np.array(bu), np.array(bt))
    return k


def _uppercase(texts: Sequence[str | None]) -> bool | None:
    letters = [ch for t in texts if t for ch in t if ch.upper() != ch.lower()]
    if not letters:
        return None
    return sum(ch.isupper() for ch in letters) / len(letters) >= 0.8


def _letter_gaps(env: _Envelope, text: str | None) -> list[float]:
    """Celah kosong antarhuruf (px) dalam satu baris; celah antarkata (sebanyak spasi) dibuang."""
    if not text or len(text.strip()) < 2:
        return []
    cols = np.unique(np.floor(env.columns).astype(np.int64))
    gaps = np.diff(cols) - 1
    gaps = np.sort(gaps[gaps > 0].astype(np.float64))
    words = text.split()
    spaces = len(words) - 1
    if spaces > 0:
        gaps = gaps[: max(0, gaps.size - spaces)]
    expected = sum(len(w) for w in words) - len(words)
    if expected < 1 or gaps.size < 0.5 * expected:
        return []  # huruf bersambung/bersentuhan: tidak bisa diukur
    return gaps.tolist()


def _fallback_fill(background: str) -> str:
    lum = float(np.dot(_rgb(background), [0.299, 0.587, 0.114])) / 255.0
    return "#ffffff" if lum < 0.5 else "#000000"


def _estimate_group(rgb: np.ndarray, group: StyleGroup, avoid: Sequence[Sequence[Point]]) -> GroupStyle:
    lines = [_Line(line, analyze_region(rgb, line.polygon, avoid)) for line in group.lines]
    good = [ln for ln in lines if ln.analysis is not None and ln.analysis.fill is not None]
    failed = [ln for ln in lines if ln not in good]
    reason = next((ln.analysis.reason if ln.analysis else "empty" for ln in failed), None)
    background = next((ln.analysis.background for ln in lines if ln.analysis is not None), "#808080")
    texts = [ln.line.text for ln in lines]
    uppercase = _uppercase(texts)

    # Rotasi per baris: arah poligon + sisa kemiringan amplop isi huruf.
    for ln in good:
        a = ln.analysis
        if a is None or a.fill is None:
            continue
        ys, xs = np.nonzero(a.fill)
        ln.fill_xy = np.stack([xs + a.x0 + 0.5, ys + a.y0 + 0.5], axis=1).astype(np.float64)
        theta0 = _polygon_angle(ln.line.polygon)
        u, v = _to_frame(ln.fill_xy, theta0, ln.fill_xy.mean(axis=0))
        env = _envelope(u, v)
        residual = math.atan((env.s_top + env.s_bot) / 2) if env else 0.0
        ln.theta = theta0 + (residual if abs(math.degrees(residual)) <= MAX_RESIDUAL_DEG else 0.0)
        ln.width = float(np.ptp(u)) if u.size else 0.0

    if good:
        weights = np.array([max(1.0, ln.width) for ln in good])
        theta = float(np.average([ln.theta for ln in good], weights=weights))
        points = np.concatenate([ln.fill_xy for ln in good if ln.fill_xy is not None])
    else:
        theta = float(np.mean([_polygon_angle(ln.line.polygon) for ln in lines]))
        points = np.concatenate([np.asarray(ln.line.polygon, np.float64) for ln in lines])
    origin = points.mean(axis=0)

    envs: list[tuple[_Envelope, StyleLine]] = []
    for ln in good:
        if ln.fill_xy is None:
            continue
        env = _envelope(*_to_frame(ln.fill_xy, theta, origin))
        if env is not None:
            envs.append((env, ln.line))
    envs.sort(key=lambda item: item[0].top(item[0].u_mid))

    colors = _Colors()
    for ln in good:
        if ln.analysis is not None:
            _line_colors(ln.analysis, colors)

    if envs:
        first, last = envs[0][0], envs[-1][0]
        s_top, s_bot = first.s_top, last.s_bot
        a_top, a_bot = first.a_top + first.top_off, last.a_bot + last.bot_off
        u0 = min(e.u_min for e, _ in envs)
        u1 = max(e.u_max for e, _ in envs)
        letter_height = float(np.median([e.height for e, _ in envs]))
        # Perbedaan kemiringan kecil = derau, bukan perspektif.
        if abs(s_top - s_bot) * (u1 - u0) < max(2.0, 0.08 * letter_height):
            mean = (s_top + s_bot) / 2
            a_top += (s_top - mean) * (u0 + u1) / 2
            a_bot += (s_bot - mean) * (u0 + u1) / 2
            s_top = s_bot = mean
    else:
        s_top = s_bot = 0.0
        u0 = u1 = a_top = a_bot = 0.0
        letter_height = 0.0

    # Sisi kiri/kanan: tegak di bingkai, kecuali perspektif keystone yang cukup besar (tepi tegak mengerucut).
    t_left = t_right = 0.0
    if envs and good:
        k = _keystone(good, theta, origin)
        # Selisih geser sisi kiri vs kanan sepanjang tinggi huruf harus terlihat (> 2 px & > 6 % tinggi).
        if abs(k) * (u1 - u0) * letter_height >= max(2.0, 0.06 * letter_height):
            mid = (u0 + u1) / 2
            t_left, t_right = k * (u0 - mid), k * (u1 - mid)

    # Baris gagal (atau tanpa isi terukur): perluas quad agar mencakup poligonnya.
    missing = [ln for ln in lines if all(ln.line is not line for _, line in envs)]
    if missing:
        pts = np.concatenate([np.asarray(ln.line.polygon, np.float64) for ln in missing])
        pu, pv = _to_frame(pts, theta, origin)
        if not envs:
            u0, u1 = float(pu.min()), float(pu.max())
            a_top, a_bot = float(pv.min()), float(pv.max())
            letter_height = CAP_RATIO * float(np.median([text_height(ln.line.polygon) for ln in missing]))
        else:
            u0, u1 = min(u0, float(pu.min())), max(u1, float(pu.max()))
            a_top = min(a_top, float((pv - s_top * pu).min()))
            a_bot = max(a_bot, float((pv - s_bot * pu).max()))

    if t_left or t_right:
        # Garis sisi u = base + t·(v - v_mid) yang membatasi semua isi huruf.
        pu, pv = _to_frame(points, theta, origin)
        v_mid = (a_top + a_bot) / 2 + (s_top + s_bot) / 2 * (u0 + u1) / 2
        base_l = float((pu - t_left * (pv - v_mid)).min())
        base_r = float((pu - t_right * (pv - v_mid)).max())
    else:
        v_mid, base_l, base_r = 0.0, u0, u1

    def corner(base: float, t: float, a: float, slope: float) -> list[float]:
        # Perpotongan sisi u = base + t·(v - v_mid) dengan garis v = a + slope·u.
        v = (a + slope * (base - t * v_mid)) / (1 - slope * t)
        return _from_frame(base + t * (v - v_mid), v, theta, origin)

    quad = [
        corner(base_l, t_left, a_top, s_top),
        corner(base_r, t_right, a_top, s_top),
        corner(base_r, t_right, a_bot, s_bot),
        corner(base_l, t_left, a_bot, s_bot),
    ]
    rotation = math.degrees(theta + math.atan((s_top + s_bot) / 2))
    ratio = X_RATIO if uppercase is False else CAP_RATIO
    font_size = max(1.0, letter_height / ratio)

    # Perataan & line-height dari baris-baris (bingkai kelompok).
    align = "center"
    line_height: float | None = None
    if len(envs) >= 2:
        lefts = np.array([e.u_min for e, _ in envs])
        rights = np.array([e.u_max for e, _ in envs])
        spreads = [float(np.ptp(lefts)), float(np.ptp((lefts + rights) / 2)), float(np.ptp(rights))]
        if float(np.ptp(rights - lefts)) >= 0.25 * letter_height and min(spreads) <= letter_height:
            align = ("left", "center", "right")[int(np.argmin(spreads))]
    if len(lines) >= 2 and envs:
        # Baris gagal ditempatkan dari pusat poligonnya agar jarak antarbaris tidak berlipat.
        baselines = [e.bottom(0.0) for e, _ in envs]
        for ln in missing:
            _, pv = _to_frame(np.asarray(ln.line.polygon, np.float64), theta, origin)
            baselines.append(float(pv.mean()) + letter_height / 2)
        steps = np.diff(np.sort(np.array(baselines)))
        if steps.size:
            line_height = float(np.clip(np.median(steps) / font_size, 0.5, 3.0))

    gaps = [g for e, line in envs for g in _letter_gaps(e, line.text)]
    tracking = 0.0
    if gaps:
        tracking = float(np.clip(np.median(gaps) / font_size - NORMAL_GAP_EM, -0.1, 1.0))
        if abs(tracking) < 0.06:
            tracking = 0.0

    stroke = None
    if colors.outline and colors.outline_widths:
        stroke = Stroke(
            _hex(_median_color(np.concatenate(colors.outline))),
            round(float(np.median(colors.outline_widths)), 1),
        )
    shadow = None
    if colors.shadow and colors.shadow_px >= MIN_SHADOW_SHARE * max(1, colors.fill_px):
        main = max(colors.offsets, key=lambda o: o[4])
        dx, dy = (0, 0) if main[2] else (main[0], main[1])
        blur = float(np.median([o[3] for o in colors.offsets]))
        shadow = Shadow(
            _hex(_median_color(np.concatenate(colors.shadow))), float(dx), float(dy), round(blur, 1)
        )

    fill = _hex(_median_color(np.concatenate(colors.fill))) if colors.fill else _fallback_fill(background)

    return GroupStyle(
        id=group.id,
        low_confidence=bool(failed) or not envs,
        reason=reason if failed else (None if envs else "unclear"),
        fill=fill,
        stroke=stroke,
        shadow=shadow,
        letter_height=round(letter_height, 1),
        font_size=round(font_size, 1),
        tracking=round(tracking, 2),
        line_height=round(line_height, 2) if line_height is not None else None,
        rotation=round(rotation, 1),
        quad=[[round(x, 1), round(y, 1)] for x, y in quad],
        align=align,
        uppercase=uppercase,
        background=background,
        lines=len(lines),
    )


def estimate_styles(
    rgb: np.ndarray, groups: Sequence[StyleGroup], avoid: Sequence[Sequence[Point]] = ()
) -> StyleResult:
    """Gaya per kelompok. `avoid` = poligon teks lain (bukan latar), sama dengan masker."""
    t0 = time.perf_counter()
    out = [_estimate_group(rgb, g, avoid) for g in groups]
    return StyleResult(out, {"style_ms": round((time.perf_counter() - t0) * 1000)})
