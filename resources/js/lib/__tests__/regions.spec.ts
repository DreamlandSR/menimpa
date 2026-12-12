import { describe, expect, it } from 'vitest';
import { clickSelection, mapSelection, polygonCenter, visibleRegions, type TextRegion } from '../regions';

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
