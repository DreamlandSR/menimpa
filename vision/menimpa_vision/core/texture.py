"""Estimasi & penyamaan tekstur gambar (T-24, ARSITEKTUR §4.2 #4).

Mengestimasi tiga ciri tekstur di sekitar area teks/inpaint:
1. `noise_sigma`: MAD pada residu high-pass Immerkær (1996).
2. `blur_sigma`: dari varians Laplacian pada area sekitar.
3. `jpeg_quality`: dari tabel kuantisasi JPEG bila berkas asli JPEG, atau dari energi batas blok 8x8.

Penerapan (`apply_texture`): blur Gaussian -> noise Gaussian -> siklus encode/decode JPEG pada kualitas
terestimasi, dikendalikan oleh sakelar `enabled` dan kekuatan `strength` (0-1).
Fungsi murni: tidak menulis berkas atau mencatat isi gambar.
"""

from __future__ import annotations

import io
import math
from dataclasses import dataclass

import cv2
import numpy as np
from PIL import Image

# Kernel high-pass Immerkær untuk estimasi varians noise Gaussian bebas struktur tepi.
_IMMERKAER_KERNEL = np.array([[1, -2, 1], [-2, 4, -2], [1, -2, 1]], dtype=np.float32)

# Tabel kuantisasi luminans standar IJG (kualitas 50).
_IJG_LUMA_50 = np.array(
    [
        [16, 11, 10, 16, 24, 40, 51, 61],
        [12, 12, 14, 19, 26, 58, 60, 55],
        [14, 13, 16, 24, 40, 57, 69, 56],
        [14, 17, 22, 29, 51, 87, 80, 62],
        [18, 22, 37, 56, 68, 109, 103, 77],
        [24, 35, 55, 64, 81, 104, 113, 92],
        [49, 64, 78, 87, 103, 121, 120, 101],
        [72, 92, 95, 98, 112, 100, 103, 99],
    ],
    dtype=np.float32,
)


@dataclass(frozen=True)
class TextureProfile:
    noise_sigma: float
    blur_sigma: float
    jpeg_quality: int


def estimate_noise_sigma(rgb: np.ndarray, mask: np.ndarray | None = None) -> float:
    """Estimasi sigma noise Gaussian lewat MAD residu high-pass Immerkær per kanal RGB."""
    valid = np.ones(rgb.shape[:2], dtype=bool)
    valid[:2, :] = False
    valid[-2:, :] = False
    valid[:, :2] = False
    valid[:, -2:] = False
    if mask is not None:
        valid &= mask == 0

    sigmas: list[float] = []
    for ch in range(3):
        plane = rgb[:, :, ch].astype(np.float32)
        resp = cv2.filter2D(plane, cv2.CV_32F, _IMMERKAER_KERNEL)
        vals = resp[valid]
        if vals.size < 64:
            vals = resp[2:-2, 2:-2].ravel()
        if vals.size == 0:
            continue
        med = float(np.median(vals))
        mad = float(np.median(np.abs(vals - med)))
        sigmas.append(mad / (0.6745 * 6.0))
    if not sigmas:
        return 0.0
    return round(max(0.0, min(50.0, float(np.median(sigmas)))), 2)


def estimate_blur_sigma(rgb: np.ndarray, mask: np.ndarray | None = None) -> float:
    """Estimasi tingkat blur (px) dari varians Laplacian lokal."""
    gray = cv2.cvtColor(rgb, cv2.COLOR_RGB2GRAY).astype(np.float32)
    lap = cv2.Laplacian(gray, cv2.CV_32F, ksize=3)
    vals = lap[mask == 0] if mask is not None and np.any(mask == 0) else lap.ravel()
    if vals.size < 64:
        return 0.0
    var = float(np.var(vals))
    # Gambar tajam bertekstur punya varians Laplacian tinggi (> 250); blur berat < 40.
    if var >= 220.0:
        return 0.0
    sigma = 1.6 * (1.0 - math.sqrt(max(0.0, var) / 220.0))
    return round(max(0.0, min(2.5, sigma)), 2)


def _quality_from_quant_table(qtable: list[int] | tuple[int, ...]) -> int:
    arr = np.asarray(qtable[:64], dtype=np.float32).reshape((8, 8))
    # Abaikan koefisien DC (0,0) jika ingin fokus ke AC, atau pakai median rasio terhadap IJG Q=50.
    ratios = arr[1:] / np.maximum(1.0, _IJG_LUMA_50[1:])
    scale_pct = float(np.median(ratios)) * 100.0
    if scale_pct <= 1.0:
        return 100
    q = 100.0 - scale_pct / 2.0 if scale_pct < 100.0 else 5000.0 / scale_pct
    return round(max(10.0, min(100.0, q)))


def estimate_jpeg_quality(rgb: np.ndarray, encoded_bytes: bytes | None = None) -> int:
    """Estimasi kualitas JPEG (10-100) dari tabel kuantisasi JPEG atau energi batas blok 8x8."""
    if encoded_bytes:
        try:
            with Image.open(io.BytesIO(encoded_bytes)) as img:
                qtables = getattr(img, "quantization", None)
                if isinstance(qtables, dict) and 0 in qtables:
                    return _quality_from_quant_table(qtables[0])
        except OSError:
            pass

    # Fallback tanpa header JPEG: analisis energi diskontinuitas batas blok 8x8 pada luminans.
    gray = cv2.cvtColor(rgb, cv2.COLOR_RGB2GRAY).astype(np.float32)
    h, w = gray.shape
    if h < 24 or w < 24:
        return 95

    dh = np.abs(np.diff(gray, axis=1))
    dv = np.abs(np.diff(gray, axis=0))

    # Batas antar blok berada pada indeks 7, 15, 23, ... (kolom 8k - 1 vs 8k).
    cols = np.arange(dh.shape[1])
    b_h = dh[:, (cols % 8) == 7]
    w_h = dh[:, (cols % 8) != 7]
    rows = np.arange(dv.shape[0])
    b_v = dv[(rows % 8) == 7, :]
    w_v = dv[(rows % 8) != 7, :]

    mean_b = 0.5 * (float(np.mean(b_h)) + float(np.mean(b_v)))
    mean_w = 0.5 * (float(np.mean(w_h)) + float(np.mean(w_v)))
    if mean_w < 1e-3:
        return 95

    ratio = max(0.0, (mean_b - mean_w) / mean_w)
    if ratio <= 0.05:
        return 98
    q = 128.0 - 72.0 * ratio
    return round(max(20.0, min(98.0, q)))


def estimate_texture(
    rgb: np.ndarray,
    mask: np.ndarray | None = None,
    encoded_bytes: bytes | None = None,
) -> TextureProfile:
    """Estimasi profil tekstur lengkap (noise, blur, kualitas JPEG)."""
    return TextureProfile(
        noise_sigma=estimate_noise_sigma(rgb, mask=mask),
        blur_sigma=estimate_blur_sigma(rgb, mask=mask),
        jpeg_quality=estimate_jpeg_quality(rgb, encoded_bytes=encoded_bytes),
    )


def apply_texture(
    patch_rgba: np.ndarray,
    background_rgb: np.ndarray,
    profile: TextureProfile,
    strength: float = 0.8,
    *,
    seed: int = 24,
) -> np.ndarray:
    """Terapkan penyamaan tekstur pada patch RGBA di atas `background_rgb`."""
    s = max(0.0, min(1.0, float(strength)))
    if s <= 0.0:
        return patch_rgba

    out = patch_rgba.copy()
    h, w = out.shape[:2]
    if background_rgb.shape[:2] != (h, w):
        bg = cv2.resize(background_rgb, (w, h), interpolation=cv2.INTER_LINEAR)
    else:
        bg = background_rgb

    # 1. Blur Gaussian ringan pada patch.
    blur_s = profile.blur_sigma * s
    if blur_s >= 0.2:
        k = max(3, math.ceil(blur_s * 3.0) | 1)
        out = cv2.GaussianBlur(out, (k, k), sigmaX=blur_s, sigmaY=blur_s)

    alpha = out[:, :, 3:4].astype(np.float32) / 255.0
    fg_mask = alpha[:, :, 0] > 0.02

    # 2. Noise Gaussian sesuai sigma terestimasi.
    noise_s = profile.noise_sigma * s
    if noise_s >= 0.3 and np.any(fg_mask):
        rng = np.random.default_rng(seed)
        noise = rng.normal(0.0, noise_s, size=(h, w, 3)).astype(np.float32)
        rgb_f = out[:, :, :3].astype(np.float32)
        rgb_f[fg_mask] = np.clip(rgb_f[fg_mask] + noise[fg_mask], 0.0, 255.0)
        out[:, :, :3] = rgb_f.astype(np.uint8)

    # 3. Siklus encode/decode JPEG pada kualitas terestimasi.
    eff_q = round(100.0 - (100.0 - profile.jpeg_quality) * s)
    if eff_q < 97 and np.any(fg_mask):
        comp = (out[:, :, :3].astype(np.float32) * alpha + bg.astype(np.float32) * (1.0 - alpha)).astype(
            np.uint8
        )
        buf = io.BytesIO()
        Image.fromarray(comp, "RGB").save(buf, format="JPEG", quality=max(15, min(98, eff_q)))
        buf.seek(0)
        with Image.open(buf) as dec:
            re_rgb = np.asarray(dec.convert("RGB"), dtype=np.uint8)
        out[:, :, :3] = np.where(fg_mask[:, :, None], re_rgb, out[:, :, :3])

    return out
