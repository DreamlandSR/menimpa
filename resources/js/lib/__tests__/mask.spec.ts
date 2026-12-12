import { describe, expect, it } from 'vitest';
import { clampDilate, FILL_ALPHA, isMaskColor, isMaskStyle, MASK_COLORS, tintMask } from '../mask';

/** Masker grayscale → RGBA seperti hasil drawImage ke kanvas (R = G = B = nilai, A = 255). */
function rgba(rows: string[]): { data: Uint8ClampedArray; width: number; height: number } {
    const height = rows.length;
    const width = rows[0]?.length ?? 0;
    const data = new Uint8ClampedArray(width * height * 4);
    rows.forEach((row, y) =>
        [...row].forEach((ch, x) => {
            const v = ch === '#' ? 255 : 0;
            data.set([v, v, v, 255], (y * width + x) * 4);
        }),
    );
    return { data, width, height };
}

const alphaAt = (out: Uint8ClampedArray, width: number, x: number, y: number) => out[(y * width + x) * 4 + 3];

describe('tintMask', () => {
    const mask = rgba(['......', '.####.', '.####.', '.####.', '......']);

    it('gaya isi: piksel masker berwarna semi-transparan, sisanya transparan', () => {
        const out = tintMask(mask.data, mask.width, mask.height, 'red', 'fill');
        expect([...out.slice((1 * 6 + 1) * 4, (1 * 6 + 1) * 4 + 4)]).toEqual([...MASK_COLORS.red, FILL_ALPHA]);
        expect(alphaAt(out, 6, 0, 0)).toBe(0);
        expect(alphaAt(out, 6, 5, 4)).toBe(0);
        const covered = [...Array(30).keys()].filter((i) => (out[i * 4 + 3] ?? 0) > 0).length;
        expect(covered).toBe(12);
    });

    it('gaya arsir: tepi buram penuh, bagian dalam bergaris', () => {
        const out = tintMask(mask.data, mask.width, mask.height, 'blue', 'hatch');
        expect(alphaAt(out, 6, 1, 1)).toBe(255); // tepi
        expect(alphaAt(out, 6, 4, 3)).toBe(255);
        // Piksel dalam (2,2) dan (3,2): satu garis arsir, satu sela.
        const inner = [alphaAt(out, 6, 2, 2), alphaAt(out, 6, 3, 2)];
        expect(inner.every((a) => (a ?? 0) > 0 && (a ?? 0) < 255)).toBe(true);
        expect(out[(2 * 6 + 2) * 4 + 2]).toBe(MASK_COLORS.blue[2]);
        expect(alphaAt(out, 6, 0, 2)).toBe(0);
    });

    it('nilai di bawah setengah dianggap bukan masker', () => {
        const data = new Uint8ClampedArray([127, 127, 127, 255, 128, 128, 128, 255]);
        const out = tintMask(data, 2, 1, 'green', 'fill');
        expect(out[3]).toBe(0);
        expect(out[7]).toBe(FILL_ALPHA);
    });
});

describe('pembantu masker', () => {
    it('menjepit pelebaran ke 0–32 px bilangan bulat', () => {
        expect(clampDilate(-3)).toBe(0);
        expect(clampDilate(4.6)).toBe(5);
        expect(clampDilate(99)).toBe(32);
        expect(clampDilate(Number.NaN)).toBe(0);
    });

    it('mengenali warna & gaya yang valid', () => {
        expect(isMaskColor('magenta')).toBe(true);
        expect(isMaskColor('ungu')).toBe(false);
        expect(isMaskColor(null)).toBe(false);
        expect(isMaskStyle('hatch')).toBe(true);
        expect(isMaskStyle('solid')).toBe(false);
    });
});
