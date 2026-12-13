"""Inpainting area bermasker (T-16, ARSITEKTUR §4.1).

Masker (0/255, seukuran gambar) dipecah menjadi kelompok: komponen yang berdekatan (jarak < `gap`)
digabung agar satu pita teks = satu potongan. Tiap kelompok diisi dengan salah satu metode:

- `cv_ns` / `cv_telea`: OpenCV Navier-Stokes / Telea pada potongan konteks (cepat, ±0,3 dtk).
- `flat`: warna rata (warna diberikan, atau median cincin latar di sekeliling masker).
- `lama`: LaMa (ONNX, input tetap 512x512). Strategi potongan untuk pita lebar dipilih di `LAMA_STRATEGIES`.

Hasil = patch RGBA per kelompok: RGB hasil isi, alfa = 1 di dalam masker dan menurun ke 0 dalam `feather` px
di luar masker. Di luar masker yang sudah di-feather alfa = 0, sehingga gambar asli tidak berubah sama
sekali di sana.

Hapus ulang (T-17): bila masker sebelumnya diberikan, hanya kelompok masker baru yang berada dekat piksel yang
berubah (ditambah/dikurangi kuas) yang diisi ulang (`only`), dan piksel yang dikeluarkan dari masker menjadi
masker "pulihkan" (`restore_masks`): editor menampilkan gambar asli di sana, di atas patch lama.

Fungsi murni: tidak menyimpan berkas atau log isi gambar.
"""

from __future__ import annotations

import time
from collections.abc import Callable, Sequence
from dataclasses import dataclass, field
from typing import Any, Literal

import cv2
import numpy as np

Method = Literal["lama", "cv_telea", "cv_ns", "flat"]
Strategy = Literal["square", "resize", "tiles"]

METHODS: tuple[Method, ...] = ("lama", "cv_telea", "cv_ns", "flat")
LAMA_STRATEGIES: tuple[Strategy, ...] = ("square", "resize", "tiles")
DEFAULT_STRATEGY: Strategy = "square"

LAMA_SIZE = 512
MAX_FEATHER = 4
MERGE_AREA = 1.3
CV_RADIUS = 5
# Kelompok masker baru dalam jarak ini (px) dari piksel yang berubah ikut diisi ulang saat hapus ulang.
TOUCH = 8


@dataclass
class Patch:
    x: int
    y: int
    rgba: np.ndarray  # uint8 HxWx4
    method: Method
    pixels: int  # piksel masker yang ditutup patch ini


@dataclass
class RestoreMask:
    x: int
    y: int
    mask: np.ndarray  # uint8 HxW, 255 = tampilkan gambar asli
    pixels: int


@dataclass
class InpaintResult:
    patches: list[Patch]
    timings: dict[str, int] = field(default_factory=dict)
    lama_runs: int = 0


class LamaEngine:
    """Pembungkus sesi ONNX LaMa (Carve/LaMa-ONNX): `image` [N,3,512,512] 0..1, `mask` [N,1,512,512] 0/1,
    keluaran [N,3,512,512] 0..255."""

    def __init__(self, session: Any) -> None:
        self._session = session
        names = [i.name for i in session.get_inputs()]
        self._image = "image" if "image" in names else names[0]
        self._mask = "mask" if "mask" in names else names[1]

    def run(self, rgb: np.ndarray, mask: np.ndarray) -> np.ndarray:
        m = (mask > 0).astype(np.float32)[None, None]
        # Area bermasker dikosongkan seperti pelatihan LaMa (img * (1 - mask)); tanpa ini bentuk huruf asli
        # "bocor" ke hasil sebagai bayangan samar.
        image = rgb.astype(np.float32).transpose(2, 0, 1)[None] / 255.0 * (1.0 - m)
        out = self._session.run(None, {self._image: image, self._mask: m})[0][0]
        return np.clip(out.transpose(1, 2, 0), 0, 255).astype(np.uint8)


Runner = Callable[[np.ndarray, np.ndarray], np.ndarray]


# ------------------------------------------------------------------ kelompok & bantu


def auto_gap(heights: Sequence[int]) -> int:
    """Jarak gabung bawaan: 0,8 x tinggi komponen median (spasi antarkata < tinggi huruf), minimal 16 px."""
    return max(16, round(0.8 * float(np.median(heights)))) if len(heights) else 16


def groups(mask: np.ndarray, gap: int | None = None) -> list[tuple[int, int, int, int]]:
    """Kotak (x0, y0, x1, y1) per kelompok komponen masker; kotak yang berjarak < gap digabung."""
    n, _, stats, _ = cv2.connectedComponentsWithStats((mask > 0).astype(np.uint8), connectivity=8)
    rows = np.asarray(stats)[1:n]
    boxes = [[int(s[0]), int(s[1]), int(s[0] + s[2]), int(s[1] + s[3])] for s in rows]
    if gap is None:
        gap = auto_gap([int(s[3]) for s in rows])
    merged = True
    while merged:
        merged = False
        out: list[list[int]] = []
        for box in boxes:
            for other in out:
                if (
                    box[0] < other[2] + gap
                    and other[0] < box[2] + gap
                    and box[1] < other[3] + gap
                    and other[1] < box[3] + gap
                ):
                    other[0], other[1] = min(other[0], box[0]), min(other[1], box[1])
                    other[2], other[3] = max(other[2], box[2]), max(other[3], box[3])
                    merged = True
                    break
            else:
                out.append(list(box))
        boxes = out
    return sorted((b[0], b[1], b[2], b[3]) for b in boxes)


def _disk(radius: int) -> np.ndarray:
    return cv2.getStructuringElement(cv2.MORPH_ELLIPSE, (2 * radius + 1, 2 * radius + 1))


def changes(mask: np.ndarray, previous: np.ndarray) -> tuple[np.ndarray, np.ndarray]:
    """(ditambahkan, dikurangi): piksel yang masuk masker baru, dan yang keluar dari masker sebelumnya."""
    new, old = mask > 0, previous > 0
    return new & ~old, old & ~new


def restore_masks(mask: np.ndarray, previous: np.ndarray, feather: int = 2) -> list[RestoreMask]:
    """Masker "pulihkan" untuk piksel yang dikeluarkan dari masker.

    Patch lama menutup masker lamanya plus `feather` px, jadi area yang dikurangi dilebarkan feather + 1 px
    (tanpa masuk ke masker baru, yang diisi ulang di atasnya). Dipecah per kelompok agar potongannya kecil."""
    _, removed = changes(mask, previous)
    if not removed.any():
        return []
    grown = (cv2.dilate(removed.astype(np.uint8), _disk(int(np.clip(feather, 0, MAX_FEATHER)) + 1)) > 0) & ~(
        mask > 0
    )
    out: list[RestoreMask] = []
    for x0, y0, x1, y1 in groups(grown.astype(np.uint8), TOUCH):
        crop = grown[y0:y1, x0:x1]
        out.append(RestoreMask(x0, y0, crop.astype(np.uint8) * 255, int(crop.sum())))
    return out


def _expand(box: tuple[int, int, int, int], margin: int, w: int, h: int) -> tuple[int, int, int, int]:
    x0, y0, x1, y1 = box
    return max(0, x0 - margin), max(0, y0 - margin), min(w, x1 + margin), min(h, y1 + margin)


def feather_alpha(mask: np.ndarray, feather: int) -> np.ndarray:
    """Alfa float 0..1: 1 di masker, turun linear ke 0 sejauh `feather` px di luar masker, 0 di luar itu."""
    inside = mask > 0
    if feather <= 0:
        return inside.astype(np.float32)
    dist = cv2.distanceTransform((~inside).astype(np.uint8), cv2.DIST_L2, cv2.DIST_MASK_PRECISE)
    alpha = np.clip(1.0 - dist / (feather + 1.0), 0.0, 1.0)
    alpha[dist > feather] = 0.0
    alpha[inside] = 1.0
    return alpha.astype(np.float32)


def ring_color(rgb: np.ndarray, mask: np.ndarray, width: int = 4) -> np.ndarray:
    """Median warna cincin latar tepat di luar masker (untuk Warna rata otomatis)."""
    inside = (mask > 0).astype(np.uint8)
    ring = (cv2.dilate(inside, cv2.getStructuringElement(cv2.MORPH_ELLIPSE, (2 * width + 1,) * 2)) > 0) & (
        inside == 0
    )
    px = rgb[ring]
    if px.size == 0:
        px = rgb.reshape(-1, 3)
    return np.median(px, axis=0).astype(np.uint8)


def parse_color(value: str | None) -> np.ndarray | None:
    if value is None:
        return None
    v = value.lstrip("#")
    return np.array([int(v[i : i + 2], 16) for i in (0, 2, 4)], np.uint8)


# ------------------------------------------------------------------ LaMa: strategi potongan


def _square_box(
    box: tuple[int, int, int, int], margin: int, w_img: int, h_img: int
) -> tuple[int, int, int, int]:
    """Kotak konteks persegi di sekitar kelompok (dipotong ke batas gambar)."""
    x0, y0, x1, y1 = _expand(box, margin, w_img, h_img)
    side = max(x1 - x0, y1 - y0)
    cx, cy = (x0 + x1) / 2, (y0 + y1) / 2
    sw, sh = min(side, w_img), min(side, h_img)
    ax0 = round(min(max(cx - sw / 2, 0), w_img - sw))
    ay0 = round(min(max(cy - sh / 2, 0), h_img - sh))
    return (ax0, ay0, ax0 + sw, ay0 + sh)


def _lama_square(
    rgb: np.ndarray, mask: np.ndarray, box: tuple[int, int, int, int], run: Runner, margin: int
) -> tuple[np.ndarray, tuple[int, int, int, int], int]:
    """Konteks diperluas menjadi persegi (latar asli di sekitar pita), diperkecil seragam ke 512.

    Tanpa distorsi; hasil diperbesar kembali ke ukuran asli."""
    h_img, w_img = mask.shape
    crop_box = _square_box(box, margin, w_img, h_img)
    return _lama_resize_box(rgb, mask, crop_box, run), crop_box, 1


def _area(b: tuple[int, int, int, int]) -> int:
    return (b[2] - b[0]) * (b[3] - b[1])


def merge_crops(
    crops: Sequence[tuple[int, int, int, int]],
) -> list[tuple[tuple[int, int, int, int], list[int]]]:
    """Gabungkan potongan konteks yang hampir sama (gabungan <= MERGE_AREA x yang terbesar) agar LaMa cukup
    berjalan sekali: pada meme, persegi pita atas & bawah sama-sama terpotong setinggi gambar."""
    clusters: list[tuple[tuple[int, int, int, int], list[int]]] = [(c, [i]) for i, c in enumerate(crops)]
    merged = True
    while merged:
        merged = False
        for a in range(len(clusters)):
            for b in range(a + 1, len(clusters)):
                (ca, ia), (cb, ib) = clusters[a], clusters[b]
                u = (min(ca[0], cb[0]), min(ca[1], cb[1]), max(ca[2], cb[2]), max(ca[3], cb[3]))
                if _area(u) <= MERGE_AREA * max(_area(ca), _area(cb)):
                    clusters[a] = (u, ia + ib)
                    del clusters[b]
                    merged = True
                    break
            if merged:
                break
    return clusters


def _lama_resize_box(
    rgb: np.ndarray, mask: np.ndarray, crop_box: tuple[int, int, int, int], run: Runner
) -> np.ndarray:
    x0, y0, x1, y1 = crop_box
    crop = rgb[y0:y1, x0:x1]
    m = mask[y0:y1, x0:x1]
    h, w = m.shape
    interp = cv2.INTER_AREA if max(h, w) > LAMA_SIZE else cv2.INTER_CUBIC
    small = cv2.resize(crop, (LAMA_SIZE, LAMA_SIZE), interpolation=interp)
    # Masker diperkecil dengan INTER_AREA lalu ambang rendah: garis tipis tidak hilang saat diperkecil.
    small_m = (
        cv2.resize((m > 0).astype(np.float32), (LAMA_SIZE, LAMA_SIZE), interpolation=cv2.INTER_AREA) > 0.01
    )
    small_m = cv2.dilate(small_m.astype(np.uint8), np.ones((3, 3), np.uint8))
    out = run(small, small_m)
    return cv2.resize(out, (w, h), interpolation=cv2.INTER_CUBIC)


def _lama_resize(
    rgb: np.ndarray, mask: np.ndarray, box: tuple[int, int, int, int], run: Runner, margin: int
) -> tuple[np.ndarray, tuple[int, int, int, int], int]:
    """Potongan konteks diregangkan langsung ke 512x512 (pita lebar terdistorsi)."""
    h_img, w_img = mask.shape
    crop_box = _expand(box, margin, w_img, h_img)
    return _lama_resize_box(rgb, mask, crop_box, run), crop_box, 1


def _lama_tiles(
    rgb: np.ndarray, mask: np.ndarray, box: tuple[int, int, int, int], run: Runner, margin: int
) -> tuple[np.ndarray, tuple[int, int, int, int], int]:
    """Ubin 512x512 bertumpuk pada skala asli (diperkecil hanya bila pita lebih tinggi dari 512)."""
    h_img, w_img = mask.shape
    x0, y0, x1, y1 = _expand(box, margin, w_img, h_img)
    scale = min(1.0, LAMA_SIZE / max(1, y1 - y0))
    # Ubin butuh tinggi 512 (skala ubin): perluas konteks vertikal bila gambar cukup tinggi.
    need = int(np.ceil(LAMA_SIZE / scale))
    if y1 - y0 < need:
        cy = (y0 + y1) / 2
        hh = min(need, h_img)
        y0 = round(min(max(cy - hh / 2, 0), h_img - hh))
        y1 = y0 + hh
    if x1 - x0 < need:
        cx = (x0 + x1) / 2
        ww = min(need, w_img)
        x0 = round(min(max(cx - ww / 2, 0), w_img - ww))
        x1 = x0 + ww
    crop = rgb[y0:y1, x0:x1]
    m = (mask[y0:y1, x0:x1] > 0).astype(np.uint8)
    h, w = m.shape
    sw, sh = max(1, round(w * scale)), max(1, round(h * scale))
    work = cv2.resize(crop, (sw, sh), interpolation=cv2.INTER_AREA) if scale < 1 else crop.copy()
    wm = (
        (cv2.resize(m.astype(np.float32), (sw, sh), interpolation=cv2.INTER_AREA) > 0.01).astype(np.uint8)
        if scale < 1
        else m
    )
    # Tempel ke kanvas minimal 512 (gambar sangat kecil: pantulkan tepi).
    ph, pw = max(0, LAMA_SIZE - sh), max(0, LAMA_SIZE - sw)
    if ph or pw:
        work = cv2.copyMakeBorder(work, 0, ph, 0, pw, cv2.BORDER_REPLICATE)
        wm = cv2.copyMakeBorder(wm, 0, ph, 0, pw, cv2.BORDER_CONSTANT, value=0)
    ph_all, pw_all = wm.shape
    result = work.copy()
    weight = np.zeros((ph_all, pw_all), np.float32)
    acc = np.zeros((ph_all, pw_all, 3), np.float32)
    step = LAMA_SIZE - 128
    xs = list(range(0, max(1, pw_all - LAMA_SIZE + 1), step))
    if xs[-1] != pw_all - LAMA_SIZE:
        xs.append(pw_all - LAMA_SIZE)
    ys = list(range(0, max(1, ph_all - LAMA_SIZE + 1), step))
    if ys[-1] != ph_all - LAMA_SIZE:
        ys.append(ph_all - LAMA_SIZE)
    runs = 0
    ramp = np.minimum(np.arange(LAMA_SIZE) + 1, np.arange(LAMA_SIZE)[::-1] + 1).astype(np.float32)
    window = np.minimum(ramp[:, None], ramp[None, :])
    for ty in ys:
        for tx in xs:
            tile_m = wm[ty : ty + LAMA_SIZE, tx : tx + LAMA_SIZE]
            if not tile_m.any():
                continue
            out = run(
                work[ty : ty + LAMA_SIZE, tx : tx + LAMA_SIZE], cv2.dilate(tile_m, np.ones((3, 3), np.uint8))
            )
            runs += 1
            acc[ty : ty + LAMA_SIZE, tx : tx + LAMA_SIZE] += out.astype(np.float32) * window[..., None]
            weight[ty : ty + LAMA_SIZE, tx : tx + LAMA_SIZE] += window
    filled = weight > 0
    result[filled] = (acc[filled] / weight[filled][:, None]).astype(np.uint8)
    result = result[:sh, :sw]
    if scale < 1:
        result = cv2.resize(result, (w, h), interpolation=cv2.INTER_CUBIC)
    return result, (x0, y0, x1, y1), runs


_LAMA = {"square": _lama_square, "resize": _lama_resize, "tiles": _lama_tiles}


def harmonize(original: np.ndarray, filled: np.ndarray, mask: np.ndarray, height: int) -> np.ndarray:
    """Koreksi warna frekuensi rendah.

    Selisih (asli - hasil) di cincin tepat di luar masker disebarkan halus ke dalam masker (konvolusi
    ternormalisasi). Menghilangkan "bayangan" bentuk huruf akibat pergeseran warna LaMa
    setelah diperkecil/diperbesar."""
    inside = (mask > 0).astype(np.uint8)
    ring = (cv2.dilate(inside, np.ones((7, 7), np.uint8)) > 0) & (inside == 0)
    if not ring.any():
        return filled
    diff = (original.astype(np.float32) - filled.astype(np.float32)) * ring[..., None]
    sigma = max(3.0, 0.35 * height)
    num = cv2.GaussianBlur(diff, (0, 0), sigma)
    den = cv2.GaussianBlur(ring.astype(np.float32), (0, 0), sigma)[..., None]
    correction = np.where(den > 1e-3, num / np.maximum(den, 1e-3), 0.0)
    out = filled.astype(np.float32)
    out[inside > 0] += correction[inside > 0]
    return np.clip(np.round(out), 0, 255).astype(np.uint8)


# ------------------------------------------------------------------ utama


def inpaint(
    rgb: np.ndarray,
    mask: np.ndarray,
    method: Method,
    *,
    color: str | None = None,
    feather: int = 2,
    lama: Runner | None = None,
    strategy: Strategy = DEFAULT_STRATEGY,
    gap: int | None = None,
    harmonize_colors: bool = True,
    only: np.ndarray | None = None,
) -> InpaintResult:
    """Isi kelompok masker dengan `method`; kembalikan patch RGBA per kelompok.

    `only` (opsional, seukuran gambar): hanya kelompok yang pikselnya berjarak <= TOUCH dari `only` yang
    diisi. Kelompok dihitung dari seluruh masker, jadi tahap cepat & LaMa memilih kelompok yang sama."""
    t0 = time.perf_counter()
    h_img, w_img = mask.shape[:2]
    feather = int(np.clip(feather, 0, MAX_FEATHER))
    binary = (mask > 0).astype(np.uint8)
    boxes = groups(binary, gap)
    if only is not None:
        near = (cv2.dilate((only > 0).astype(np.uint8), _disk(TOUCH)) > 0) & (binary > 0)
        boxes = [b for b in boxes if near[b[1] : b[3], b[0] : b[2]].any()]
    fixed = parse_color(color)
    if method == "lama" and lama is None:
        raise ValueError("lama runner missing")

    # Pemilik tiap piksel masker (indeks kelompok + 1): kotak kelompok tidak saling tumpang-tindih, jadi
    # kelompok lain yang ikut masuk potongan konteks tidak diisi dua kali.
    owner = np.zeros(binary.shape, np.int32)
    for i, (x0, y0, x1, y1) in enumerate(boxes):
        owner[y0:y1, x0:x1][binary[y0:y1, x0:x1] > 0] = i + 1
    margins = [max(16, round(0.5 * min(b[2] - b[0], b[3] - b[1]))) for b in boxes]

    def own(i: int, region: tuple[int, int, int, int] | None = None) -> np.ndarray:
        x0, y0, x1, y1 = region or (0, 0, w_img, h_img)
        return (owner[y0:y1, x0:x1] == i + 1).astype(np.uint8)

    fills: dict[int, tuple[np.ndarray, tuple[int, int, int, int]]] = {}
    lama_runs = 0
    if method == "lama" and lama is not None:
        if strategy == "square":
            crops = [_square_box(b, m, w_img, h_img) for b, m in zip(boxes, margins, strict=True)]
            for crop_box, members in merge_crops(crops):
                combined = np.isin(owner, [i + 1 for i in members]).astype(np.uint8)
                filled = _lama_resize_box(rgb, combined, crop_box, lama)
                lama_runs += 1
                if harmonize_colors:
                    cx0, cy0, cx1, cy1 = crop_box
                    height = min(min(boxes[i][2] - boxes[i][0], boxes[i][3] - boxes[i][1]) for i in members)
                    filled = harmonize(rgb[cy0:cy1, cx0:cx1], filled, combined[cy0:cy1, cx0:cx1], height)
                for i in members:
                    fills[i] = (filled, crop_box)
        else:
            for i, box in enumerate(boxes):
                mine = own(i)
                filled, crop_box, runs = _LAMA[strategy](rgb, mine, box, lama, margins[i])
                lama_runs += runs
                if harmonize_colors:
                    cx0, cy0, cx1, cy1 = crop_box
                    height = min(box[2] - box[0], box[3] - box[1])
                    filled = harmonize(rgb[cy0:cy1, cx0:cx1], filled, mine[cy0:cy1, cx0:cx1], height)
                fills[i] = (filled, crop_box)
    else:
        for i, box in enumerate(boxes):
            crop_box = _expand(box, margins[i] + feather, w_img, h_img)
            x0, y0, x1, y1 = crop_box
            crop = rgb[y0:y1, x0:x1]
            m = own(i, crop_box)
            if method == "flat":
                fill = fixed if fixed is not None else ring_color(crop, m)
                filled = np.empty_like(crop)
                filled[:] = fill
            else:
                flag = cv2.INPAINT_TELEA if method == "cv_telea" else cv2.INPAINT_NS
                filled = cv2.inpaint(np.ascontiguousarray(crop), m * 255, CV_RADIUS, flag)
            fills[i] = (filled, crop_box)

    patches: list[Patch] = []
    for i, box in enumerate(boxes):
        filled, crop_box = fills[i]
        # Patch = kotak kelompok + feather (di dalam potongan), alfa dari masker kelompok.
        px0, py0, px1, py1 = _expand(box, feather, w_img, h_img)
        cx0, cy0 = crop_box[0], crop_box[1]
        rgb_patch = filled[py0 - cy0 : py1 - cy0, px0 - cx0 : px1 - cx0]
        mine = own(i, (px0, py0, px1, py1))
        alpha = feather_alpha(mine, feather)
        rgba = np.zeros((py1 - py0, px1 - px0, 4), np.uint8)
        visible = alpha > 0
        rgba[..., :3][visible] = rgb_patch[visible]
        rgba[..., 3] = np.round(alpha * 255).astype(np.uint8)
        patches.append(Patch(px0, py0, rgba, method, int(mine.sum())))

    return InpaintResult(patches, {"inpaint_ms": round((time.perf_counter() - t0) * 1000)}, lama_runs)


def composite(rgb: np.ndarray, patches: Sequence[Patch]) -> np.ndarray:
    """Tempel patch ke gambar (alpha blending) untuk test & QA; editor melakukan hal yang sama di kanvas."""
    out = rgb.astype(np.float32).copy()
    for p in patches:
        h, w = p.rgba.shape[:2]
        a = p.rgba[..., 3:4].astype(np.float32) / 255.0
        region = out[p.y : p.y + h, p.x : p.x + w]
        region[:] = region * (1 - a) + p.rgba[..., :3].astype(np.float32) * a
    return np.clip(np.round(out), 0, 255).astype(np.uint8)
