import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { TermsContent } from '@/types/terms';
import Terms from '../Terms.vue';

const visit = vi.fn();

vi.mock('@inertiajs/vue3', () => ({
    Head: { name: 'Head', render: () => null },
    Link: { name: 'Link', props: ['href'], template: '<a :href="href"><slot /></a>' },
    router: { visit: (...args: unknown[]) => visit(...args) },
}));

const terms: TermsContent = {
    updated: '11 Desember 2026',
    title: 'Ketentuan penggunaan & privasi',
    summary: { heading: 'Ringkasan', intro: 'Intro', points: ['Poin A', 'Poin B'], read_more: 'Baca lengkap' },
    sections: [
        { id: 'larangan', heading: 'Larangan', paragraphs: ['Dilarang:'], items: ['Hoaks'] },
        { id: 'privasi', heading: 'Privasi singkat', items: ['Disimpan 24 jam'] },
    ],
    form: {
        heading: 'Persetujuan',
        checkbox: 'Saya setuju',
        submit: 'Setujui dan lanjutkan',
        submitting: 'Menyimpan…',
        must_check: 'Centang dulu.',
        reaccept: 'Ketentuan diperbarui.',
        failed: 'Gagal.',
    },
    accepted: 'Anda telah menyetujui ketentuan versi :version pada :date.',
    back_home: 'Kembali ke beranda',
};

function mountTerms(overrides: Record<string, unknown> = {}) {
    return mount(Terms, {
        props: {
            terms,
            currentVersion: 1,
            accepted: false,
            acceptedAt: null,
            needsReaccept: false,
            redirectTo: '/proyek/abc',
            ...overrides,
        },
        attachTo: document.body,
    });
}

let fetchMock: ReturnType<typeof vi.fn>;

beforeEach(() => {
    visit.mockReset();
    fetchMock = vi.fn().mockResolvedValue({ ok: true, status: 204, json: () => Promise.resolve(null) });
    vi.stubGlobal('fetch', fetchMock);
});

afterEach(() => {
    vi.unstubAllGlobals();
    document.body.innerHTML = '';
});

describe('Terms', () => {
    it('menampilkan ringkasan, tautan ke ketentuan lengkap, dan semua bagian', () => {
        const wrapper = mountTerms();

        expect(wrapper.find('h1').text()).toBe('Ketentuan penggunaan & privasi');
        expect(wrapper.text()).toContain('Poin A');
        expect(wrapper.find('a[href="#lengkap"]').exists()).toBe(true);
        expect(wrapper.findAll('#lengkap h2').map((h) => h.text())).toEqual(['Larangan', 'Privasi singkat']);
        expect(wrapper.find('label[for="setuju"]').text()).toBe('Saya setuju');
    });

    it('menolak kirim tanpa centang: galat diumumkan, fokus ke kotak centang, tanpa permintaan', async () => {
        const wrapper = mountTerms();

        await wrapper.find('form').trigger('submit');

        const alert = wrapper.find('[role="alert"]');
        expect(alert.text()).toBe('Centang dulu.');
        expect(document.activeElement?.id).toBe('setuju');
        expect(wrapper.find('#setuju').attributes('aria-describedby')).toBe('galat-setuju');
        expect(fetchMock).not.toHaveBeenCalled();
    });

    it('mengirim persetujuan versi berlaku lalu kembali ke tujuan', async () => {
        const wrapper = mountTerms();

        await wrapper.find('#setuju').setValue(true);
        await wrapper.find('form').trigger('submit');
        await flushPromises();

        const [url, init] = fetchMock.mock.calls[0] as [string, RequestInit];
        expect(url).toBe('/api/v1/terms/accept');
        expect(JSON.parse(init.body as string)).toEqual({ version: 1, agree: true });
        expect(visit).toHaveBeenCalledWith('/proyek/abc');
    });

    it('menampilkan pesan galat dari server', async () => {
        fetchMock.mockResolvedValue({
            ok: false,
            status: 422,
            json: () =>
                Promise.resolve({ error: { code: 'validation_failed', message: 'Ketentuan sudah diperbarui.' } }),
        });
        const wrapper = mountTerms();

        await wrapper.find('#setuju').setValue(true);
        await wrapper.find('form').trigger('submit');
        await flushPromises();

        expect(wrapper.find('[role="alert"]').text()).toBe('Ketentuan sudah diperbarui.');
        expect(visit).not.toHaveBeenCalled();
        expect(wrapper.find('button[type="submit"]').attributes('disabled')).toBeUndefined();
    });

    it('menampilkan status sudah setuju tanpa formulir', () => {
        const wrapper = mountTerms({ accepted: true, acceptedAt: '2026-12-11T10:00:00+07:00' });

        expect(wrapper.find('[data-testid="accept-form"]').exists()).toBe(false);
        expect(wrapper.find('[data-testid="accepted"]').text()).toContain('versi 1 pada');
    });

    it('memberi tahu bila ketentuan berubah sejak persetujuan terakhir', () => {
        const wrapper = mountTerms({ needsReaccept: true });

        expect(wrapper.find('[data-testid="reaccept"]').text()).toBe('Ketentuan diperbarui.');
    });
});
