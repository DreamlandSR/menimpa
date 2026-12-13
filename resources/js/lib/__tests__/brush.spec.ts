import { describe, expect, it } from 'vitest';
import { makeDocument } from '@/components/__tests__/editorFixtures';
import {
    binarize,
    brushAction,
    clampBrush,
    DEFAULT_BRUSH,
    isBrushTool,
    maskChanged,
    maskKey,
    maskSources,
    maskToAlpha,
    MAX_BRUSH,
    shapeBounds,
} from '../brush';
import { eraseMaskParams } from '../erase';

const image = { width: 200, height: 100 };

describe('lib/brush', () => {
    it('membatasi ukuran kuas', () => {
        expect(clampBrush(0)).toBe(1);
        expect(clampBrush(12.6)).toBe(13);
        expect(clampBrush(9999)).toBe(MAX_BRUSH);
        expect(clampBrush(Number.NaN)).toBe(DEFAULT_BRUSH);
        expect(isBrushTool('restore')).toBe(true);
        expect(isBrushTool('erase')).toBe(false);
        expect(brushAction('subtract')).toBe('mask.subtract');
    });

    it('kotak sapuan = titik ± jari-jari, dipotong ke gambar', () => {
        expect(shapeBounds({ kind: 'stroke', points: [[50, 50]], size: 10 }, image)).toEqual({
            x: 44,
            y: 44,
            width: 12,
            height: 12,
        });
        expect(
            shapeBounds(
                {
                    kind: 'stroke',
                    points: [
                        [-5, 2],
                        [190, 95],
                    ],
                    size: 20,
                },
                image,
            ),
        ).toEqual({ x: 0, y: 0, width: 200, height: 100 });
        expect(shapeBounds({ kind: 'rect', rect: { x: 10, y: 20, width: 30, height: 5 } }, image)).toEqual({
            x: 10,
            y: 20,
            width: 30,
            height: 5,
        });
        expect(shapeBounds({ kind: 'stroke', points: [[500, 500]], size: 10 }, image)).toBeNull();
        expect(shapeBounds({ kind: 'stroke', points: [], size: 10 }, image)).toBeNull();
    });

    it('masker hapus: masker kuas, atau gabungan masker patch dokumen lama', () => {
        const doc = makeDocument();
        doc.patches = [
            { assetId: 'p1', x: 0, y: 0, source: 'cv', maskAssetId: 'm1' },
            { assetId: 'p2', x: 0, y: 0, source: 'lama', maskAssetId: 'm1' },
            { assetId: 'p3', x: 0, y: 0, source: 'flat', maskAssetId: 'm2' },
            { assetId: 'r1', x: 0, y: 0, source: 'restore', maskAssetId: null },
        ];
        expect(maskSources(doc)).toEqual(['m1', 'm2']);
        expect(maskKey(doc)).toBe('m1,m2');
        expect(maskChanged(doc)).toBe(false);

        doc.mask = { assetId: 'k1', appliedAssetId: null };
        expect(maskSources(doc)).toEqual(['k1']);
        expect(maskChanged(doc)).toBe(true);
        doc.mask = { assetId: 'k1', appliedAssetId: 'k1' };
        expect(maskChanged(doc)).toBe(false);
        expect(maskChanged(null)).toBe(false);
    });

    it('binarize membuang tepi antialias; maskToAlpha memakai kanal R masker', () => {
        const data = new Uint8ClampedArray([200, 0, 0, 10, 100, 5, 5, 255]);
        binarize(data);
        expect([...data]).toEqual([255, 255, 255, 255, 0, 0, 0, 255]);

        const pixels = new Uint8ClampedArray([10, 20, 30, 255, 40, 50, 60, 255]);
        maskToAlpha(pixels, new Uint8ClampedArray([255, 0, 0, 255, 128, 0, 0, 255]));
        expect([...pixels]).toEqual([10, 20, 30, 255, 40, 50, 60, 128]);
    });

    it('params Hapus ulang: warna hanya untuk Warna rata', () => {
        expect(eraseMaskParams('auto', '#FF0000')).toEqual({ method: 'auto' });
        expect(eraseMaskParams('flat', '#FF0000')).toEqual({ method: 'flat', color: '#ff0000' });
        expect(eraseMaskParams('flat', null)).toEqual({ method: 'flat' });
    });
});
