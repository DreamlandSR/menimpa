import type { Label } from '@/types/document';

/**
 * Tata letak pratinjau label "Editan / Parodi" di kanvas (px gambar). Ekspor final dirender vision (T-25);
 * ini hanya pratinjau dengan aturan yang sama: tinggi = size × tinggi gambar, (x, y) = titik jangkar relatif.
 */
export interface LabelBox {
    x: number;
    y: number;
    width: number;
    height: number;
    fontSize: number;
    padding: number;
    opacity: number;
}

export type MeasureText = (text: string, fontSize: number) => number;

export function labelBox(
    label: Label,
    image: { width: number; height: number },
    text: string,
    measure: MeasureText,
): LabelBox {
    const height = Math.max(1, label.size * image.height);
    const padding = height * 0.18;
    const fontSize = height - padding * 2;
    const width = measure(text, fontSize) + padding * 2;
    const anchorX = label.x * image.width;
    const anchorY = label.y * image.height;
    const right = label.anchor === 'tr' || label.anchor === 'br';
    const bottom = label.anchor === 'bl' || label.anchor === 'br';
    return {
        x: right ? anchorX - width : anchorX,
        y: bottom ? anchorY - height : anchorY,
        width,
        height,
        fontSize,
        padding,
        opacity: label.opacity,
    };
}

let context: CanvasRenderingContext2D | null | undefined;

/** Pengukur teks berbasis canvas 2D; kira-kira 0,55 em per karakter bila canvas tidak tersedia. */
export const canvasMeasure: MeasureText = (text, fontSize) => {
    if (context === undefined) {
        context = typeof document === 'undefined' ? null : document.createElement('canvas').getContext('2d');
    }
    if (!context) {
        return text.length * fontSize * 0.55;
    }
    context.font = `600 ${fontSize}px system-ui, sans-serif`;
    return context.measureText(text).width;
};
