import { makeDocument } from '@/components/__tests__/editorFixtures';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { eraseAllParams, eraseParams, isEraseMethod, preloadPatches } from '../erase';

describe('erase', () => {
    it('mengenali metode hapus', () => {
        expect(['auto', 'cv', 'flat'].every(isEraseMethod)).toBe(true);
        expect(isEraseMethod('lama')).toBe(false);
        expect(isEraseMethod(null)).toBe(false);
    });

    it('params per area: warna hanya untuk Warna rata dengan warna valid', () => {
        const methodOf = (id: number) => (id === 2 ? 'flat' : id === 3 ? 'cv' : 'auto');
        expect(eraseParams([1, 2, 3], methodOf, '#FFAA00')).toEqual({
            regions: [
                { id: 1, method: 'auto' },
                { id: 2, method: 'flat', color: '#ffaa00' },
                { id: 3, method: 'cv' },
            ],
        });
        expect(eraseParams([2], methodOf, null)).toEqual({ regions: [{ id: 2, method: 'flat' }] });
        expect(eraseParams([2], methodOf, 'merah')).toEqual({ regions: [{ id: 2, method: 'flat' }] });
    });

    it('params Hapus semua teks', () => {
        expect(eraseAllParams('auto', '#000000')).toEqual({ all: true, method: 'auto' });
        expect(eraseAllParams('flat', '#000000')).toEqual({ all: true, method: 'flat', color: '#000000' });
    });

    describe('preloadPatches', () => {
        afterEach(() => {
            vi.unstubAllGlobals();
            vi.useRealTimers();
        });
        const doc = () => ({
            ...makeDocument(),
            patches: [
                { assetId: 'p1', x: 0, y: 0, source: 'cv' as const, maskAssetId: 'm1' },
                { assetId: 'p2', x: 5, y: 5, source: 'lama' as const, maskAssetId: 'm1' },
            ],
        });

        it('menunggu semua gambar patch (berhasil atau gagal) dimuat', async () => {
            const srcs: string[] = [];
            class FakeImage {
                onload: (() => void) | null = null;
                onerror: (() => void) | null = null;
                set src(value: string) {
                    srcs.push(value);
                    setTimeout(() => (value.endsWith('p2') ? this.onerror?.() : this.onload?.()), 0);
                }
            }
            vi.stubGlobal('Image', FakeImage);
            await expect(preloadPatches(doc())).resolves.toBeUndefined();
            expect(srcs).toEqual(['/api/v1/assets/p1', '/api/v1/assets/p2']);
        });

        it('berhenti menunggu setelah batas waktu', async () => {
            vi.useFakeTimers();
            vi.stubGlobal(
                'Image',
                class {
                    src = '';
                },
            );
            const done = vi.fn();
            void preloadPatches(doc(), 1000).then(done);
            await vi.advanceTimersByTimeAsync(999);
            expect(done).not.toHaveBeenCalled();
            await vi.advanceTimersByTimeAsync(1);
            expect(done).toHaveBeenCalled();
        });
    });
});
