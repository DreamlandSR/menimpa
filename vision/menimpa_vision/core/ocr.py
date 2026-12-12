"""OCR: deteksi baris (PP-OCRv5 det, DBNet) + pengenalan teks (PP-OCRv5 rec Latin, CTC).

Dijalankan langsung lewat ONNX Runtime (pendekatan yang diukur di spike T-05), memakai model RapidOCR
dari models.toml. Hasil per baris: poligon 4 titik (tl, tr, br, bl) di koordinat gambar asli, teks, skor;
per kata: poligon diturunkan dari posisi karakter keluaran CTC di sepanjang baris (ARSITEKTUR §4.1).
"""

from __future__ import annotations

import math
import time
from dataclasses import dataclass, field
from itertools import pairwise
from typing import Any

import cv2
import numpy as np
from numpy.typing import NDArray

DET_LIMIT = 960  # sisi terpanjang untuk det (ARSITEKTUR §4.1)
DET_THRESH = 0.3
BOX_THRESH = 0.6
UNCLIP_RATIO = 1.5
MIN_BOX_SIDE = 3
REC_HEIGHT = 48
REC_MIN_WIDTH = 320
REC_BATCH = 16
MAX_LINES = 200
MIN_LINE_SCORE = 0.5  # sama dengan text_score bawaan PaddleOCR/RapidOCR

FloatArray = NDArray[np.float32]
Point = tuple[float, float]


@dataclass(frozen=True)
class Word:
    polygon: list[Point]
    text: str
    score: float


@dataclass(frozen=True)
class Line:
    polygon: list[Point]
    text: str
    score: float
    words: list[Word] = field(default_factory=list)


@dataclass(frozen=True)
class OcrResult:
    lines: list[Line]
    timings: dict[str, int]


# ------------------------------------------------------------------ fungsi murni


def order_quad(pts: FloatArray) -> FloatArray:
    """Urutkan 4 titik menjadi tl, tr, br, bl (searah jarum jam dari kiri atas)."""
    s = pts.sum(axis=1)
    d = np.diff(pts, axis=1).ravel()
    return np.array([pts[np.argmin(s)], pts[np.argmin(d)], pts[np.argmax(s)], pts[np.argmax(d)]], np.float32)


@dataclass(frozen=True)
class DecodedChar:
    char: str
    step: int
    prob: float


@dataclass(frozen=True)
class Decoded:
    text: str
    score: float
    chars: list[DecodedChar]


def ctc_decode(probs: FloatArray, charset: list[str]) -> Decoded:
    """Greedy CTC: ambil kelas terbaik per langkah, buang blank (0) & pengulangan; simpan posisi langkah."""
    best = probs.argmax(axis=1)
    chars: list[DecodedChar] = []
    prev = 0
    for step, idx in enumerate(best.tolist()):
        if idx != prev and idx != 0 and idx < len(charset):
            chars.append(DecodedChar(charset[idx], step, float(probs[step, idx])))
        prev = idx
    text = "".join(c.char for c in chars).strip()
    visible = [c.prob for c in chars if not c.char.isspace()]
    score = float(np.mean(visible)) if visible else 0.0
    return Decoded(text, score, chars)


@dataclass(frozen=True)
class WordSpan:
    text: str
    first_step: int
    last_step: int
    score: float


def char_pitch(chars: list[DecodedChar]) -> float:
    """Jarak khas (median, dalam langkah CTC) antara dua huruf berurutan dalam satu kata."""
    gaps: list[int] = []
    for a, b in pairwise(chars):
        if not a.char.isspace() and not b.char.isspace():
            gaps.append(b.step - a.step)
    return float(np.median(gaps)) if gaps else 0.0


def word_bounds(span: WordSpan, pitch: float) -> tuple[float, float]:
    """Rentang langkah kata. Puncak CTC jatuh kira-kira di tengah huruf, jadi tepi kata = puncak
    huruf pertama/terakhir ± setengah jarak antarhuruf (minimal 1 langkah)."""
    pad = max(1.0, pitch / 2)
    return span.first_step - pad + 0.5, span.last_step + pad + 0.5


def split_words(chars: list[DecodedChar], gap_factor: float = 3.0, min_gap_steps: int = 4) -> list[WordSpan]:
    """Pisah kata pada spasi; juga pada celah langkah yang jauh lebih lebar dari jarak antarhuruf biasa
    (model kadang tidak mengeluarkan spasi pada teks berjarak lebar)."""
    visible = [c for c in chars if not c.char.isspace()]
    if not visible:
        return []
    gaps = [b.step - a.step for a, b in pairwise(visible)]
    typical = float(np.median(gaps)) if gaps else 0.0

    groups: list[list[DecodedChar]] = [[]]
    previous: DecodedChar | None = None
    for c in chars:
        if c.char.isspace():
            if groups[-1]:
                groups.append([])
            previous = None
            continue
        if previous is not None and typical > 0:
            gap = c.step - previous.step
            if gap >= min_gap_steps and gap > gap_factor * typical and groups[-1]:
                groups.append([])
        groups[-1].append(c)
        previous = c

    return [
        WordSpan(
            text="".join(c.char for c in g),
            first_step=g[0].step,
            last_step=g[-1].step,
            score=float(np.mean([c.prob for c in g])),
        )
        for g in groups
        if g
    ]


def is_text(text: str, score: float) -> bool:
    """Buang deteksi palsu: det kadang menandai bentuk besar (lingkaran, logo) yang dibaca rec sebagai satu
    simbol (mis. "©") dengan skor rendah. Baris dipertahankan bila memuat huruf/angka dan skornya cukup."""
    return score >= MIN_LINE_SCORE and any(ch.isalnum() for ch in text)


def sub_quad(quad: FloatArray, start: float, end: float) -> FloatArray:
    """Potongan quad baris (tl, tr, br, bl) dari pecahan panjang `start` sampai `end` (0..1)."""
    start, end = max(0.0, min(1.0, start)), max(0.0, min(1.0, end))
    tl, tr, br, bl = quad
    return np.array(
        [tl + (tr - tl) * start, tl + (tr - tl) * end, bl + (br - bl) * end, bl + (br - bl) * start],
        np.float32,
    )


def to_points(quad: FloatArray, width: int, height: int) -> list[Point]:
    """Poligon untuk JSON: dijepit ke batas gambar, dibulatkan 1 desimal."""
    return [
        (round(float(min(max(x, 0.0), width)), 1), round(float(min(max(y, 0.0), height)), 1)) for x, y in quad
    ]


# ------------------------------------------------------------------ mesin OCR


class OcrEngine:
    def __init__(self, det: Any, rec: Any, charset: list[str]) -> None:
        self.det = det
        self.rec = rec
        self.charset = charset

    @staticmethod
    def charset_from(rec: Any) -> list[str]:
        """Kamus karakter tertanam di metadata ONNX rec; indeks 0 = blank CTC, spasi = kelas terakhir."""
        chars = rec.get_modelmeta().custom_metadata_map["character"].splitlines()
        charset = ["", *chars]
        classes = rec.get_outputs()[0].shape[-1]
        if isinstance(classes, int) and len(charset) < classes:
            charset.append(" ")
        return charset

    def detect_boxes(self, rgb: NDArray[np.uint8]) -> list[FloatArray]:
        h, w = rgb.shape[:2]
        scale = min(1.0, DET_LIMIT / max(h, w))
        nh = max(32, round(h * scale / 32) * 32)
        nw = max(32, round(w * scale / 32) * 32)
        resized = cv2.resize(rgb, (nw, nh), interpolation=cv2.INTER_AREA if scale < 1 else cv2.INTER_LINEAR)
        x = ((resized.astype(np.float32) / 255.0 - 0.5) / 0.5).transpose(2, 0, 1)[None]
        pred = np.asarray(self.det.run(None, {self.det.get_inputs()[0].name: x})[0])[0, 0]
        bitmap = (pred > DET_THRESH).astype(np.uint8)
        contours, _ = cv2.findContours(bitmap, cv2.RETR_LIST, cv2.CHAIN_APPROX_SIMPLE)

        boxes: list[FloatArray] = []
        for cnt in contours:
            rect = cv2.minAreaRect(cnt)
            if min(rect[1]) < MIN_BOX_SIDE:
                continue
            x0, y0, bw, bh = cv2.boundingRect(cnt)
            local = np.zeros((bh, bw), np.uint8)
            cv2.drawContours(local, [cnt - [x0, y0]], -1, 1, -1)
            if float(pred[y0 : y0 + bh, x0 : x0 + bw][local > 0].mean()) < BOX_THRESH:
                continue
            (cx, cy), (rw, rh), angle = rect
            grow = rw * rh * UNCLIP_RATIO / (2 * (rw + rh))  # unclip ala DBNet
            pts = cv2.boxPoints(((cx, cy), (rw + 2 * grow, rh + 2 * grow), angle)).astype(np.float32)
            pts[:, 0] *= w / nw
            pts[:, 1] *= h / nh
            boxes.append(order_quad(pts))
        # Urutan baca: atas ke bawah, lalu kiri ke kanan.
        boxes.sort(
            key=lambda b: (
                round(float(b[:, 1].min()) / max(8.0, float(b[3, 1] - b[0, 1]) / 2)),
                float(b[0, 0]),
            )
        )
        return boxes[:MAX_LINES]

    def _crop(self, rgb: NDArray[np.uint8], quad: FloatArray) -> NDArray[np.uint8]:
        tl, tr, br, bl = quad
        cw = max(1, round(float(max(np.linalg.norm(tr - tl), np.linalg.norm(br - bl)))))
        ch = max(1, round(float(max(np.linalg.norm(bl - tl), np.linalg.norm(br - tr)))))
        dst = np.array([[0, 0], [cw, 0], [cw, ch], [0, ch]], np.float32)
        warp = cv2.getPerspectiveTransform(quad, dst)
        crop = cv2.warpPerspective(rgb, warp, (cw, ch), borderMode=cv2.BORDER_REPLICATE)
        # Teks vertikal (tinggi jauh > lebar): putar agar rec membaca searah baris.
        out = np.asarray(crop, dtype=np.uint8)
        return np.rot90(out) if ch > cw * 1.5 else out

    def recognize(self, rgb: NDArray[np.uint8], quads: list[FloatArray]) -> list[tuple[Decoded, float]]:
        """Teks per quad + rasio (lebar crop setelah resize / lebar masukan per langkah CTC)."""
        crops = [self._crop(rgb, q) for q in quads]
        results: list[tuple[Decoded, float] | None] = [None] * len(crops)
        order = sorted(range(len(crops)), key=lambda i: crops[i].shape[1] / crops[i].shape[0])
        name = self.rec.get_inputs()[0].name
        for start in range(0, len(order), REC_BATCH):
            chunk = order[start : start + REC_BATCH]
            ratio = max(crops[i].shape[1] / crops[i].shape[0] for i in chunk)
            width = max(REC_MIN_WIDTH, math.ceil(REC_HEIGHT * ratio))
            batch = np.zeros((len(chunk), 3, REC_HEIGHT, width), np.float32)
            widths: list[int] = []
            for row, i in enumerate(chunk):
                crop = crops[i]
                cw = min(width, max(1, math.ceil(REC_HEIGHT * crop.shape[1] / crop.shape[0])))
                widths.append(cw)
                resized = cv2.resize(crop, (cw, REC_HEIGHT)).astype(np.float32)
                batch[row, :, :, :cw] = ((resized / 255.0 - 0.5) / 0.5).transpose(2, 0, 1)
            probs = np.asarray(self.rec.run(None, {name: batch})[0])
            steps = probs.shape[1]
            for row, i in enumerate(chunk):
                decoded = ctc_decode(probs[row], self.charset)
                # Pecahan panjang baris per langkah CTC = (lebar masukan / langkah) / lebar crop.
                results[i] = (decoded, (width / steps) / widths[row])
        return [r for r in results if r is not None]

    def run(self, rgb: NDArray[np.uint8]) -> OcrResult:
        h, w = rgb.shape[:2]
        t0 = time.perf_counter()
        quads = self.detect_boxes(rgb)
        t1 = time.perf_counter()
        recognized = self.recognize(rgb, quads) if quads else []
        t2 = time.perf_counter()

        lines: list[Line] = []
        for quad, (decoded, step_fraction) in zip(quads, recognized, strict=True):
            if not is_text(decoded.text, decoded.score):
                continue
            pitch = char_pitch(decoded.chars)
            words: list[Word] = []
            for span in split_words(decoded.chars):
                start, end = word_bounds(span, pitch)
                quad_w = sub_quad(quad, start * step_fraction, end * step_fraction)
                words.append(Word(to_points(quad_w, w, h), span.text, round(span.score, 3)))
            lines.append(Line(to_points(quad, w, h), decoded.text, round(decoded.score, 3), words))

        return OcrResult(lines, {"det_ms": round((t1 - t0) * 1000), "rec_ms": round((t2 - t1) * 1000)})
