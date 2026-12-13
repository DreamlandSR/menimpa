import { enableAutoUnmount, mount } from '@vue/test-utils';
import { afterEach, describe, expect, it } from 'vitest';
import FontPicker from '../FontPicker.vue';
import { fontsStrings, sampleFonts } from './fontFixtures';

enableAutoUnmount(afterEach);

function setup(modelValue: string | null = null) {
    const wrapper = mount(FontPicker, {
        props: { fonts: sampleFonts, strings: fontsStrings, previewText: 'HALO', modelValue },
        attachTo: document.body,
    });
    wrapper.setProps({ 'onUpdate:modelValue': (v: string | null) => wrapper.setProps({ modelValue: v }) });
    return wrapper;
}

const optionIds = (w: ReturnType<typeof setup>) =>
    w.findAll('[role="option"]').map((o) => o.attributes('data-testid')?.replace('font-option-', ''));

describe('FontPicker', () => {
    it('mencari nama/padanan dan menyaring kategori, dengan jumlah hasil diumumkan', async () => {
        const w = setup();
        expect(w.get('[data-testid="font-count"]').text()).toBe('5 font');

        await w.get('[data-testid="font-search"]').setValue('impact');
        expect(optionIds(w)).toEqual(['anton-regular', 'oswald-regular']);
        expect(w.get('[data-testid="font-count"]').text()).toBe('2 font');

        await w.get('[data-testid="font-search"]').setValue('');
        await w.get('[data-testid="font-category-serif"]').setValue(true);
        expect(optionIds(w)).toEqual(['tinos-regular', 'tinos-bold-italic']);

        await w.get('[data-testid="font-search"]').setValue('anton');
        expect(w.get('[data-testid="font-count"]').text()).toBe('Tidak ada font yang cocok.');
        expect(w.get('[data-testid="font-list"]').isVisible()).toBe(false);

        await w.get('[data-testid="font-category-all"]').setValue(true);
        expect(optionIds(w)).toEqual(['anton-regular']);
    });

    it('klik memilih font; listbox ARIA mendukung panah, Home, End', async () => {
        const w = setup();
        await w.get('[data-testid="font-option-tinos-regular"]').trigger('click');
        expect(w.emitted('update:modelValue')?.at(-1)).toEqual(['tinos-regular']);
        const list = w.get('[role="listbox"]');
        expect(list.attributes('aria-activedescendant')).toBe('font-picker-option-tinos-regular');
        expect(w.get('[data-testid="font-option-tinos-regular"]').attributes('aria-selected')).toBe('true');

        await list.trigger('keydown', { key: 'ArrowDown' });
        expect(w.emitted('update:modelValue')?.at(-1)).toEqual(['tinos-bold-italic']);
        await list.trigger('keydown', { key: 'Home' });
        expect(w.emitted('update:modelValue')?.at(-1)).toEqual(['anton-regular']);
        await list.trigger('keydown', { key: 'ArrowUp' });
        expect(w.emitted('update:modelValue')?.at(-1)).toEqual(['anton-regular']);
        await list.trigger('keydown', { key: 'End' });
        expect(w.emitted('update:modelValue')?.at(-1)).toEqual(['comic-neue-regular']);
    });

    it('menampilkan pratinjau teks di setiap baris', () => {
        const w = setup();
        const row = w.get('[data-testid="font-option-oswald-regular"]');
        expect(row.text()).toContain('Oswald');
        expect(row.text()).toContain('HALO');
    });
});
