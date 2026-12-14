"""Test sintetis estimasi & penyamaan tekstur (T-24)."""

from __future__ import annotations

import io

import cv2
import numpy as np
import pytest
from PIL import Image

from menimpa_vision.core.texture import (
    TextureProfile,
    apply_texture,
    estimate_blur_sigma,
    estimate_jpeg_quality,
    estimate_noise_sigma,
    estimate_texture,
)


def _textured_base(w: int = 320, h: int = 240) -> np.ndarray:
    yy, xx = np.mgrid[0:h, 0:w].astype(np.float32)
    base = np.stack(
        [
            80 + 90 * (xx / w) + 20 * np.sin(xx / 12.0),
            110 + 70 * (yy / h) + 15 * np.cos(yy / 10.0),
            150 - 60 * (xx / w) + 15 * np.sin((xx + yy) / 15.0),
        ],
        axis=-1,
    )
    arr = np.clip(base, 0, 255).astype(np.uint8)
    cv2.putText(arr, "HALO DUNIA 123", (24, h // 2), cv2.FONT_HERSHEY_SIMPLEX, 0.9, (255, 255, 255), 2)
    return arr


@pytest.mark.parametrize("sigma", [4.0, 8.0, 15.0])
def test_estimasi_sigma_noise_dalam_batas_20_persen(sigma: float) -> None:
    rng = np.random.default_rng(100 + int(sigma))
    base = _textured_base().astype(np.float32)
    noisy = np.clip(base + rng.normal(0.0, sigma, base.shape), 0.0, 255.0).astype(np.uint8)
    est = estimate_noise_sigma(noisy)
    assert abs(est - sigma) <= sigma * 0.20, f"estimasi {est} meleset >20% dari {sigma}"


@pytest.mark.parametrize("quality", [40, 65, 85])
def test_estimasi_kualitas_jpeg_dari_header_dalam_batas_10(quality: int) -> None:
    base = _textured_base()
    buf = io.BytesIO()
    Image.fromarray(base, "RGB").save(buf, format="JPEG", quality=quality)
    jpeg_bytes = buf.getvalue()
    with Image.open(io.BytesIO(jpeg_bytes)) as img:
        rgb = np.asarray(img.convert("RGB"))
    est = estimate_jpeg_quality(rgb, encoded_bytes=jpeg_bytes)
    assert abs(est - quality) <= 10, f"estimasi JPEG {est} meleset >10 dari {quality}"


@pytest.mark.parametrize("quality", [35, 55, 75])
def test_estimasi_kualitas_jpeg_tanpa_header_dari_energi_blok(quality: int) -> None:
    base = _textured_base()
    buf = io.BytesIO()
    Image.fromarray(base, "RGB").save(buf, format="JPEG", quality=quality)
    buf.seek(0)
    with Image.open(buf) as img:
        rgb = np.asarray(img.convert("RGB"))
    est = estimate_jpeg_quality(rgb, encoded_bytes=None)
    assert abs(est - quality) <= 10, f"estimasi blok JPEG {est} meleset >10 dari {quality}"


def test_estimasi_blur_meningkat_saat_gambar_diblur() -> None:
    sharp = _textured_base()
    blurred = cv2.GaussianBlur(sharp, (7, 7), sigmaX=1.8)
    assert estimate_blur_sigma(blurred) > estimate_blur_sigma(sharp)


def test_apply_texture_mengubah_patch_sesuai_kekuatan() -> None:
    bg = _textured_base(120, 60)
    patch = np.zeros((60, 120, 4), dtype=np.uint8)
    patch[15:45, 20:100] = (255, 255, 255, 255)
    profile = TextureProfile(noise_sigma=10.0, blur_sigma=1.0, jpeg_quality=60)

    off = apply_texture(patch, bg, profile, strength=0.0)
    assert np.array_equal(off, patch)

    full = apply_texture(patch, bg, profile, strength=1.0)
    diff = np.abs(full[15:45, 20:100, :3].astype(np.int16) - 255)
    assert np.mean(diff) > 2.0
    assert estimate_texture(bg).jpeg_quality >= 20
