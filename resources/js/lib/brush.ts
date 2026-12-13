/**
 * Kuas masker (T-17): Tambah / Kurangi menyunting masker hapus dokumen (`document.mask`, PNG seukuran gambar,
 * putih = dihapus), Pulihkan menambah lapisan `restore` (masker potongan; kanvas menampilkan gambar asli di sana).
 * Satu sapuan = satu revisi (satu langkah undo). Koordinat selalu piksel gambar.
 */
import type { EditorDocument } from '@/types/document';

export const BRUSH_TOOLS = ['add', 'subtract', 'restore'] as const;
export type BrushTool = (typeof BRUSH_TOOLS)[number];

export const MIN_BRUSH = 1;
export const MAX_BRUSH = 300;
export const DEFAULT_BRUSH = 24;

export type Point = [number, number];
export interface Bounds {
    x: number;
    y: number;
    width: number;
    height: number;
}
export interface ImageSize {
    width: number;
    height: number;
}

/** Bentuk satu sapuan: garis bulat lewat titik-titik (1 titik = lingkaran), atau kotak (padanan angka). */
export type BrushShape = { kind: 'stroke'; points: Point[]; size: number } | { kind: 'rect'; rect: Bounds };

export function isBrushTool(value: unknown): value is BrushTool {
    return typeof value === 'string' && (BRUSH_TOOLS as readonly string[]).includes(value);
}

export function clampBrush(value: number): number {
    if (!Number.isFinite(value)) return DEFAULT_BRUSH;
    return Math.min(MAX_BRUSH, Math.max(MIN_BRUSH, Math.round(value)));
}

/** Aksi revisi (lang/id/editor.php `actions`). */
export function brushAction(tool: BrushTool): string {
    return `mask.${tool}`;
}

/** Kotak bilangan bulat yang memuat bentuk (± jari-jari kuas), dipotong ke gambar; null bila di luar gambar. */
export function shapeBounds(shape: BrushShape, image: ImageSize): Bounds | null {
    let x0: number;
    let y0: number;
    let x1: number;
    let y1: number;
    if (shape.kind === 'rect') {
        ({ x: x0, y: y0 } = shape.rect);
        x1 = x0 + shape.rect.width;
        y1 = y0 + shape.rect.height;
    } else {
        if (shape.points.length === 0) return null;
        const r = shape.size / 2 + 1;
        const xs = shape.points.map((p) => p[0]);
        const ys = shape.points.map((p) => p[1]);
        x0 = Math.min(...xs) - r;
        y0 = Math.min(...ys) - r;
        x1 = Math.max(...xs) + r;
        y1 = Math.max(...ys) + r;
    }
    const left = Math.max(0, Math.floor(x0));
    const top = Math.max(0, Math.floor(y0));
    const right = Math.min(image.width, Math.ceil(x1));
    const bottom = Math.min(image.height, Math.ceil(y1));
    if (right <= left || bottom <= top) return null;
    return { x: left, y: top, width: right - left, height: bottom - top };
}

/** Gambar bentuk ke konteks 2D dengan warna `color`, digeser `offset` (asal potongan). */
export function paintShape(
    ctx: CanvasRenderingContext2D,
    shape: BrushShape,
    color: string,
    offset: Point = [0, 0],
): void {
    ctx.save();
    ctx.fillStyle = color;
    ctx.strokeStyle = color;
    ctx.translate(-offset[0], -offset[1]);
    if (shape.kind === 'rect') {
        ctx.fillRect(shape.rect.x, shape.rect.y, shape.rect.width, shape.rect.height);
    } else if (
        shape.points.length === 1 ||
        shape.points.every((p) => p[0] === shape.points[0]![0] && p[1] === shape.points[0]![1])
    ) {
        const [x, y] = shape.points[0]!;
        ctx.beginPath();
        ctx.arc(x, y, shape.size / 2, 0, Math.PI * 2);
        ctx.fill();
    } else {
        ctx.lineWidth = shape.size;
        ctx.lineCap = 'round';
        ctx.lineJoin = 'round';
        ctx.beginPath();
        shape.points.forEach(([x, y], i) => (i === 0 ? ctx.moveTo(x, y) : ctx.lineTo(x, y)));
        ctx.stroke();
    }
    ctx.restore();
}

/** Buang tepi abu-abu antialias: masker hapus tetap hitam-putih (vision menganggap > 0 sebagai masker). */
export function binarize(data: Uint8ClampedArray): void {
    for (let i = 0; i < data.length; i += 4) {
        const v = data[i]! >= 128 ? 255 : 0;
        data[i] = data[i + 1] = data[i + 2] = v;
        data[i + 3] = 255;
    }
}

/** Kanal R masker → alfa (lapisan Pulihkan): RGB dari gambar asli tetap, alfa = nilai masker. */
export function maskToAlpha(pixels: Uint8ClampedArray, mask: Uint8ClampedArray): void {
    for (let i = 0; i < pixels.length; i += 4) {
        pixels[i + 3] = Math.round(((pixels[i + 3] ?? 0) * (mask[i] ?? 0)) / 255);
    }
}

/** Asset masker yang membentuk masker hapus saat ini: masker kuas, atau gabungan masker patch (dokumen lama). */
export function maskSources(document: EditorDocument): string[] {
    if (document.mask) return [document.mask.assetId];
    const ids = new Set<string>();
    for (const patch of document.patches) {
        if (patch.source !== 'restore' && patch.maskAssetId) ids.add(patch.maskAssetId);
    }
    return [...ids];
}

/** Kunci masker hapus untuk tahu kapan kanvas kerja perlu dimuat ulang (undo/redo, hasil run). */
export function maskKey(document: EditorDocument): string {
    return maskSources(document).join(',');
}

/** Masker sudah disunting tetapi belum diterapkan → "Hapus ulang" berguna. */
export function maskChanged(document: EditorDocument | null): boolean {
    return !!document?.mask && document.mask.assetId !== document.mask.appliedAssetId;
}

export function canvasBlob(canvas: HTMLCanvasElement): Promise<Blob> {
    return new Promise((resolve, reject) => {
        canvas.toBlob((blob) => (blob ? resolve(blob) : reject(new Error('toBlob'))), 'image/png');
    });
}

export function newCanvas(width: number, height: number): HTMLCanvasElement {
    const canvas = document.createElement('canvas');
    canvas.width = width;
    canvas.height = height;
    return canvas;
}

export async function loadImage(url: string): Promise<HTMLImageElement> {
    const image = new Image();
    image.decoding = 'async';
    image.src = url;
    await image.decode();
    return image;
}

/** Lapisan Pulihkan: potongan gambar asli di (x, y) seukuran masker, alfa dari masker. Null tanpa kanvas 2D. */
export function restoreLayer(
    original: CanvasImageSource,
    mask: HTMLImageElement,
    x: number,
    y: number,
): HTMLCanvasElement | null {
    const width = mask.naturalWidth || mask.width;
    const height = mask.naturalHeight || mask.height;
    const out = newCanvas(width, height);
    const scratch = newCanvas(width, height);
    const ctx = out.getContext('2d', { willReadFrequently: true });
    const sctx = scratch.getContext('2d', { willReadFrequently: true });
    if (!ctx || !sctx || width === 0 || height === 0) return null;
    ctx.drawImage(original, -x, -y);
    sctx.drawImage(mask, 0, 0);
    const pixels = ctx.getImageData(0, 0, width, height);
    maskToAlpha(pixels.data, sctx.getImageData(0, 0, width, height).data);
    ctx.putImageData(pixels, 0, 0);
    return out;
}
