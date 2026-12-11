import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import ProjectList from '../ProjectList.vue';
import { makeProject, projectStrings } from './fixtures';

const reload = vi.fn();
vi.mock('@inertiajs/vue3', () => ({
    Link: { name: 'Link', props: ['href'], template: '<a :href="href"><slot /></a>' },
    router: { reload: (...a: unknown[]) => reload(...a) },
}));

enableAutoUnmount(afterEach);
let fetchMock: ReturnType<typeof vi.fn>;

beforeEach(() => {
    reload.mockReset();
    fetchMock = vi.fn().mockResolvedValue({ ok: true, status: 204, json: () => Promise.resolve(null) });
    vi.stubGlobal('fetch', fetchMock);
});
afterEach(() => vi.unstubAllGlobals());

function mountList() {
    return mount(ProjectList, {
        props: {
            projects: {
                active: [makeProject()],
                saved: [
                    makeProject({
                        id: 'p2',
                        savedAt: '2026-12-01T10:00:00Z',
                        expiresAt: null,
                        editorUrl: '/proyek/p2',
                    }),
                ],
            },
            strings: projectStrings,
        },
        attachTo: document.body,
    });
}

describe('ProjectList', () => {
    it('memisahkan sesi aktif (sisa waktu) dan proyek tersimpan', () => {
        const wrapper = mountList();

        const active = wrapper.find('[data-testid="list-active"]');
        expect(active.find('h2').text()).toBe('Sesi aktif');
        expect(active.text()).toMatch(/Dihapus otomatis dalam 5 jam (29|30) menit/);
        expect(active.find('a').attributes('href')).toBe('/proyek/p1');
        expect(active.find('img').attributes('alt')).toBe('Pratinjau proyek 1920 × 1080 px');

        const saved = wrapper.find('[data-testid="list-saved"]');
        expect(saved.find('h2').text()).toBe('Proyek tersimpan');
        expect(saved.text()).toContain('Disimpan');
        expect(saved.text()).not.toContain('Dihapus otomatis');
    });

    it('menyembunyikan bagian kosong', () => {
        const wrapper = mount(ProjectList, { props: { projects: { active: [], saved: [] }, strings: projectStrings } });

        expect(wrapper.findAll('section')).toHaveLength(0);
    });

    it('menghapus hanya setelah konfirmasi, lalu memuat ulang daftar', async () => {
        const wrapper = mountList();

        await wrapper.find('[data-testid="delete-p2"]').trigger('click');
        expect(fetchMock).not.toHaveBeenCalled();
        expect(wrapper.find('dialog').attributes('open')).toBeDefined();

        await wrapper.find('dialog form').trigger('submit');
        await flushPromises();

        const [url, init] = fetchMock.mock.calls[0] as [string, RequestInit];
        expect(url).toBe('/api/v1/projects/p2');
        expect(init.method).toBe('DELETE');
        expect(reload).toHaveBeenCalledWith({ only: ['projects'] });
        expect(wrapper.find('[data-testid="list-status"]').text()).toBe('Proyek dihapus.');
    });

    it('batal tidak menghapus apa pun', async () => {
        const wrapper = mountList();

        await wrapper.find('[data-testid="delete-p1"]').trigger('click');
        await wrapper.find('dialog button[type="button"]').trigger('click');

        expect(fetchMock).not.toHaveBeenCalled();
        expect(wrapper.find('dialog').attributes('open')).toBeUndefined();
    });
});
