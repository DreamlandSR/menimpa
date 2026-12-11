"""Normalisasi gambar unggahan: dekode aman, orientasi EXIF, sRGB, buang semua metadata.

Fungsi murni: bytes masuk, PNG bersih keluar. Tidak menulis ke disk dan tidak mencatat isi gambar.
"""

from __future__ import annotations

import io
import time
import warnings
from dataclasses import dataclass

import numpy as np
from PIL import Image, ImageCms, ImageOps, UnidentifiedImageError

ALLOWED_FORMATS = frozenset({"JPEG", "PNG", "WEBP"})

# Batas keras di layanan; batas yang lebih ketat dikirim Laravel per permintaan (config/menimpa.php).
HARD_MAX_SIDE = 8192
HARD_MAX_PIXELS = 40_000_000

_SRGB = ImageCms.createProfile("sRGB")


class ImageRejectedError(Exception):
    """Gambar ditolak; `code` dipakai Laravel untuk memilih pesan bagi pengguna."""

    def __init__(self, code: str, message: str) -> None:
        super().__init__(message)
        self.code = code
        self.message = message


@dataclass(frozen=True)
class Limits:
    max_side: int = 4096
    max_pixels: int = 16_000_000

    def clamped(self) -> Limits:
        return Limits(min(self.max_side, HARD_MAX_SIDE), min(self.max_pixels, HARD_MAX_PIXELS))


@dataclass(frozen=True)
class NormalizedImage:
    png: bytes
    width: int
    height: int
    source_format: str
    has_alpha: bool
    exif_orientation: int | None
    removed_exif: bool
    removed_gps: bool
    converted_icc: bool
    duration_ms: int


def _open(data: bytes) -> Image.Image:
    try:
        with warnings.catch_warnings():
            warnings.simplefilter("error", Image.DecompressionBombWarning)
            return Image.open(io.BytesIO(data))
    except (UnidentifiedImageError, Image.DecompressionBombWarning, Image.DecompressionBombError) as e:
        raise ImageRejectedError(
            "unsupported_format", "Berkas bukan gambar JPG, PNG, atau WebP yang valid."
        ) from e
    except OSError as e:
        raise ImageRejectedError("corrupt_image", "Gambar rusak atau tidak lengkap.") from e


def _check_header(img: Image.Image, limits: Limits) -> None:
    if img.format not in ALLOWED_FORMATS:
        raise ImageRejectedError("unsupported_format", "Hanya gambar JPG, PNG, atau WebP yang didukung.")
    width, height = img.size
    if width < 1 or height < 1:
        raise ImageRejectedError("corrupt_image", "Ukuran gambar tidak valid.")
    # Diperiksa dari header SEBELUM piksel didekode (cegah decompression bomb).
    if max(width, height) > limits.max_side or width * height > limits.max_pixels:
        raise ImageRejectedError(
            "image_too_large",
            f"Gambar {width} x {height} px terlalu besar. Maksimal sisi {limits.max_side} px "
            f"dan {limits.max_pixels // 1_000_000} MP.",
        )
    if getattr(img, "is_animated", False) or getattr(img, "n_frames", 1) > 1:
        raise ImageRejectedError("animated_image", "Gambar animasi (WebP/PNG bergerak) tidak didukung.")


def _to_srgb(img: Image.Image) -> tuple[Image.Image, bool]:
    icc = img.info.get("icc_profile")
    if not icc or img.mode not in {"RGB", "RGBA", "CMYK"}:
        return img, False
    try:
        source = ImageCms.ImageCmsProfile(io.BytesIO(icc))
        out_mode = "RGBA" if img.mode == "RGBA" else "RGB"
        converted = ImageCms.profileToProfile(img, source, _SRGB, outputMode=out_mode)
    except (ImageCms.PyCMSError, OSError, ValueError):
        return img, False  # profil rusak: abaikan profil, piksel apa adanya
    return (converted or img), converted is not None


def _flatten_mode(img: Image.Image) -> Image.Image:
    has_alpha = img.mode in {"RGBA", "LA", "PA"} or (img.mode == "P" and "transparency" in img.info)
    if img.mode in {"I;16", "I;16B", "I;16L", "I"}:
        # Abu-abu 16-bit (PNG): skalakan ke 8-bit, bukan dipotong.
        arr = np.asarray(img, dtype=np.uint32) >> 8
        img = Image.fromarray(np.clip(arr, 0, 255).astype(np.uint8), mode="L")
    return img.convert("RGBA" if has_alpha else "RGB")


def normalize(data: bytes, limits: Limits | None = None) -> NormalizedImage:
    start = time.perf_counter()
    limits = (limits or Limits()).clamped()

    img = _open(data)
    _check_header(img, limits)
    source_format = str(img.format)

    exif = img.getexif()
    orientation = exif.get(0x0112)
    removed_gps = bool(exif.get_ifd(0x8825)) or 0x8825 in exif
    removed_exif = len(exif) > 0 or "exif" in img.info

    try:
        img.load()
        img = ImageOps.exif_transpose(img)
    except (OSError, SyntaxError, ValueError) as e:
        raise ImageRejectedError("corrupt_image", "Gambar rusak atau tidak lengkap.") from e

    img, converted_icc = _to_srgb(img)
    img = _flatten_mode(img)

    # Bangun ulang dari piksel mentah: Pillow otomatis membawa img.info (icc_profile, exif, teks) saat
    # menyimpan, jadi gambar baru tanpa info adalah satu-satunya cara pasti membuang semua metadata.
    clean = Image.frombytes(img.mode, img.size, img.tobytes())
    out = io.BytesIO()
    clean.save(out, format="PNG", compress_level=3)

    return NormalizedImage(
        png=out.getvalue(),
        width=img.width,
        height=img.height,
        source_format=source_format,
        has_alpha=clean.mode == "RGBA",
        exif_orientation=int(orientation) if isinstance(orientation, int) else None,
        removed_exif=removed_exif,
        removed_gps=removed_gps,
        converted_icc=converted_icc,
        duration_ms=round((time.perf_counter() - start) * 1000),
    )
