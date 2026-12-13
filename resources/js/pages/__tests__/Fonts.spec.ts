import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { fontsStrings, sampleFonts } from '@/components/__tests__/fontFixtures';
import { resetFontCache } from '@/lib/fonts';
import Fonts from '../Fonts.vue';

vi.mock('@inertiajs/vue3', () => ({
    Head: { name: 'Head', render: () => null },
    Link: { name: 'Link', props: ['href'], template: '<a :href="href"><slot /></a>' },
}));

enableAutoUnmount(afterEach);

let failing = false;
beforeEach(() => {
    failing = false;
    resetFontCache();
    vi.stubGlobal(
        'FontFace',
        class {
            load() {
                return failing ? Promise.reject(new Error('x')) : Promise.resolve(this);
            }
        },
    );
    Object.defineProperty(document, 'fonts', { value: { add: vi.fn() }, configurable: true });
});
afterEach(() => vi.unstubAllGlobals());

const aliases = { Impact: ['anton-regular', 'oswald-regular'], 'Times New Roman': ['tinos-regular'] };

function mountPage(fonts = sampleFonts) {
    return mount(Fonts, {
        props: {
            fonts,
            aliases,
            categories: ['sans', 'serif', 'display', 'handwriting', 'mono'],
            strings: fontsStrings,
        },
        attachTo: document.body,
    });
}

describe('Pustaka font', () => {
    it('memilih padanan Impact pertama dan menampilkan detail lisensi', async () => {
        const w = mountPage();
        await flushPromises();
        expect(w.get('[data-testid="font-detail-name"]').text()).toBe('Anton Regular');
        expect(w.get('[data-testid="font-detail-license"]').text()).toBe('OFL-1.1');
        expect(w.get('[data-testid="font-detail"]').text()).toContain('Impact');
        expect(w.get('[data-testid="font-load-status"]').text()).toBe('');
        expect(w.get('[data-testid="font-alias-anton-regular"]').attributes('aria-pressed')).toBe('true');
    });

    it('tombol padanan memilih font dan mengosongkan saringan agar terlihat di daftar', async () => {
        const w = mountPage();
        await w.get('[data-testid="font-search"]').setValue('comic');
        await w.get('[data-testid="font-alias-tinos-regular"]').trigger('click');
        expect(w.get('[data-testid="font-detail-name"]').text()).toBe('Tinos Regular');
        expect((w.get('[data-testid="font-search"]').element as HTMLInputElement).value).toBe('');
        expect(w.get('[data-testid="font-option-tinos-regular"]').attributes('aria-selected')).toBe('true');
    });

    it('teks pratinjau dipakai di daftar & detail; font variabel dan tanpa aksen diberi keterangan', async () => {
        const w = mountPage();
        await w.get('[data-testid="font-preview-text"]').setValue('HALO DUNIA');
        expect(w.get('[data-testid="font-detail"]').text()).toContain('HALO DUNIA');
        expect(w.get('[data-testid="font-option-tinos-regular"]').text()).toContain('HALO DUNIA');

        await w.get('[data-testid="font-alias-oswald-regular"]').trigger('click');
        expect(w.get('[data-testid="font-detail"]').text()).toContain('Font variabel: tebal 200–700');

        await w.get('[data-testid="font-option-comic-neue-regular"]').trigger('click');
        expect(w.find('[data-testid="font-no-latin-ext"]').exists()).toBe(true);
    });

    it('mengumumkan bila font gagal dimuat', async () => {
        failing = true;
        const w = mountPage();
        await flushPromises();
        expect(w.get('[data-testid="font-load-status"]').text()).toBe('Font gagal dimuat.');
    });

    it('menampilkan petunjuk sinkronisasi bila pustaka kosong', () => {
        const w = mountPage([]);
        expect(w.get('[data-testid="fonts-not-synced"]').text()).toContain('menimpa:fonts-sync');
        expect(w.find('[data-testid="font-picker"]').exists()).toBe(false);
    });
});
