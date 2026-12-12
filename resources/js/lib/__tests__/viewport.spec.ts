import { describe, expect, it } from 'vitest';
import {
    centerOf,
    centerOn,
    clampScale,
    fitView,
    MAX_SCALE,
    MIN_SCALE,
    pan,
    pinchView,
    wheelFactor,
    zoomAt,
} from '@/lib/viewport';

const container = { width: 800, height: 600 };

describe('viewport', () => {
    it('fitView memusatkan gambar besar dan tidak memperbesar gambar kecil melebihi 100%', () => {
        const big = fitView(container, { width: 1920, height: 1080 }, 0);
        expect(big.scale).toBeCloseTo(800 / 1920);
        expect(big.x).toBe(0);
        expect(big.y).toBe(Math.round((600 - 1080 * big.scale) / 2));

        expect(fitView(container, { width: 200, height: 100 })).toEqual({ scale: 1, x: 300, y: 250 });
    });

    it('clampScale membatasi skala dan menolak nilai aneh', () => {
        expect(clampScale(100)).toBe(MAX_SCALE);
        expect(clampScale(0.0001)).toBe(MIN_SCALE);
        expect(clampScale(Number.NaN)).toBe(1);
        expect(clampScale(-2)).toBe(1);
    });

    it('zoomAt menjaga piksel gambar di bawah titik tetap di tempat', () => {
        const view = { scale: 0.5, x: 100, y: 50 };
        const point = { x: 300, y: 250 };
        const next = zoomAt(view, 2, point);
        const before = { x: (point.x - view.x) / view.scale, y: (point.y - view.y) / view.scale };
        const after = { x: (point.x - next.x) / next.scale, y: (point.y - next.y) / next.scale };

        expect(next.scale).toBe(2);
        expect(after.x).toBeCloseTo(before.x);
        expect(after.y).toBeCloseTo(before.y);
    });

    it('centerOn adalah kebalikan centerOf (padanan angka untuk geser)', () => {
        const view = centerOn({ scale: 1.5, x: 0, y: 0 }, container, { x: 640, y: 360 });
        const center = centerOf(view, container);
        expect(center.x).toBeCloseTo(640);
        expect(center.y).toBeCloseTo(360);
        expect(pan(view, 10, -5)).toEqual({ scale: 1.5, x: view.x + 10, y: view.y - 5 });
    });

    it('wheelFactor: gulir ke atas memperbesar, ke bawah memperkecil, terbatas 0,5–2', () => {
        expect(wheelFactor(-100, false)).toBeGreaterThan(1);
        expect(wheelFactor(100, false)).toBeLessThan(1);
        expect(wheelFactor(-100, false) * wheelFactor(100, false)).toBeCloseTo(1);
        expect(wheelFactor(-10_000, true)).toBe(2);
        expect(wheelFactor(10_000, true)).toBe(0.5);
    });

    it('pinchView: jari menjauh dua kali lipat → skala ×2, titik di pusat jari ikut bergeser', () => {
        const start = { view: { scale: 1, x: 0, y: 0 }, distance: 100, center: { x: 200, y: 200 } };
        const next = pinchView(start, 200, { x: 250, y: 200 });

        expect(next.scale).toBe(2);
        // Piksel gambar (200, 200) kini berada di bawah pusat jari baru (250, 200).
        expect((250 - next.x) / next.scale).toBeCloseTo(200);
        expect((200 - next.y) / next.scale).toBeCloseTo(200);
    });
});
