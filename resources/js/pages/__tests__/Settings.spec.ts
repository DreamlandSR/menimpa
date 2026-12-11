import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { settingsStrings } from '@/components/__tests__/fixtures';
import Settings from '../Settings.vue';

vi.mock('@inertiajs/vue3', () => ({
    Head: { name: 'Head', render: () => null },
    Link: { name: 'Link', props: ['href'], template: '<a :href="href"><slot /></a>' },
}));

enableAutoUnmount(afterEach);
afterEach(() => vi.unstubAllGlobals());

const summary = { projects: 2, orphan_directories: 1, files: 7, bytes: 3 * 1024 * 1024 };

function respond(...bodies: unknown[]) {
    const fn = vi.fn();
    for (const body of bodies) {
        fn.mockResolvedValueOnce({ ok: true, status: 200, json: () => Promise.resolve(body) });
    }
    vi.stubGlobal('fetch', fn);
    return fn;
}

function mountSettings() {
    return mount(Settings, { props: { retentionHours: 24, strings: settingsStrings }, attachTo: document.body });
}

describe('Settings', () => {
    it('menampilkan pratinjau jumlah & ukuran sebelum menghapus, lalu menghapus setelah konfirmasi', async () => {
        const fetchMock = respond(summary, summary);
        const wrapper = mountSettings();

        await wrapper.find('[data-testid="prune-check"]').trigger('click');
        await flushPromises();
        expect(fetchMock.mock.calls[0]?.[0]).toBe('/api/v1/maintenance/prune-preview');
        expect(wrapper.find('[data-testid="prune-summary"]').text()).toBe('2 proyek, 1 folder, 7 berkas (3,0 MB).');
        expect(fetchMock).toHaveBeenCalledOnce();

        await wrapper.find('dialog form').trigger('submit');
        await flushPromises();
        const [url, init] = fetchMock.mock.calls[1] as [string, RequestInit];
        expect(url).toBe('/api/v1/maintenance/prune');
        expect(JSON.parse(init.body as string)).toEqual({ confirm: true });
        expect(wrapper.find('[data-testid="prune-status"]').text()).toBe('Selesai: 7 berkas (3,0 MB) dihapus.');
    });

    it('memberi tahu bila tidak ada yang perlu dibersihkan tanpa membuka dialog', async () => {
        respond({ projects: 0, orphan_directories: 0, files: 0, bytes: 0 });
        const wrapper = mountSettings();

        await wrapper.find('[data-testid="prune-check"]').trigger('click');
        await flushPromises();

        expect(wrapper.find('[data-testid="prune-status"]').text()).toBe('Tidak ada file lama.');
        expect(wrapper.find('dialog').attributes('open')).toBeUndefined();
    });

    it('batal tidak menghapus', async () => {
        const fetchMock = respond(summary);
        const wrapper = mountSettings();

        await wrapper.find('[data-testid="prune-check"]').trigger('click');
        await flushPromises();
        await wrapper.find('dialog button[type="button"]').trigger('click');

        expect(fetchMock).toHaveBeenCalledOnce();
    });
});
