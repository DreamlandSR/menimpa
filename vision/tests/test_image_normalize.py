"""Normalisasi gambar unggahan. Semua fixture dibuat sintetis di sini (tanpa berkas berlisensi tak jelas)."""

from __future__ import annotations

import io
import json

import numpy as np
import pytest
from fastapi.testclient import TestClient
from PIL import Image, ImageCms

from menimpa_vision.core.imageio import ImageRejectedError, Limits, normalize
from tests.conftest import TEST_TOKEN

GPS_IFD = 0x8825
ORIENTATION = 0x0112


def _gradient(w: int, h: int) -> Image.Image:
    x = np.linspace(0, 255, w, dtype=np.uint8)
    arr = np.zeros((h, w, 3), dtype=np.uint8)
    arr[..., 0] = x
    arr[..., 1] = 128
    arr[: h // 2, : w // 2, 2] = 255  # penanda pojok kiri atas
    return Image.fromarray(arr, "RGB")


def _jpeg_with_gps(orientation: int = 1, w: int = 40, h: int = 20) -> bytes:
    img = _gradient(w, h)
    exif = Image.Exif()
    exif[ORIENTATION] = orientation
    exif[0x010F] = "KameraUji"
    exif[0x0131] = "PerangkatLunakUji"
    exif.get_ifd(GPS_IFD).update({1: "S", 2: (6.0, 10.0, 30.0), 3: "E", 4: (106.0, 49.0, 0.0)})
    out = io.BytesIO()
    img.save(out, "JPEG", exif=exif, quality=95)
    return out.getvalue()


def _encode(img: Image.Image, fmt: str, **kwargs: object) -> bytes:
    out = io.BytesIO()
    img.save(out, fmt, **kwargs)
    return out.getvalue()


def _decode(png: bytes) -> Image.Image:
    img = Image.open(io.BytesIO(png))
    img.load()
    return img


def test_fixture_benar_benar_berisi_gps() -> None:
    src = Image.open(io.BytesIO(_jpeg_with_gps()))
    assert src.getexif().get_ifd(GPS_IFD)[2] == (6.0, 10.0, 30.0)


def test_membuang_gps_exif_dan_semua_metadata() -> None:
    result = normalize(_jpeg_with_gps())

    out = _decode(result.png)
    assert out.format == "PNG"
    assert len(out.getexif()) == 0
    assert not out.getexif().get_ifd(GPS_IFD)
    assert "exif" not in out.info and "icc_profile" not in out.info
    assert out.info == {}  # tanpa iCCP/tEXt/iTXt/eXIf/pHYs
    assert b"KameraUji" not in result.png and b"eXIf" not in result.png and b"GPS" not in result.png
    assert result.removed_gps and result.removed_exif
    assert (result.width, result.height, result.source_format) == (40, 20, "JPEG")


@pytest.mark.parametrize(
    ("orientation", "size"),
    [(1, (40, 20)), (3, (40, 20)), (6, (20, 40)), (8, (20, 40))],
)
def test_menerapkan_orientasi_exif(orientation: int, size: tuple[int, int]) -> None:
    result = normalize(_jpeg_with_gps(orientation))

    out = np.asarray(_decode(result.png))
    assert (result.width, result.height) == size
    assert result.exif_orientation == orientation
    # Penanda biru (pojok kiri atas pada piksel mentah) berpindah sesuai rotasi.
    corner_blue = {1: out[0, 0, 2], 3: out[-1, -1, 2], 6: out[0, -1, 2], 8: out[-1, 0, 2]}[orientation]
    assert corner_blue > 200


def test_png_dengan_alfa_tetap_rgba_dan_teks_dibuang() -> None:
    from PIL.PngImagePlugin import PngInfo

    img = Image.new("RGBA", (16, 16), (255, 0, 0, 128))
    info = PngInfo()
    info.add_text("Comment", "rahasia-lokasi")
    result = normalize(_encode(img, "PNG", pnginfo=info))

    out = _decode(result.png)
    assert out.mode == "RGBA" and result.has_alpha
    assert out.getpixel((0, 0)) == (255, 0, 0, 128)
    assert b"rahasia-lokasi" not in result.png


def test_mode_lain_dikonversi_ke_rgb() -> None:
    gray16 = Image.fromarray(np.full((8, 8), 65535, dtype=np.uint16))
    palette = Image.new("P", (8, 8), 3)
    cmyk = Image.new("CMYK", (8, 8), (0, 0, 0, 0))

    for img, fmt in [(gray16, "PNG"), (palette, "PNG"), (cmyk, "JPEG")]:
        out = _decode(normalize(_encode(img, fmt)).png)
        assert out.mode == "RGB", img.mode
    assert _decode(normalize(_encode(gray16, "PNG")).png).getpixel((0, 0)) == (255, 255, 255)


def test_profil_warna_dikonversi_ke_srgb_lalu_dibuang() -> None:
    profile = ImageCms.ImageCmsProfile(ImageCms.createProfile("sRGB"))
    data = _encode(_gradient(8, 8), "JPEG", icc_profile=profile.tobytes())

    result = normalize(data)

    assert result.converted_icc
    assert "icc_profile" not in _decode(result.png).info
    assert b"iCCP" not in result.png


def test_profil_warna_rusak_diabaikan() -> None:
    result = normalize(_encode(_gradient(8, 8), "PNG", icc_profile=b"bukan-profil"))

    assert not result.converted_icc
    assert "icc_profile" not in _decode(result.png).info


def test_webp_statis_diterima() -> None:
    result = normalize(_encode(_gradient(10, 6), "WEBP", lossless=True))

    assert (result.width, result.height, result.source_format) == (10, 6, "WEBP")


@pytest.mark.parametrize("fmt", ["WEBP", "PNG"])
def test_gambar_animasi_ditolak(fmt: str) -> None:
    frames = [Image.new("RGB", (8, 8), c) for c in ("red", "blue")]
    data = _encode(frames[0], fmt, save_all=True, append_images=frames[1:], duration=100, loop=0)

    with pytest.raises(ImageRejectedError) as e:
        normalize(data)
    assert e.value.code == "animated_image"


@pytest.mark.parametrize(
    ("size", "limits"),
    [((4097, 10), Limits()), ((4000, 4001), Limits()), ((300, 10), Limits(max_side=256))],
)
def test_dimensi_berlebih_ditolak_dari_header(size: tuple[int, int], limits: Limits) -> None:
    data = _encode(Image.new("L", size), "PNG")

    with pytest.raises(ImageRejectedError) as e:
        normalize(data, limits)
    assert e.value.code == "image_too_large"


def test_batas_tepat_masih_diterima() -> None:
    result = normalize(_encode(Image.new("L", (4096, 8)), "PNG"))
    assert result.width == 4096


def test_batas_tidak_bisa_dilonggarkan_melewati_batas_keras() -> None:
    assert Limits(max_side=100_000, max_pixels=10**12).clamped() == Limits(8192, 40_000_000)


def test_decompression_bomb_ditolak_tanpa_mendekode() -> None:
    # PNG kecil (terkompresi) yang mengklaim 30000 x 30000 piksel.
    data = _encode(Image.new("1", (30000, 30000)), "PNG")
    assert len(data) < 200_000

    with pytest.raises(ImageRejectedError) as e:
        normalize(data)
    assert e.value.code in {"image_too_large", "unsupported_format"}


@pytest.mark.parametrize(
    ("data", "code"),
    [
        (b"", "unsupported_format"),
        (b"bukan gambar sama sekali", "unsupported_format"),
        (b"GIF89a" + b"\0" * 32, "unsupported_format"),
    ],
)
def test_bukan_gambar_ditolak(data: bytes, code: str) -> None:
    with pytest.raises(ImageRejectedError) as e:
        normalize(data)
    assert e.value.code == code


def test_gif_valid_ditolak() -> None:
    with pytest.raises(ImageRejectedError) as e:
        normalize(_encode(Image.new("P", (4, 4)), "GIF"))
    assert e.value.code == "unsupported_format"


def test_jpeg_terpotong_ditolak() -> None:
    data = _encode(_gradient(64, 64), "JPEG")

    with pytest.raises(ImageRejectedError) as e:
        normalize(data[: len(data) // 2])
    assert e.value.code == "corrupt_image"


# --- endpoint -----------------------------------------------------------------------------------


def _post(client: TestClient, data: bytes, params: dict[str, int] | str | None = None):
    form = {} if params is None else {"params": params if isinstance(params, str) else json.dumps(params)}
    return client.post(
        "/v1/image/normalize",
        headers={"X-Vision-Token": TEST_TOKEN},
        files={"image": ("unggahan", data, "application/octet-stream")},
        data=form,
    )


def test_endpoint_mengembalikan_png_dan_metadata(client: TestClient) -> None:
    r = _post(client, _jpeg_with_gps(6))

    assert r.status_code == 200
    assert r.headers["content-type"] == "image/png"
    meta = json.loads(r.headers["x-result"])
    assert meta["width"] == 20 and meta["height"] == 40
    assert meta["removed_gps"] is True and meta["exif_orientation"] == 6
    assert isinstance(meta["duration_ms"], int)
    assert len(_decode(r.content).getexif()) == 0


def test_endpoint_memakai_batas_dari_params(client: TestClient) -> None:
    r = _post(client, _encode(Image.new("L", (300, 10)), "PNG"), {"max_side": 256})

    assert r.status_code == 422
    assert r.json()["error"]["code"] == "image_too_large"


def test_endpoint_menolak_params_tidak_sah(client: TestClient) -> None:
    for params in ["{bukan json", json.dumps({"max_side": 10**9})]:
        r = _post(client, _jpeg_with_gps(), params)
        assert r.status_code == 422
        assert r.json()["error"]["code"] == "invalid_params"


def test_endpoint_menolak_bukan_gambar(client: TestClient) -> None:
    r = _post(client, b"%PDF-1.7 bukan gambar")

    assert r.status_code == 422
    assert r.json() == {
        "error": {
            "code": "unsupported_format",
            "message": "Berkas bukan gambar JPG, PNG, atau WebP yang valid.",
        }
    }


def test_endpoint_wajib_token(client: TestClient) -> None:
    r = client.post("/v1/image/normalize", files={"image": ("x", _jpeg_with_gps(), "image/jpeg")})
    assert r.status_code == 401
