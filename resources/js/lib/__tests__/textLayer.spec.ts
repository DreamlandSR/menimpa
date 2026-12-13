import { describe, expect, it } from 'vitest';
import { effectConfig, layerFrame } from '../textLayer';

describe('layerFrame', () => {
    it('quad sejajar sumbu → kotak tanpa rotasi', () => {
        expect(
            layerFrame([
                [10, 20],
                [110, 20],
                [110, 60],
                [10, 60],
            ]),
        ).toEqual({ x: 10, y: 20, width: 100, height: 40, rotation: 0 });
    });

    it('quad berotasi 30° searah jarum jam', () => {
        const a = Math.PI / 6;
        const [c, s] = [Math.cos(a), Math.sin(a)];
        const frame = layerFrame([
            [0, 0],
            [100 * c, 100 * s],
            [100 * c - 20 * s, 100 * s + 20 * c],
            [-20 * s, 20 * c],
        ]);
        expect(frame.rotation).toBeCloseTo(30, 6);
        expect(frame.width).toBeCloseTo(100, 6);
        expect(frame.height).toBeCloseTo(20, 6);
    });
});

describe('effectConfig', () => {
    it('outline terlihat → garis Konva dua kali lipat; bayangan aktif', () => {
        expect(
            effectConfig({
                stroke: { color: '#000000', width: 3 },
                shadow: { color: '#111111', dx: 2, dy: 4, blur: 5 },
            }),
        ).toMatchObject({
            stroke: '#000000',
            strokeWidth: 6,
            shadowEnabled: true,
            shadowOffset: { x: 2, y: 4 },
            shadowBlur: 5,
        });
    });

    it('tanpa outline & bayangan', () => {
        expect(effectConfig({ stroke: null, shadow: null })).toMatchObject({ strokeWidth: 0, shadowEnabled: false });
    });
});
