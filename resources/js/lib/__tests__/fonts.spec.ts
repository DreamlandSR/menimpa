import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { sampleFonts } from '@/components/__tests__/fontFixtures';
import type { FontInfo } from '@/types/fonts';
import { filterFonts, fontFaceName, fontStyle, loadFont, resetFontCache, weightDescriptor } from '@/lib/fonts';

const [anton, oswald, , tinosBoldItalic] = sampleFonts as [FontInfo, FontInfo, FontInfo, FontInfo, FontInfo];
const ids = (fonts: { id: string }[]) => fonts.map((f) => f.id);

describe('filterFonts', () => {
    it('mencocokkan nama keluarga, gaya, dan font populer yang dipadani (tanpa peka huruf/aksen)', () => {
        expect(ids(filterFonts(sampleFonts, 'IMPACT', null))).toEqual(['anton-regular', 'oswald-regular']);
        expect(ids(filterFonts(sampleFonts, 'tinos bold', null))).toEqual(['tinos-bold-italic']);
        expect(ids(filterFonts(sampleFonts, 'cômic', null))).toEqual(['comic-neue-regular']);
        expect(ids(filterFonts(sampleFonts, '  ', 'serif'))).toEqual(['tinos-regular', 'tinos-bold-italic']);
        expect(filterFonts(sampleFonts, 'anton', 'serif')).toEqual([]);
    });
});

describe('deskriptor & gaya', () => {
    it('font variabel memakai rentang bobot, font statis bobot tunggal', () => {
        expect(weightDescriptor(oswald)).toBe('200 700');
        expect(weightDescriptor(tinosBoldItalic)).toBe('700');
    });

    it('memakai nama keluarga unik setelah font dimuat', () => {
        expect(fontFaceName(anton)).toBe('menimpa-anton-regular');
        expect(fontStyle(tinosBoldItalic, true)).toEqual({
            fontFamily: '"menimpa-tinos-bold-italic", system-ui, sans-serif',
            fontStyle: 'italic',
            fontWeight: '700',
        });
        expect(fontStyle(anton, false).fontFamily).toBe('system-ui, sans-serif');
    });
});

describe('loadFont', () => {
    const created: { family: string; source: string; descriptors: FontFaceDescriptors }[] = [];
    let fail = false;
    const add = vi.fn();

    beforeEach(() => {
        created.length = 0;
        fail = false;
        add.mockReset();
        resetFontCache();
        vi.stubGlobal(
            'FontFace',
            class {
                constructor(family: string, source: string, descriptors: FontFaceDescriptors) {
                    created.push({ family, source, descriptors });
                }
                load() {
                    return fail ? Promise.reject(new Error('jaringan')) : Promise.resolve(this);
                }
            },
        );
        Object.defineProperty(document, 'fonts', { value: { add }, configurable: true });
    });
    afterEach(() => vi.unstubAllGlobals());

    it('memuat sekali per font dan mendaftarkannya ke document.fonts', async () => {
        await expect(loadFont(tinosBoldItalic)).resolves.toBe('menimpa-tinos-bold-italic');
        await loadFont(tinosBoldItalic);
        expect(created).toEqual([
            {
                family: 'menimpa-tinos-bold-italic',
                source: 'url("/api/v1/fonts/tinos-bold-italic/file?v=abc")',
                descriptors: { weight: '700', style: 'italic', display: 'swap' },
            },
        ]);
        expect(add).toHaveBeenCalledTimes(1);
    });

    it('kegagalan tidak di-cache sehingga bisa dicoba lagi', async () => {
        fail = true;
        await expect(loadFont(anton)).rejects.toThrow('jaringan');
        fail = false;
        await expect(loadFont(anton)).resolves.toBe('menimpa-anton-regular');
        expect(created).toHaveLength(2);
    });
});
