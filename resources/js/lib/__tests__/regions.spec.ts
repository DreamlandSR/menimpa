import { describe, expect, it } from 'vitest';
import {
    clickSelection,
    defaultRect,
    isEditable,
    mapSelection,
    polygonArea,
    polygonCenter,
    rectFromDrag,
    visibleRegions,
    type TextRegion,
} from '../regions';

const r = (
    id: number,
    granularity: TextRegion['granularity'],
    parent: number | null = null,
    source: TextRegion['source'] = 'ocr',
): TextRegion => ({
    id,
    source,
    granularity,
    parent_id: parent,
    polygon: [
        [0, 0],
        [10, 0],
        [10, 4],
        [0, 4],
    ],
    text: `t${id}`,
    score: 0.9,
});

// Baris 1 punya kata 2 & 3; baris 4 tanpa kata; 5 = area manual.
const regions = [r(1, 'line'), r(2, 'word', 1), r(3, 'word', 1), r(4, 'line'), r(5, 'line', null, 'manual')];
const ids = (list: TextRegion[]) => list.map((x) => x.id);

describe('visibleRegions', () => {
    it('Baris: baris + area manual', () => {
        expect(ids(visibleRegions(regions, 'line'))).toEqual([1, 4, 5]);
    });

    it('Kata: kata, baris tanpa kata tetap utuh, area manual', () => {
        expect(ids(visibleRegions(regions, 'word'))).toEqual([2, 3, 4, 5]);
    });
});

describe('clickSelection', () => {
    it('klik biasa memilih satu, klik lagi pada satu-satunya pilihan melepasnya', () => {
        expect(clickSelection([1, 4], 2, false)).toEqual([2]);
        expect(clickSelection([2], 2, false)).toEqual([]);
    });

    it('Shift/Ctrl menambah atau melepas', () => {
        expect(clickSelection([1], 4, true)).toEqual([1, 4]);
        expect(clickSelection([1, 4], 1, true)).toEqual([4]);
    });
});

describe('mapSelection', () => {
    it('baris → kata-katanya; baris tanpa kata & manual tetap', () => {
        expect(mapSelection(regions, [1, 4, 5], 'word')).toEqual([2, 3, 4, 5]);
    });

    it('kata → barisnya (tanpa duplikat); id tak dikenal dibuang', () => {
        expect(mapSelection(regions, [2, 3, 99], 'line')).toEqual([1]);
    });
});

it('polygonCenter', () => {
    expect(polygonCenter(regions[0]!.polygon)).toEqual([5, 2]);
});

describe('blok gabungan (T-14)', () => {
    // Blok 10 berisi baris 1 (punya kata 2 & 3) dan baris 4 (tanpa kata); 5 = area manual lepas.
    const withBlock = [
        r(10, 'block'),
        { ...r(1, 'line'), parent_id: 10 },
        r(2, 'word', 1),
        r(3, 'word', 1),
        { ...r(4, 'line'), parent_id: 10 },
        r(5, 'line', null, 'manual'),
    ];

    it('Baris: blok menggantikan anggotanya; Kata: blok tidak tampil, anggota tanpa kata tetap utuh', () => {
        expect(ids(visibleRegions(withBlock, 'line'))).toEqual([10, 5]);
        expect(ids(visibleRegions(withBlock, 'word'))).toEqual([2, 3, 4, 5]);
    });

    it('pilihan blok → kata/baris anggotanya, dan kembali ke blok', () => {
        expect(mapSelection(withBlock, [10], 'word')).toEqual([2, 3, 4]);
        expect(mapSelection(withBlock, [3], 'line')).toEqual([10]);
        expect(mapSelection(withBlock, [4, 5], 'line')).toEqual([10, 5]);
    });

    it('isEditable: semua kecuali kata', () => {
        expect(isEditable(withBlock[0])).toBe(true);
        expect(isEditable(withBlock[2])).toBe(false);
        expect(isEditable(undefined)).toBe(false);
    });
});

describe('alat gambar', () => {
    const image = { width: 200, height: 100 };

    it('rectFromDrag menormalkan arah seret dan menjepit ke gambar', () => {
        expect(rectFromDrag([150, 80], [-20, 10.04], image)).toEqual([
            [0, 10],
            [150, 10],
            [150, 80],
            [0, 80],
        ]);
    });

    it('defaultRect berpusat di titik tengah, tetap di dalam gambar', () => {
        expect(defaultRect([100, 50], image)).toEqual([
            [70, 42],
            [130, 42],
            [130, 58],
            [70, 58],
        ]);
        expect(defaultRect([0, 100], image)[0]).toEqual([0, 84]);
    });

    it('polygonArea', () => {
        expect(polygonArea(rectFromDrag([0, 0], [10, 5], image))).toBe(50);
    });
});
