import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { makeReport, statusStrings } from '@/components/__tests__/runFixtures';
import type { StatusReport } from '@/types/status';
import Status from '../Status.vue';

vi.mock('@inertiajs/vue3', () => ({
    Head: { name: 'Head', render: () => null },
    Link: { name: 'Link', props: ['href'], template: '<a :href="href"><slot /></a>' },
}));

enableAutoUnmount(afterEach);
afterEach(() => vi.unstubAllGlobals());

function mountStatus(report: StatusReport = makeReport()) {
    return mount(Status, { props: { report, strings: statusStrings }, attachTo: document.body });
}

function badge(wrapper: ReturnType<typeof mountStatus>, section: string): string {
    return wrapper.get(`[data-testid="status-${section}"] [data-testid="badge"]`).text();
}

describe('Status', () => {
    it('menampilkan semua bagian dengan status berupa teks (bukan hanya warna)', () => {
        const wrapper = mountStatus();

        for (const section of ['vision', 'models', 'provider', 'queue', 'php']) {
            expect(badge(wrapper, section)).toContain('Baik');
        }
        expect(wrapper.get('[data-testid="status-vision"]').text()).toContain('Berjalan, menjawab dalam 12 ms.');
        expect(wrapper.get('[data-testid="status-models"]').text()).toContain('ppocr_det');
        expect(wrapper.get('[data-testid="status-provider"]').text()).toContain('CPUExecutionProvider');
        expect(wrapper.get('[data-testid="php-upload"]').text()).toBe('12M / 12M');
        expect(wrapper.get('[data-testid="status-ai"]').text()).toContain('Nonaktif.');
        expect(wrapper.get('[data-testid="queue-last-run"]').text()).toBe('—');
    });

    it('vision mati: bagian vision, model, dan provider bermasalah', () => {
        const wrapper = mountStatus(makeReport({ vision: { reachable: false, error: 'vision_unavailable' } }));

        expect(badge(wrapper, 'vision')).toContain('Bermasalah');
        expect(badge(wrapper, 'models')).toContain('Bermasalah');
        expect(badge(wrapper, 'provider')).toContain('Bermasalah');
        expect(wrapper.get('[data-testid="status-vision"]').text()).toContain('Tidak berjalan.');
    });

    it('menandai worker antrean macet, batas unggah PHP kecil, dan model belum siap', () => {
        const report = makeReport();
        report.queue.jobs = {
            pending: 2,
            reserved: 0,
            by_queue: { default: 2 },
            oldest_pending_seconds: 75,
            stalled: true,
            stalled_after_seconds: 30,
        };
        report.php = { ...report.php, upload_max_filesize: '2M', upload_ok: false };
        if (report.vision.reachable) {
            report.vision.models_ready = false;
            report.vision.models[1]!.state = 'missing';
        }
        const wrapper = mountStatus(report);

        expect(badge(wrapper, 'queue')).toContain('Bermasalah');
        expect(wrapper.get('[data-testid="queue-stalled"]').text()).toBe('Menunggu lebih dari 30 detik.');
        expect(badge(wrapper, 'php')).toContain('Bermasalah');
        expect(wrapper.get('[data-testid="php-upload-low"]').text()).toBe(
            'Batas unggah terlalu kecil, minimal 12,0 MB.',
        );
        expect(badge(wrapper, 'models')).toContain('Perlu perhatian');
        expect(wrapper.get('[data-testid="status-models"]').text()).toContain('Belum diunduh');
    });

    it('“Periksa lagi” memuat ulang laporan dan mengumumkannya lewat aria-live', async () => {
        const fresh = makeReport({ checked_at: '2026-12-12T10:05:00+07:00' });
        fresh.queue.jobs!.pending = 4;
        fresh.queue.last_run = { type: 'detect', finished_at: '2026-12-12T10:04:00+07:00', total_ms: 640 };
        const fetchMock = vi.fn().mockResolvedValue({ ok: true, status: 200, json: () => Promise.resolve(fresh) });
        vi.stubGlobal('fetch', fetchMock);
        const wrapper = mountStatus();

        await wrapper.get('[data-testid="status-refresh"]').trigger('click');
        await flushPromises();

        expect(fetchMock.mock.calls[0]?.[0]).toBe('/api/v1/status');
        expect(wrapper.get('[data-testid="queue-pending"]').text()).toBe('4');
        expect(wrapper.get('[data-testid="queue-last-run"]').text()).toMatch(/^Mendeteksi teks, 640 ms, pukul /);
        const live = wrapper.get('[data-testid="status-announcement"]');
        expect(live.attributes('aria-live')).toBe('polite');
        expect(live.text()).toMatch(/^Status diperbarui pukul /);
    });

    it('galat jaringan saat memeriksa ditampilkan sebagai alert', async () => {
        vi.stubGlobal('fetch', vi.fn().mockRejectedValue(new TypeError('Failed to fetch')));
        const wrapper = mountStatus();

        await wrapper.get('[data-testid="status-refresh"]').trigger('click');
        await flushPromises();

        expect(wrapper.get('[role="alert"]').text()).toBe('Gagal memeriksa status.');
    });
});
