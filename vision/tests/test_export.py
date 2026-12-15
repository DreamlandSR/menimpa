"""Test ekspor PNG/JPG, metadata ARSITEKTUR §4.4, dan label tercetak (T-25, KPI K7)."""

from __future__ import annotations

import getpass
import io
import json
import os
import shutil
import struct
import subprocess
import tempfile
import xml.etree.ElementTree as ET
from pathlib import Path

import numpy as np
import piexif
import pytest
from fastapi.testclient import TestClient
from PIL import Image
from pydantic import SecretStr

from menimpa_vision.config import Settings
from menimpa_vision.main import create_app

FONTS_DIR = Path(__file__).resolve().parents[2] / "fonts"


def _client(tmp_path: Path) -> TestClient:
    settings = Settings(
        token=SecretStr("test-token"),
        models_dir=tmp_path / "models",
        fonts_dir=FONTS_DIR,
    )
    return TestClient(create_app(settings))


def _png_bytes(width: int = 320, height: int = 240, color: tuple[int, int, int] = (240, 240, 240)) -> bytes:
    buf = io.BytesIO()
    Image.new("RGB", (width, height), color).save(buf, format="PNG")
    return buf.getvalue()


def _extract_jpeg_xmp(raw: bytes) -> str | None:
    """Baca segmen APP1 XMP dari bytes JPEG secara independen."""
    if not raw.startswith(b"\xff\xd8"):
        return None
    pos = 2
    header = b"http://ns.adobe.com/xap/1.0/\x00"
    while pos + 4 <= len(raw):
        if raw[pos] != 0xFF:
            break
        marker = raw[pos + 1]
        if marker == 0xDA:  # SOS
            break
        if marker in (0xD8, 0xD9) or 0xD0 <= marker <= 0xD7:
            pos += 2
            continue
        length = struct.unpack(">H", raw[pos + 2 : pos + 4])[0]
        segment = raw[pos + 4 : pos + 2 + length]
        if marker == 0xE1 and segment.startswith(header):
            return segment[len(header) :].decode("utf-8")
        pos += 2 + length
    return None


def _assert_xmp_valid(xmp_str: str, *, expected_label_visible: str, app_version: str = "0.1.0") -> None:
    # Hapus wrapper xpacket jika ada lalu parse XML secara ketat.
    start = xmp_str.find("<x:xmpmeta")
    end = xmp_str.rfind("</x:xmpmeta>")
    assert start != -1 and end != -1, "XMP root tidak ditemukan"
    root = ET.fromstring(xmp_str[start : end + len("</x:xmpmeta>")])  # noqa: S314

    ns = {
        "rdf": "http://www.w3.org/1999/02/22-rdf-syntax-ns#",
        "xmp": "http://ns.adobe.com/xap/1.0/",
        "dc": "http://purl.org/dc/elements/1.1/",
        "xmpMM": "http://ns.adobe.com/xap/1.0/mm/",
        "stEvt": "http://ns.adobe.com/xap/1.0/sType/ResourceEvent#",
        "Iptc4xmpExt": "http://iptc.org/std/Iptc4xmpExt/2008-02-29/",
        "menimpa": "https://menimpa.local/ns/1.0/",
    }
    desc = root.find(".//rdf:Description", ns)
    assert desc is not None
    assert desc.attrib[f"{{{ns['xmp']}}}CreatorTool"] == f"Menimpa {app_version}"
    assert desc.attrib[f"{{{ns['xmp']}}}ModifyDate"].endswith("Z")
    assert (
        desc.attrib[f"{{{ns['Iptc4xmpExt']}}}DigitalSourceType"]
        == "http://cv.iptc.org/newscodes/digitalsourcetype/compositeWithTrainedAlgorithmicMedia"
    )
    assert desc.attrib[f"{{{ns['menimpa']}}}labelVisible"] == expected_label_visible
    assert desc.attrib[f"{{{ns['menimpa']}}}schemaVersion"] == "1"

    dc_li = desc.find(".//dc:description//rdf:li", ns)
    assert dc_li is not None and dc_li.text == "Diedit dengan Menimpa (editor meme). Bukan foto/berita asli."

    action = desc.find(".//xmpMM:History//stEvt:action", ns)
    agent = desc.find(".//xmpMM:History//stEvt:softwareAgent", ns)
    assert action is not None and action.text == "edited"
    assert agent is not None and agent.text == f"Menimpa {app_version}"


def _assert_no_private_info(raw_text: str) -> None:
    user = getpass.getuser()
    if len(user) >= 3:
        assert user.lower() not in raw_text.lower()
    for forbidden in ("C:\\", "C:/", "/home/", "/Users/", "GPSLatitude", "GPSLongitude"):
        assert forbidden.lower() not in raw_text.lower()


def test_export_png_metadata_and_burned_label(tmp_path: Path) -> None:
    client = _client(tmp_path)
    orig = _png_bytes(400, 300, (245, 245, 245))
    params = {
        "format": "png",
        "scale": 1.0,
        "app_version": "0.1.0",
        "label": {
            "enabled": True,
            "x": 0.98,
            "y": 0.98,
            "anchor": "br",
            "size": 0.04,
            "opacity": 0.8,
            "text_key": "editan_parodi",
        },
    }
    resp = client.post(
        "/v1/export",
        headers={"X-Vision-Token": "test-token"},
        data={"params": json.dumps(params)},
        files={"original": ("original.png", orig, "image/png")},
    )
    assert resp.status_code == 200
    assert resp.headers["content-type"] == "image/png"
    meta = json.loads(resp.headers["x-result"])
    assert meta["width"] == 400
    assert meta["height"] == 300
    assert meta["label_visible"] is True

    # Verifikasi label tercetak di piksel pojok kanan bawah.
    out_img = Image.open(io.BytesIO(resp.content))
    arr = np.asarray(out_img.convert("RGB"))
    br_patch = arr[260:298, 280:395]
    assert np.min(br_patch) < 200, "Label seharusnya tercetak gelap di pojok kanan bawah"

    # Baca ulang metadata dengan Pillow (pembaca independen).
    assert out_img.info.get("Software") == "Menimpa 0.1.0"
    assert out_img.info.get("Comment") == "Diedit dengan Menimpa (editor meme). Bukan foto/berita asli."
    xmp = out_img.info.get("XML:com.adobe.xmp")
    assert isinstance(xmp, str)
    _assert_xmp_valid(xmp, expected_label_visible="true")
    _assert_no_private_info(xmp)

    # Jika exiftool tersedia (mis. di CI), verifikasi juga lewat exiftool.
    exiftool = shutil.which("exiftool")
    if exiftool:
        with tempfile.NamedTemporaryFile(suffix=".png", delete=False) as tf:
            tf.write(resp.content)
            tmp_file = tf.name
        try:
            proc = subprocess.run([exiftool, "-json", tmp_file], capture_output=True, text=True, check=True)  # noqa: S603
            info = json.loads(proc.stdout)[0]
            assert info.get("CreatorTool") == "Menimpa 0.1.0"
            assert "compositeWithTrainedAlgorithmicMedia" in str(info.get("DigitalSourceType", ""))
            assert info.get("LabelVisible") in (True, "true")
            assert "GPSLatitude" not in info
        finally:
            os.unlink(tmp_file)


def test_export_jpg_metadata_scale_and_label_disabled(tmp_path: Path) -> None:
    client = _client(tmp_path)
    orig = _png_bytes(400, 300, (120, 180, 220))
    params = {
        "format": "jpg",
        "quality": 85,
        "scale": 0.5,
        "app_version": "0.1.0",
        "label": {"enabled": False},
    }
    resp = client.post(
        "/v1/export",
        headers={"X-Vision-Token": "test-token"},
        data={"params": json.dumps(params)},
        files={"original": ("original.png", orig, "image/png")},
    )
    assert resp.status_code == 200
    assert resp.headers["content-type"] == "image/jpeg"
    meta = json.loads(resp.headers["x-result"])
    assert meta["width"] == 200
    assert meta["height"] == 150
    assert meta["label_visible"] is False

    out_img = Image.open(io.BytesIO(resp.content))
    assert out_img.size == (200, 150)

    # Baca EXIF dengan piexif (pembaca independen).
    exif = piexif.load(resp.content)
    assert exif["0th"][piexif.ImageIFD.Software] == b"Menimpa 0.1.0"
    assert (
        exif["0th"][piexif.ImageIFD.ImageDescription]
        == b"Diedit dengan Menimpa (editor meme). Bukan foto/berita asli."
    )
    assert exif["GPS"] == {}

    # Baca XMP dari segmen APP1.
    xmp = _extract_jpeg_xmp(resp.content)
    assert xmp is not None
    _assert_xmp_valid(xmp, expected_label_visible="false")
    _assert_no_private_info(xmp)


@pytest.mark.skipif(not (FONTS_DIR / "manifest.json").is_file(), reason="Pustaka font tidak tersedia")
def test_export_renders_patches_restore_and_text_layers(tmp_path: Path) -> None:
    client = _client(tmp_path)
    orig = _png_bytes(320, 200, (230, 230, 230))

    # Patch merah 60x40 pada (20, 20)
    patch_buf = io.BytesIO()
    Image.new("RGBA", (60, 40), (220, 30, 30, 255)).save(patch_buf, format="PNG")
    # Masker restore 30x40 pada (20, 20) -> memulihkan separuh kiri patch merah kembali ke warna asli
    restore_buf = io.BytesIO()
    Image.new("L", (30, 40), 255).save(restore_buf, format="PNG")

    params = {
        "format": "png",
        "patches": [
            {"x": 20, "y": 20, "source": "cv"},
            {"x": 20, "y": 20, "source": "restore"},
        ],
        "text_layers": [
            {
                "text": "HALO",
                "quad": [[40, 100], [280, 100], [280, 160], [40, 160]],
                "font_id": "anton-regular",
                "fill": "#111111",
                "align": "center",
                "texture": {"enabled": False, "strength": 0.0},
            }
        ],
        "label": {"enabled": True, "text_key": "parodi"},
    }
    resp = client.post(
        "/v1/export",
        headers={"X-Vision-Token": "test-token"},
        data={"params": json.dumps(params)},
        files=[
            ("original", ("original.png", orig, "image/png")),
            ("patches", ("patches0.png", patch_buf.getvalue(), "image/png")),
            ("patches", ("patches1.png", restore_buf.getvalue(), "image/png")),
        ],
    )
    assert resp.status_code == 200
    arr = np.asarray(Image.open(io.BytesIO(resp.content)).convert("RGB"))
    # (30, 35) dipulihkan -> mendekati abu-abu asli (230, 230, 230)
    assert arr[35, 30, 0] > 200 and arr[35, 30, 1] > 200
    # (65, 35) tetap merah dari patch
    assert arr[35, 65, 0] > 200 and arr[35, 65, 1] < 60
    # Teks "HALO" ter-render di area y=100..160
    assert np.min(arr[100:160, 40:280]) < 50
