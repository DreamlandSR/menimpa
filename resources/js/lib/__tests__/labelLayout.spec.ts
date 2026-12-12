import { describe, expect, it } from 'vitest';
import { labelBox } from '@/lib/labelLayout';
import type { Label } from '@/types/document';

const measure = (text: string, fontSize: number) => text.length * fontSize * 0.5;
const image = { width: 1000, height: 500 };
const label: Label = {
    enabled: true,
    x: 0.98,
    y: 0.98,
    anchor: 'br',
    size: 0.04,
    opacity: 0.7,
    textKey: 'editan_parodi',
};

describe('labelBox', () => {
    it('tinggi = size × tinggi gambar; jangkar br menempatkan sudut kanan bawah di (x, y)', () => {
        const box = labelBox(label, image, 'Editan', measure);

        expect(box.height).toBeCloseTo(20);
        expect(box.x + box.width).toBeCloseTo(980);
        expect(box.y + box.height).toBeCloseTo(490);
        expect(box.opacity).toBe(0.7);
        expect(box.fontSize + box.padding * 2).toBeCloseTo(box.height);
    });

    it('jangkar tl menempatkan sudut kiri atas di (x, y)', () => {
        const box = labelBox({ ...label, anchor: 'tl', x: 0.02, y: 0.02 }, image, 'Editan', measure);
        expect(box.x).toBeCloseTo(20);
        expect(box.y).toBeCloseTo(10);
    });
});
