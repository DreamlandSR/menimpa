import contract from '../../../../tests/fixtures/fit_text_contract.json';
import { findMissingGlyphs, fitText, wrapLines } from '@/lib/fit-text';
import { frameToQuad, layerFrame } from '@/lib/textLayer';
import type { FitMode } from '@/types/document';
import { describe, expect, it } from 'vitest';

const fixedMeasure = (line: string, fontSize: number, tracking: number) =>
    (line.length * 0.6 + Math.max(0, line.length - 1) * tracking) * fontSize;

describe('fit-text', () => {
    it('memecah baris sesuai lebar dan menghormati baris baru manual', () => {
        const res = wrapLines('HALO DUNIA\nBARIS DUA PANJANG', 60, (s) => fixedMeasure(s, 10, 0));
        expect(res.lines).toEqual(['HALO DUNIA', 'BARIS DUA', 'PANJANG']);
    });

    it('auto-fit memperkecil ukuran agar muat di kotak dan menandai overflow bila tak muat pada minSize', () => {
        const fit = fitText({
            text: 'TEKS PENDEK',
            width: 200,
            height: 80,
            mode: 'auto',
            size: 32,
            minSize: 12,
            lineHeight: 1.1,
            tracking: 0,
            uppercase: false,
            measureWidth: fixedMeasure,
        });
        expect(fit.overflow).toBe(false);
        expect(fit.size).toBeGreaterThanOrEqual(12);
        expect(fit.size).toBeLessThanOrEqual(80);

        const tooLong = fitText({
            text: 'KATA SANGAT PANJANG YANG TIDAK AKAN PERNAH MUAT PADA KOTAK KECIL INI',
            width: 40,
            height: 24,
            mode: 'auto',
            size: 32,
            minSize: 14,
            lineHeight: 1.2,
            tracking: 0,
            uppercase: false,
            measureWidth: fixedMeasure,
        });
        expect(tooLong.size).toBe(14);
        expect(tooLong.overflow).toBe(true);
    });

    it('mendeteksi glif hilang untuk emoji atau aksen bila latinExt false', () => {
        expect(findMissingGlyphs('Café ☕', true)).toEqual(['☕']);
        expect(findMissingGlyphs('Café', false)).toEqual(['é']);
        expect(findMissingGlyphs('Café', true)).toEqual([]);
    });

    it('frameToQuad membalikkan layerFrame dengan akurat', () => {
        const quad = frameToQuad({ x: 50, y: 40, width: 200, height: 60, rotation: 15 });
        const back = layerFrame(quad);
        expect(back.x).toBeCloseTo(50, 0);
        expect(back.y).toBeCloseTo(40, 0);
        expect(back.width).toBeCloseTo(200, 0);
        expect(back.height).toBeCloseTo(60, 0);
        expect(back.rotation).toBeCloseTo(15, 0);
    });

    it.each(contract.cases)('kontrak bersama fit-text: $name', (c) => {
        const res = fitText({
            text: c.text,
            width: c.width,
            height: c.height,
            mode: c.mode as FitMode,
            size: c.size,
            minSize: c.minSize,
            lineHeight: c.lineHeight,
            tracking: c.tracking,
            uppercase: c.uppercase,
            measureWidth: fixedMeasure,
        });
        expect(res.overflow).toBe(c.expectedOverflow);
        expect(res.size).toBeCloseTo(c.expectedSize, 1);
        if (c.expectedLines) {
            expect(res.lines).toEqual(c.expectedLines);
        }
    });
});
