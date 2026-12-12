import { enableAutoUnmount, mount } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { runMessage } from '@/lib/runs';
import RunProgress from '../RunProgress.vue';
import { makeRun, runStrings } from './runFixtures';

enableAutoUnmount(afterEach);
afterEach(() => vi.useRealTimers());

describe('runMessage', () => {
    it('membulatkan progres ke langkah 25 % agar pembaca layar tidak berbicara setiap polling', () => {
        const at = (progress: number) => runMessage(makeRun({ status: 'running', progress }), runStrings);
        expect(at(0)).toBe('Mendeteksi teks… 0%');
        expect(at(24)).toBe('Mendeteksi teks… 0%');
        expect(at(26)).toBe('Mendeteksi teks… 25%');
        expect(at(99)).toBe('Mendeteksi teks… 75%');
    });

    it('menyertakan pesan galat aman saat gagal', () => {
        const run = makeRun({ status: 'failed', error: { code: 'vision_busy', message: 'Layanan sibuk.' } });
        expect(runMessage(run, runStrings)).toBe('Mendeteksi teks gagal. Layanan sibuk.');
    });
});

describe('RunProgress', () => {
    it('mengumumkan status lewat region aria-live polite', async () => {
        const wrapper = mount(RunProgress, { props: { run: makeRun(), strings: runStrings } });
        const live = wrapper.get('[data-testid="run-message"]');

        expect(live.attributes('role')).toBe('status');
        expect(live.attributes('aria-live')).toBe('polite');
        expect(live.text()).toBe('Mendeteksi teks: menunggu giliran…');

        await wrapper.setProps({ run: makeRun({ status: 'running', progress: 55 }) });
        expect(live.text()).toBe('Mendeteksi teks… 50%');
        expect(wrapper.get('[data-testid="run-bar"]').attributes('value')).toBe('55');
        expect(wrapper.get('[data-testid="run-bar"]').attributes('aria-labelledby')).toBe(live.attributes('id'));

        await wrapper.setProps({ run: makeRun({ status: 'done', progress: 100 }) });
        expect(live.text()).toBe('Mendeteksi teks: selesai.');
        expect(wrapper.find('[data-testid="run-bar"]').exists()).toBe(false);
    });

    it('galat diumumkan lewat role="alert"', () => {
        const wrapper = mount(RunProgress, {
            props: {
                run: makeRun({ status: 'failed', error: { code: 'x', message: 'Coba lagi.' } }),
                strings: runStrings,
            },
        });

        expect(wrapper.get('[role="alert"]').text()).toBe('Mendeteksi teks gagal. Coba lagi.');
        expect(wrapper.get('[data-testid="run-message"]').text()).toBe('');
    });

    it('menampilkan petunjuk antrean bila run terlalu lama menunggu', async () => {
        vi.useFakeTimers();
        const wrapper = mount(RunProgress, {
            props: { run: makeRun(), strings: runStrings, queuedHintAfterMs: 10_000 },
        });

        await vi.advanceTimersByTimeAsync(9_000);
        expect(wrapper.find('[data-testid="run-queued-hint"]').exists()).toBe(false);
        await vi.advanceTimersByTimeAsync(1_500);
        expect(wrapper.get('[data-testid="run-queued-hint"]').text()).toBe('Proses belum dimulai.');

        await wrapper.setProps({ run: makeRun({ status: 'running', progress: 10 }) });
        expect(wrapper.find('[data-testid="run-queued-hint"]').exists()).toBe(false);
    });

    it('tombol Batalkan hanya untuk run aktif dan memancarkan event cancel', async () => {
        const wrapper = mount(RunProgress, {
            props: { run: makeRun({ status: 'running' }), strings: runStrings, cancellable: true },
        });

        await wrapper.get('[data-testid="run-cancel"]').trigger('click');
        expect(wrapper.emitted('cancel')).toHaveLength(1);

        await wrapper.setProps({ run: makeRun({ status: 'cancelled' }) });
        expect(wrapper.find('[data-testid="run-cancel"]').exists()).toBe(false);
        expect(wrapper.get('[data-testid="run-message"]').text()).toBe('Mendeteksi teks dibatalkan.');
    });
});
