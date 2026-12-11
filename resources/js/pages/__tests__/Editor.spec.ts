import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { makeProject, projectStrings } from '@/components/__tests__/fixtures';
import Editor from '../Editor.vue';

vi.mock('@inertiajs/vue3', () => ({
    Head: { name: 'Head', render: () => null },
    Link: { name: 'Link', props: ['href'], template: '<a :href="href"><slot /></a>' },
}));

enableAutoUnmount(afterEach);
let fetchMock: ReturnType<typeof vi.fn>;

beforeEach(() => {
    fetchMock = vi.fn().mockResolvedValue({
        ok: true,
        status: 200,
        json: () => Promise.resolve({ saved_at: '2026-12-12T10:00:00+07:00', expires_at: null }),
    });
    vi.stubGlobal('fetch', fetchMock);
});
afterEach(() => vi.unstubAllGlobals());

function mountEditor(overrides = {}) {
    return mount(Editor, {
        props: { project: makeProject(overrides), strings: projectStrings },
        attachTo: document.body,
    });
}

describe('Editor (sementara)', () => {
    it('menampilkan gambar asli dan sisa waktu', () => {
        const wrapper = mountEditor();
        const img = wrapper.find('[data-testid="original-image"]');

        expect(img.attributes('src')).toBe('/api/v1/assets/a1');
        expect(img.attributes('alt')).toBe('Gambar yang diunggah');
        expect(wrapper.text()).toContain('1920 × 1080 px');
        expect(wrapper.find('[data-testid="remaining-time"]').text()).toMatch(/^Dihapus otomatis dalam 5 jam/);
    });

    it('menyimpan hanya setelah persetujuan dicentang', async () => {
        const wrapper = mountEditor();

        await wrapper.find('[data-testid="save-project"]').trigger('click');
        await wrapper.find('dialog form').trigger('submit');
        expect(wrapper.find('[data-testid="dialog-error"]').text()).toBe('Centang persetujuan.');
        expect(fetchMock).not.toHaveBeenCalled();

        await wrapper.find('[data-testid="save-consent"]').setValue(true);
        await wrapper.find('dialog form').trigger('submit');
        await flushPromises();

        const [url, init] = fetchMock.mock.calls[0] as [string, RequestInit];
        expect(url).toBe('/api/v1/projects/p1/save');
        expect(JSON.parse(init.body as string)).toEqual({ consent: true });
        expect(wrapper.find('[data-testid="save-status"]').text()).toBe('Proyek disimpan.');
        expect(wrapper.find('[data-testid="remaining-time"]').exists()).toBe(false);
        expect(wrapper.find('[data-testid="unsave-project"]').exists()).toBe(true);
    });

    it('membatalkan simpan dan menampilkan sisa waktu lagi', async () => {
        const expires = new Date(Date.now() + 24 * 3600_000).toISOString();
        fetchMock.mockResolvedValue({
            ok: true,
            status: 200,
            json: () => Promise.resolve({ saved_at: null, expires_at: expires }),
        });
        const wrapper = mountEditor({ savedAt: '2026-12-01T10:00:00Z', expiresAt: null });

        await wrapper.find('[data-testid="unsave-project"]').trigger('click');
        await flushPromises();

        expect((fetchMock.mock.calls[0] as [string, RequestInit])[1].method).toBe('DELETE');
        expect(wrapper.find('[data-testid="remaining-time"]').text()).toMatch(/dalam (23 jam 59 menit|24 jam)/);
    });
});
