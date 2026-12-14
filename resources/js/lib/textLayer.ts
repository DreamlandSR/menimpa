import { DOCUMENT_LIMITS, type Quad, type TextLayer } from '@/types/document';

/** Kotak berotasi dari quad lapisan teks: titik kiri-atas, lebar/tinggi rata-rata sisi, rotasi (derajat, searah jarum jam). */
export interface LayerFrame {
    x: number;
    y: number;
    width: number;
    height: number;
    rotation: number;
}

function dist(a: readonly number[], b: readonly number[]): number {
    return Math.hypot((b[0] ?? 0) - (a[0] ?? 0), (b[1] ?? 0) - (a[1] ?? 0));
}

/**
 * Quad [kiri-atas, kanan-atas, kanan-bawah, kiri-bawah] → kotak berotasi untuk pratinjau Konva (rotasi di titik
 * kiri-atas, sama dengan Konva). Perspektif diabaikan di sini: warp akurat dirender server (T-23).
 */
export function layerFrame(quad: Quad): LayerFrame {
    const [tl, tr, br, bl] = quad;
    const angle = Math.atan2(tr[1] - tl[1] + (br[1] - bl[1]), tr[0] - tl[0] + (br[0] - bl[0]));
    return {
        x: tl[0],
        y: tl[1],
        width: (dist(tl, tr) + dist(bl, br)) / 2,
        height: (dist(tl, bl) + dist(tr, br)) / 2,
        rotation: (angle * 180) / Math.PI,
    };
}

function clampCoord(v: number, maxCoord: number): number {
    return Math.round(Math.max(0, Math.min(maxCoord, v)) * 10) / 10;
}

/** Konversi kotak berotasi (x, y, width, height, rotation) kembali ke 4 titik sudut Quad [tl, tr, br, bl]. */
export function frameToQuad(frame: LayerFrame, maxCoord: number = DOCUMENT_LIMITS.maxCoordinate): Quad {
    const rad = (frame.rotation * Math.PI) / 180;
    const c = Math.cos(rad);
    const s = Math.sin(rad);
    const w = Math.max(1, frame.width);
    const h = Math.max(1, frame.height);
    const x = frame.x;
    const y = frame.y;
    return [
        [clampCoord(x, maxCoord), clampCoord(y, maxCoord)],
        [clampCoord(x + w * c, maxCoord), clampCoord(y + w * s, maxCoord)],
        [clampCoord(x + w * c - h * s, maxCoord), clampCoord(y + w * s + h * c, maxCoord)],
        [clampCoord(x - h * s, maxCoord), clampCoord(y + h * c, maxCoord)],
    ];
}

/**
 * Outline & bayangan lapisan → atribut Konva. `stroke.width` dokumen = tebal outline yang terlihat di luar isi
 * huruf, sedangkan garis Konva berpusat pada tepi huruf (separuh tertutup isi karena fillAfterStroke): ×2.
 */
export function effectConfig(layer: Pick<TextLayer, 'stroke' | 'shadow'>): Record<string, unknown> {
    return {
        stroke: layer.stroke?.color,
        strokeWidth: layer.stroke ? layer.stroke.width * 2 : 0,
        fillAfterStrokeEnabled: true,
        shadowEnabled: layer.shadow !== null,
        shadowColor: layer.shadow?.color,
        shadowOffset: layer.shadow ? { x: layer.shadow.dx, y: layer.shadow.dy } : undefined,
        shadowBlur: layer.shadow?.blur ?? 0,
        shadowOpacity: layer.shadow ? 1 : 0,
    };
}
