import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import Home from '../Home.vue';

vi.mock('@inertiajs/vue3', () => ({
    Head: { name: 'Head', render: () => null },
    Link: { name: 'Link', props: ['href'], template: '<a :href="href"><slot /></a>' },
}));

describe('Home', () => {
    it('menampilkan nama aplikasi dan versi', () => {
        const wrapper = mount(Home, { props: { appVersion: '0.1.0' } });

        expect(wrapper.find('h1').text()).toBe('Menimpa');
        expect(wrapper.find('[data-testid="app-version"]').text()).toBe('0.1.0');
    });

    it('menyebut label Editan / Parodi', () => {
        const wrapper = mount(Home, { props: { appVersion: '0.1.0' } });

        expect(wrapper.text()).toContain('Editan / Parodi');
    });

    it('menautkan halaman ketentuan di kaki halaman', () => {
        const wrapper = mount(Home, { props: { appVersion: '0.1.0' } });

        expect(wrapper.find('footer a[href="/ketentuan"]').text()).toBe('Ketentuan & privasi');
    });
});
