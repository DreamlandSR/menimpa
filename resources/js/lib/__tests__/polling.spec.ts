import { afterEach, describe, expect, it, vi } from 'vitest';
import { makeRun } from '@/components/__tests__/runFixtures';
import { ApiError } from '@/lib/api';
import { DEFAULT_SCHEDULE, isTransient, nextInterval, poll, PollAbortedError, pollRun } from '@/lib/polling';
import type { Run } from '@/types/runs';

afterEach(() => {
    vi.unstubAllGlobals();
    vi.useRealTimers();
});

/** Jam tiruan: sleep() memajukan waktu tanpa menunggu sungguhan dan mencatat jeda. */
function fakeClock() {
    let t = 0;
    const waits: number[] = [];
    return {
        waits,
        now: () => t,
        sleep: (ms: number, signal: AbortSignal) => {
            if (signal.aborted) return Promise.reject(new PollAbortedError());
            waits.push(ms);
            t += ms;
            return Promise.resolve();
        },
    };
}

function respondRuns(...runs: (Run | Error)[]) {
    const fn = vi.fn();
    for (const run of runs) {
        if (run instanceof Error) {
            fn.mockRejectedValueOnce(run);
        } else {
            fn.mockResolvedValueOnce({ ok: true, status: 200, json: () => Promise.resolve({ run }) });
        }
    }
    vi.stubGlobal('fetch', fn);
    return fn;
}

describe('nextInterval', () => {
    it('400 ms selama 2 dtk pertama, lalu diperpanjang ×1,5 sampai paling lama 1 dtk', () => {
        expect(nextInterval(0, 400)).toBe(400);
        expect(nextInterval(1999, 400)).toBe(400);
        expect(nextInterval(2000, 400)).toBe(600);
        expect(nextInterval(2600, 600)).toBe(900);
        expect(nextInterval(3500, 900)).toBe(1000);
        expect(nextInterval(60_000, 1000)).toBe(1000);
    });

    it('menghormati jadwal khusus (run refine: 1 dtk sejak awal)', () => {
        const refine = { ...DEFAULT_SCHEDULE, initialInterval: 1000 };
        expect(nextInterval(0, 1000, refine)).toBe(1000);
        expect(nextInterval(5000, 1000, refine)).toBe(1000);
    });
});

describe('poll', () => {
    it('berhenti saat selesai dan memanggil onUpdate untuk setiap jawaban', async () => {
        const clock = fakeClock();
        const values = [1, 2, 3, 4, 5, 6, 7, 8];
        const fetcher = vi.fn(() => Promise.resolve(values.shift() ?? 99));
        const seen: number[] = [];

        const result = await poll(fetcher, (v) => v >= 8, {
            ...clock,
            pageTarget: null,
            onUpdate: (v) => seen.push(v),
        });

        expect(result).toBe(8);
        expect(seen).toEqual([1, 2, 3, 4, 5, 6, 7, 8]);
        expect(fetcher).toHaveBeenCalledTimes(8);
        // 5 × 400 ms (fase cepat 2 dtk), lalu 600, 900 (backoff), tidak ada jeda setelah selesai
        expect(clock.waits).toEqual([400, 400, 400, 400, 400, 600, 900]);
    });

    it('jeda tidak pernah melebihi 1 dtk pada polling panjang', async () => {
        const clock = fakeClock();
        let n = 0;
        await poll(
            () => Promise.resolve(++n),
            (v) => v === 30,
            { ...clock, pageTarget: null },
        );

        expect(Math.max(...clock.waits)).toBe(1000);
        expect(clock.waits.slice(-5)).toEqual([1000, 1000, 1000, 1000, 1000]);
    });

    it('mencoba lagi galat sementara, lalu menyerah setelah 5 kali berturut-turut', async () => {
        const clock = fakeClock();
        const network = new ApiError(0, 'network_error', 'putus');
        const ok = vi
            .fn()
            .mockRejectedValueOnce(network)
            .mockRejectedValueOnce(new ApiError(503, 'x', 'sibuk'))
            .mockResolvedValue('done');

        await expect(poll(ok, (v) => v === 'done', { ...clock, pageTarget: null })).resolves.toBe('done');
        expect(ok).toHaveBeenCalledTimes(3);

        const failing = vi.fn().mockRejectedValue(network);
        await expect(poll(failing, () => true, { ...clock, pageTarget: null })).rejects.toBe(network);
        expect(failing).toHaveBeenCalledTimes(5);
    });

    it('galat 4xx (mis. 404 proyek kedaluwarsa) langsung menghentikan polling', async () => {
        const clock = fakeClock();
        const notFound = new ApiError(404, 'not_found', 'Data tidak ditemukan.');
        const fetcher = vi.fn().mockRejectedValue(notFound);

        await expect(poll(fetcher, () => true, { ...clock, pageTarget: null })).rejects.toBe(notFound);
        expect(fetcher).toHaveBeenCalledOnce();
        expect(isTransient(notFound)).toBe(false);
        expect(isTransient(new ApiError(429, 'x', 'y'))).toBe(true);
        expect(isTransient(new Error('x'))).toBe(false);
    });

    it('berhenti saat signal dibatalkan', async () => {
        vi.useFakeTimers();
        const controller = new AbortController();
        const fetcher = vi.fn(() => Promise.resolve('jalan'));

        const promise = poll(fetcher, () => false, { signal: controller.signal, pageTarget: null });
        const assertion = expect(promise).rejects.toBeInstanceOf(PollAbortedError);
        await vi.advanceTimersByTimeAsync(1000);
        const calls = fetcher.mock.calls.length;
        controller.abort();
        await assertion;
        await vi.advanceTimersByTimeAsync(5000);

        expect(calls).toBeGreaterThan(1);
        expect(fetcher).toHaveBeenCalledTimes(calls);
    });

    it('berhenti saat halaman ditutup (pagehide) dan melepas listener', async () => {
        vi.useFakeTimers();
        const page = new EventTarget();
        const remove = vi.spyOn(page, 'removeEventListener');
        const fetcher = vi.fn(() => Promise.resolve('jalan'));

        const promise = poll(fetcher, () => false, { pageTarget: page });
        const assertion = expect(promise).rejects.toBeInstanceOf(PollAbortedError);
        await vi.advanceTimersByTimeAsync(500);
        page.dispatchEvent(new Event('pagehide'));
        await assertion;

        expect(remove).toHaveBeenCalledWith('pagehide', expect.any(Function));
        const calls = fetcher.mock.calls.length;
        await vi.advanceTimersByTimeAsync(5000);
        expect(fetcher).toHaveBeenCalledTimes(calls);
    });

    it('signal yang sudah dibatalkan tidak memulai permintaan', async () => {
        const controller = new AbortController();
        controller.abort();
        const fetcher = vi.fn();

        await expect(poll(fetcher, () => true, { signal: controller.signal, pageTarget: null })).rejects.toBeInstanceOf(
            PollAbortedError,
        );
        expect(fetcher).not.toHaveBeenCalled();
    });
});

describe('pollRun', () => {
    it('mem-polling GET /api/v1/runs/{id} sampai run berhenti', async () => {
        const clock = fakeClock();
        const fetchMock = respondRuns(
            makeRun({ status: 'queued' }),
            makeRun({ status: 'running', progress: 40 }),
            makeRun({ status: 'done', progress: 100, result: { regions: 2 } }),
        );
        const statuses: string[] = [];

        const run = await pollRun('01jrun0000000000000000000a', {
            ...clock,
            pageTarget: null,
            onUpdate: (r) => statuses.push(r.status),
        });

        expect(run.result).toEqual({ regions: 2 });
        expect(statuses).toEqual(['queued', 'running', 'done']);
        expect(fetchMock).toHaveBeenCalledTimes(3);
        const [url, init] = fetchMock.mock.calls[0] as [string, RequestInit];
        expect(url).toBe('/api/v1/runs/01jrun0000000000000000000a');
        expect(init.method).toBe('GET');
        expect(init.signal).toBeInstanceOf(AbortSignal);
    });

    it('run gagal juga menghentikan polling (status terminal)', async () => {
        respondRuns(makeRun({ status: 'failed', error: { code: 'vision_busy', message: 'Sibuk.' } }));

        const run = await pollRun('x', { ...fakeClock(), pageTarget: null });

        expect(run.error?.code).toBe('vision_busy');
    });
});
