import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import Editor from '../Editor.vue';

vi.mock('@inertiajs/vue3', () => ({
    Head: { name: 'Head', render: () => null },
    Link: { name: 'Link', props: ['href'], template: '<a :href="href"><slot /></a>' },
}));

const project = {
    id: 'p1',
    width: 1920,
    height: 1080,
    expiresAt: '2026-12-12T10:00:00+07:00',
    savedAt: null,
    originalUrl: '/api/v1/assets/a1',
};

describe('Editor (sementara)', () => {
    it('menampilkan gambar asli dengan ukuran dan teks alternatif', () => {
        const wrapper = mount(Editor, { props: { project } });
        const img = wrapper.find('[data-testid="original-image"]');

        expect(img.attributes('src')).toBe('/api/v1/assets/a1');
        expect(img.attributes('alt')).toBe('Gambar yang diunggah');
        expect(img.attributes('width')).toBe('1920');
        expect(wrapper.text()).toContain('1920 × 1080 px');
        expect(wrapper.text()).toContain('dihapus otomatis');
    });

    it('tidak menyebut hapus otomatis untuk proyek tersimpan', () => {
        const wrapper = mount(Editor, { props: { project: { ...project, savedAt: '2026-12-11T10:00:00+07:00' } } });

        expect(wrapper.text()).not.toContain('dihapus otomatis');
    });
});
