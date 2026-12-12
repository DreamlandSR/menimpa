/**
 * Lapisan masker teks (T-15): masker dari server = PNG grayscale (255 = dihapus). Di editor ditampilkan
 * semi-transparan dengan warna pilihan pengguna, dan gaya "arsir" (garis miring + tepi tegas) agar bentuknya
 * tetap terbaca tanpa bergantung pada warna.
 */

export type MaskColor = 'red' | 'blue' | 'green' | 'magenta' | 'yellow';
export type MaskStyle = 'fill' | 'hatch';

export const MASK_COLORS: Record<MaskColor, readonly [number, number, number]> = {
    red: [220, 38, 38],
    blue: [37, 99, 235],
    green: [22, 163, 74],
    magenta: [192, 38, 211],
    yellow: [250, 204, 21],
};

export const MASK_STYLES: readonly MaskStyle[] = ['fill', 'hatch'];

export const MAX_DILATE = 32;

/** Alfa isi masker (semi-transparan: latar tetap terlihat). */
export const FILL_ALPHA = 128;
/** Jarak garis arsir (px gambar) dan tebalnya. */
export const HATCH_PERIOD = 8;
export const HATCH_WIDTH = 3;

export interface MaskRegionSummary {
    id: number;
    low_confidence: boolean;
    parts: string[];
    background: string | null;
}

export interface MaskResult {
    asset_id: string;
    url: string;
    width: number;
    height: number;
    dilate: number;
    regions: MaskRegionSummary[];
}

export function clampDilate(value: number): number {
    if (!Number.isFinite(value)) return 0;
    return Math.min(MAX_DILATE, Math.max(0, Math.round(value)));
}

export function isMaskColor(value: unknown): value is MaskColor {
    return typeof value === 'string' && value in MASK_COLORS;
}

export function isMaskStyle(value: unknown): value is MaskStyle {
    return typeof value === 'string' && (MASK_STYLES as readonly string[]).includes(value);
}

/**
 * Warnai masker. `source` = RGBA hasil menggambar PNG masker ke kanvas (kanal R dipakai sebagai nilai masker).
 * Gaya `fill`: seluruh masker semi-transparan. Gaya `hatch`: garis miring semi-transparan + tepi buram penuh.
 */
export function tintMask(
    source: Uint8ClampedArray,
    width: number,
    height: number,
    color: MaskColor,
    style: MaskStyle,
): Uint8ClampedArray<ArrayBuffer> {
    const [r, g, b] = MASK_COLORS[color];
    const total = width * height;
    const on = new Uint8Array(total);
    for (let i = 0; i < total; i++) on[i] = (source[i * 4] ?? 0) >= 128 ? 1 : 0;

    const out = new Uint8ClampedArray(total * 4);
    for (let y = 0, i = 0; y < height; y++) {
        for (let x = 0; x < width; x++, i++) {
            if (on[i] === 0) continue;
            let alpha = FILL_ALPHA;
            if (style === 'hatch') {
                const edge =
                    x === 0 ||
                    y === 0 ||
                    x === width - 1 ||
                    y === height - 1 ||
                    on[i - 1] === 0 ||
                    on[i + 1] === 0 ||
                    on[i - width] === 0 ||
                    on[i + width] === 0;
                alpha = edge ? 255 : (x + y) % HATCH_PERIOD < HATCH_WIDTH ? 200 : 40;
            }
            const o = i * 4;
            out[o] = r;
            out[o + 1] = g;
            out[o + 2] = b;
            out[o + 3] = alpha;
        }
    }
    return out;
}

/** Muat PNG masker lalu warnai ke kanvas baru; null bila browser tidak mendukung kanvas 2D atau gagal memuat. */
export async function renderMask(url: string, color: MaskColor, style: MaskStyle): Promise<HTMLCanvasElement | null> {
    const image = new Image();
    image.decoding = 'async';
    image.src = url;
    try {
        await image.decode();
    } catch {
        return null;
    }
    const canvas = document.createElement('canvas');
    canvas.width = image.naturalWidth;
    canvas.height = image.naturalHeight;
    const ctx = canvas.getContext('2d', { willReadFrequently: true });
    if (!ctx || canvas.width === 0 || canvas.height === 0) return null;
    ctx.drawImage(image, 0, 0);
    const source = ctx.getImageData(0, 0, canvas.width, canvas.height);
    const tinted = tintMask(source.data, canvas.width, canvas.height, color, style);
    ctx.putImageData(new ImageData(tinted, canvas.width, canvas.height), 0, 0);
    return canvas;
}
