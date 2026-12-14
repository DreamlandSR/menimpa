import type { FitMode } from '@/types/document';

export type MeasureWidthFn = (line: string, fontSize: number, tracking: number) => number;

export interface FitTextInput {
    text: string;
    width: number;
    height: number;
    mode: FitMode;
    size: number;
    minSize: number;
    lineHeight: number;
    tracking: number;
    uppercase: boolean;
    fontFamily?: string;
    fontStyle?: string;
    latinExt?: boolean;
    measureWidth?: MeasureWidthFn;
}

export interface FitTextResult {
    size: number;
    lines: string[];
    text: string;
    overflow: boolean;
    missingGlyphs: string[];
}

let cachedCtx: CanvasRenderingContext2D | null | undefined;

function getMeasureContext(): CanvasRenderingContext2D | null {
    if (cachedCtx !== undefined) return cachedCtx;
    if (typeof document === 'undefined') {
        cachedCtx = null;
        return null;
    }
    try {
        cachedCtx = document.createElement('canvas').getContext('2d');
    } catch {
        cachedCtx = null;
    }
    return cachedCtx;
}

export function defaultMeasureWidth(
    line: string,
    fontSize: number,
    tracking: number,
    fontFamily = 'sans-serif',
    fontStyle = 'normal',
): number {
    if (line.length === 0) return 0;
    const extra = Math.max(0, line.length - 1) * tracking * fontSize;
    const ctx = getMeasureContext();
    if (ctx) {
        ctx.font = `${fontStyle} ${fontSize}px ${fontFamily}`;
        const measured = ctx.measureText(line).width;
        if (measured > 0) return Math.max(0, measured + extra);
    }
    return Math.max(0, line.length * 0.56 * fontSize + extra);
}

/**
 * Pecah teks menjadi baris-baris yang muat di `maxWidth`, menghormati `\n` manual.
 */
export function wrapLines(
    text: string,
    maxWidth: number,
    measure: (line: string) => number,
): { lines: string[]; maxLineWidth: number } {
    const paragraphs = text.split(/\r?\n/);
    const lines: string[] = [];
    let maxLineWidth = 0;

    for (const para of paragraphs) {
        const trimmed = para.trim();
        if (trimmed === '') {
            lines.push('');
            continue;
        }
        const words = trimmed.split(/\s+/);
        let current = '';

        for (const word of words) {
            const candidate = current ? `${current} ${word}` : word;
            if (measure(candidate) <= maxWidth + 0.5) {
                current = candidate;
                continue;
            }
            if (current) {
                lines.push(current);
                maxLineWidth = Math.max(maxLineWidth, measure(current));
            }
            if (measure(word) <= maxWidth + 0.5) {
                current = word;
                continue;
            }
            // Kata tunggal lebih lebar dari kotak: pecah per karakter.
            let chunk = '';
            for (const ch of word) {
                const next = chunk + ch;
                if (chunk && measure(next) > maxWidth + 0.5) {
                    lines.push(chunk);
                    maxLineWidth = Math.max(maxLineWidth, measure(chunk));
                    chunk = ch;
                } else {
                    chunk = next;
                }
            }
            current = chunk;
        }

        if (current) {
            lines.push(current);
            maxLineWidth = Math.max(maxLineWidth, measure(current));
        }
    }

    return { lines, maxLineWidth };
}

/**
 * Deteksi karakter yang kemungkinan tidak memiliki glif pada font pustaka:
 * - ASCII cetak (0x20–0x7E) selalu tersedia
 * - Latin ekstensi (0x00C0–0x024F, mis. é, ñ, ü) butuh `latinExt = true`
 * - Karakter di luar itu (emoji, CJK, simbol khusus) dianggap glif hilang.
 */
export function findMissingGlyphs(text: string, latinExt = true): string[] {
    const missing: string[] = [];
    const seen = new Set<string>();
    for (const ch of text) {
        if (ch === '\n' || ch === '\r' || ch === '\t' || ch === ' ') continue;
        const cp = ch.codePointAt(0) ?? 0;
        const isBasicLatin = cp >= 0x20 && cp <= 0x7e;
        const isExtLatin = cp >= 0x00c0 && cp <= 0x024f;
        const supported = isBasicLatin || (latinExt && isExtLatin);
        if (!supported && !seen.has(ch)) {
            seen.add(ch);
            missing.push(ch);
        }
    }
    return missing;
}

/**
 * Hitung ukuran font (auto-fit pencarian biner atau tetap), pematahan baris, status overflow, dan glif hilang.
 */
export function fitText(input: FitTextInput): FitTextResult {
    const display = input.uppercase ? input.text.toUpperCase() : input.text;
    const width = Math.max(8, input.width);
    const height = Math.max(8, input.height);
    const lineHeight = Math.max(0.5, input.lineHeight);
    const minSize = Math.max(4, input.minSize);
    const missingGlyphs = findMissingGlyphs(display, input.latinExt ?? true);

    const measure: MeasureWidthFn =
        input.measureWidth ?? ((line, sz, tr) => defaultMeasureWidth(line, sz, tr, input.fontFamily, input.fontStyle));

    const evaluate = (sz: number) => {
        const wrapped = wrapLines(display, width, (line) => measure(line, sz, input.tracking));
        const totalH = wrapped.lines.length * sz * lineHeight;
        const fits = totalH <= height + 0.5 && wrapped.maxLineWidth <= width + 0.5;
        return { ...wrapped, fits };
    };

    if (input.mode === 'fixed') {
        const sz = Math.max(4, input.size);
        const res = evaluate(sz);
        return {
            size: Math.round(sz * 10) / 10,
            lines: res.lines,
            text: res.lines.join('\n'),
            overflow: !res.fits,
            missingGlyphs,
        };
    }

    let lo = minSize;
    let hi = Math.max(lo, Math.min(2000, height));
    let bestSize = lo;
    const initial = evaluate(lo);

    if (initial.fits) {
        for (let i = 0; i < 18; i++) {
            const mid = (lo + hi) / 2;
            const res = evaluate(mid);
            if (res.fits) {
                bestSize = mid;
                lo = mid;
            } else {
                hi = mid;
            }
        }
    }

    const finalSize = Math.floor(bestSize * 10) / 10;
    const finalEval = evaluate(finalSize);
    return {
        size: finalSize,
        lines: finalEval.lines,
        text: finalEval.lines.join('\n'),
        overflow: !finalEval.fits,
        missingGlyphs,
    };
}
