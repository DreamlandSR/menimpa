import { mount } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h, toRaw } from 'vue';
import { assetUrl, primeImage, useImageCache } from '../useImageCache';

function withCache() {
    let cache!: ReturnType<typeof useImageCache>;
    mount(
        defineComponent({
            setup() {
                cache = useImageCache();
                return () => h('div');
            },
        }),
    );
    return cache;
}

describe('useImageCache', () => {
    afterEach(() => vi.unstubAllGlobals());

    it('memakai gambar yang sudah dipramuat tanpa memuat ulang', () => {
        const created = vi.fn();
        vi.stubGlobal(
            'Image',
            class {
                constructor() {
                    created();
                }
            },
        );
        const ready = { naturalWidth: 10 } as HTMLImageElement;
        primeImage(assetUrl('p1'), ready);
        const cache = withCache();

        expect(toRaw(cache.imageOf('/api/v1/assets/p1'))).toBe(ready);
        expect(created).not.toHaveBeenCalled();
        // Gambar lain tetap dimuat seperti biasa.
        expect(cache.imageOf('/api/v1/assets/p2')).toBeNull();
        expect(created).toHaveBeenCalledTimes(1);
    });
});
