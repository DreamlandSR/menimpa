"""Memastikan pustaka render teks (T-06) terpasang dan berfungsi di Windows & Linux tanpa berkas font."""

from __future__ import annotations

from typing import Any

import numpy as np
import skia
import uharfbuzz as _hb

# uharfbuzz adalah modul terkompilasi tanpa stub tipe; akses lewat Any agar Pyright tidak salah lapor.
hb: Any = _hb


def _stroke_rect(join: skia.Paint.Join) -> np.ndarray:
    pixels = np.zeros((80, 80, 4), np.uint8)
    surface = skia.Surface(pixels, colorType=skia.kRGBA_8888_ColorType, alphaType=skia.kPremul_AlphaType)
    paint = skia.Paint(
        AntiAlias=True,
        Style=skia.Paint.kStroke_Style,
        StrokeWidth=12,
        StrokeJoin=join,
        Color=skia.ColorBLACK,
    )
    surface.getCanvas().drawRect(skia.Rect.MakeLTRB(20, 20, 60, 60), paint)
    surface.flushAndSubmit()
    return pixels[:, :, 3]


def test_skia_stroke_join_bulat_dan_anti_alias() -> None:
    round_alpha = _stroke_rect(skia.Paint.kRound_Join)
    miter_alpha = _stroke_rect(skia.Paint.kMiter_Join)

    # Sisi lurus tertutup stroke penuh (6 px di luar garis).
    assert round_alpha[40, 15] == 255
    # Sudut luar: miter mengisi pojok, join bulat tidak (pusat piksel 7,8 px dari sudut > 6 px).
    assert miter_alpha[14, 14] == 255
    assert round_alpha[14, 14] == 0
    # Anti-alias: ada tingkat alfa antara di lengkungan sudut.
    corner = round_alpha[13:20, 13:20]
    assert ((corner > 0) & (corner < 255)).any()


def test_harfbuzz_membentuk_teks() -> None:
    font = hb.Font(hb.Face(hb.Blob(b"")))
    buf = hb.Buffer()
    buf.add_str("SAAT KAMU ÉNÄK")
    buf.guess_segment_properties()
    hb.shape(font, buf, {"kern": True})

    assert len(buf.glyph_infos) == len("SAAT KAMU ÉNÄK")
    assert buf.direction == "ltr"
    assert buf.script == "Latn"
