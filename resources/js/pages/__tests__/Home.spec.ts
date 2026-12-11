import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { makeProject, projectStrings, uploadStrings } from '@/components/__tests__/fixtures';
import Home from '../Home.vue';

vi.mock('@inertiajs/vue3', () => ({
    Head: { name: 'Head', render: () => null },
    Link: { name: 'Link', props: ['href'], template: '<a :href="href"><slot /></a>' },
    router: { visit: vi.fn() },
}));

const props = {
    appVersion: '0.1.0',
    upload: uploadStrings,
    projects: { active: [makeProject()], saved: [] },
    strings: projectStrings,
};

describe('Home', () => {
    it('menampilkan nama aplikasi dan versi', () => {
        const wrapper = mount(Home, { props });

        expect(wrapper.find('h1').text()).toBe('Menimpa');
        expect(wrapper.find('[data-testid="app-version"]').text()).toBe('0.1.0');
    });

    it('menyebut label Editan / Parodi', () => {
        const wrapper = mount(Home, { props });

        expect(wrapper.text()).toContain('Editan / Parodi');
    });

    it('menautkan halaman ketentuan di kaki halaman', () => {
        const wrapper = mount(Home, { props });

        expect(wrapper.find('footer a[href="/ketentuan"]').text()).toBe('Ketentuan & privasi');
        expect(wrapper.find('footer a[href="/pengaturan"]').text()).toBe('Pengaturan');
    });

    it('menampilkan area unggah', () => {
        const wrapper = mount(Home, { props });

        expect(wrapper.find('[data-testid="dropzone"] h2').text()).toBe('Mulai dari gambar');
        expect(wrapper.find('[data-testid="dropzone"] button').text()).toBe('Pilih gambar');
    });

    it('menampilkan daftar sesi aktif', () => {
        const wrapper = mount(Home, { props });

        expect(wrapper.find('[data-testid="list-active"] a').attributes('href')).toBe('/proyek/p1');
    });
});
