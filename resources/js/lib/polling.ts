/**
 * Polling status run (ARSITEKTUR §4.1 & keputusan D1: polling, bukan WebSocket).
 *
 * Jadwal: tiap 400 ms selama 2 dtk pertama, lalu jeda dikali 1,5 hingga paling lama 1 dtk.
 * Berhenti saat run berhenti (done/failed/cancelled/superseded), saat `signal` dibatalkan, atau saat
 * halaman ditutup/ditinggalkan (`pagehide`). Galat jaringan/5xx/429 dicoba lagi (maks. 5 kali berturut-turut);
 * galat 4xx lain (404 proyek kedaluwarsa, 403) langsung menghentikan polling.
 */
import { ApiError, apiRequest } from '@/lib/api';
import { isTerminal, type Run } from '@/types/runs';

export interface PollSchedule {
    /** Jeda awal (ms). Run `refine` memakai 1000. */
    initialInterval: number;
    /** Jeda maksimum (ms). */
    maxInterval: number;
    /** Lama fase cepat sebelum jeda mulai diperpanjang (ms). */
    fastPhaseMs: number;
    backoffFactor: number;
    /** Galat sementara berturut-turut sebelum menyerah. */
    maxConsecutiveErrors: number;
}

export const DEFAULT_SCHEDULE: PollSchedule = {
    initialInterval: 400,
    maxInterval: 1000,
    fastPhaseMs: 2000,
    backoffFactor: 1.5,
    maxConsecutiveErrors: 5,
};

export interface PollOptions<T> extends Partial<PollSchedule> {
    signal?: AbortSignal;
    onUpdate?: (value: T) => void;
    /** Untuk test: penunda & jam yang dapat dikendalikan. */
    sleep?: (ms: number, signal: AbortSignal) => Promise<void>;
    now?: () => number;
    /** Target event `pagehide`; default `window` (bila ada). */
    pageTarget?: Pick<EventTarget, 'addEventListener' | 'removeEventListener'> | null;
}

export class PollAbortedError extends Error {
    constructor() {
        super('Polling dihentikan.');
        this.name = 'AbortError';
    }
}

/** Jeda berikutnya berdasarkan lama polling berjalan dan jeda sebelumnya. */
export function nextInterval(elapsedMs: number, previous: number, schedule: PollSchedule = DEFAULT_SCHEDULE): number {
    if (elapsedMs < schedule.fastPhaseMs) {
        return Math.min(schedule.initialInterval, schedule.maxInterval);
    }
    return Math.min(Math.round(previous * schedule.backoffFactor), schedule.maxInterval);
}

/** Galat yang layak dicoba lagi: jaringan putus, server sibuk/galat. */
export function isTransient(error: unknown): boolean {
    if (!(error instanceof ApiError)) {
        return false;
    }
    return error.status === 0 || error.status === 408 || error.status === 429 || error.status >= 500;
}

function defaultSleep(ms: number, signal: AbortSignal): Promise<void> {
    return new Promise((resolve, reject) => {
        if (signal.aborted) {
            reject(new PollAbortedError());
            return;
        }
        const timer = setTimeout(() => {
            signal.removeEventListener('abort', onAbort);
            resolve();
        }, ms);
        const onAbort = (): void => {
            clearTimeout(timer);
            reject(new PollAbortedError());
        };
        signal.addEventListener('abort', onAbort, { once: true });
    });
}

/**
 * Panggil `fetcher` berulang hingga `isDone(nilai)`; mengembalikan nilai terakhir.
 * Ditolak dengan PollAbortedError bila dihentikan, atau galat terakhir bila menyerah.
 */
export async function poll<T>(
    fetcher: (signal: AbortSignal) => Promise<T>,
    isDone: (value: T) => boolean,
    options: PollOptions<T> = {},
): Promise<T> {
    const schedule: PollSchedule = { ...DEFAULT_SCHEDULE, ...stripUndefined(options) };
    const sleep = options.sleep ?? defaultSleep;
    const now = options.now ?? (() => Date.now());
    const pageTarget =
        options.pageTarget === undefined ? (typeof window === 'undefined' ? null : window) : options.pageTarget;

    const controller = new AbortController();
    const abort = (): void => controller.abort();
    if (options.signal?.aborted) {
        throw new PollAbortedError();
    }
    options.signal?.addEventListener('abort', abort, { once: true });
    pageTarget?.addEventListener('pagehide', abort);

    const started = now();
    let interval = schedule.initialInterval;
    let errors = 0;

    try {
        for (;;) {
            let value: T | undefined;
            try {
                value = await fetcher(controller.signal);
                errors = 0;
            } catch (e) {
                if (controller.signal.aborted) {
                    throw new PollAbortedError();
                }
                errors++;
                if (!isTransient(e) || errors >= schedule.maxConsecutiveErrors) {
                    throw e;
                }
            }
            if (value !== undefined) {
                options.onUpdate?.(value);
                if (isDone(value)) {
                    return value;
                }
            }
            interval = nextInterval(now() - started, interval, schedule);
            await sleep(interval, controller.signal);
        }
    } finally {
        options.signal?.removeEventListener('abort', abort);
        pageTarget?.removeEventListener('pagehide', abort);
    }
}

function stripUndefined<T extends object>(value: T): Partial<T> {
    return Object.fromEntries(Object.entries(value).filter(([, v]) => v !== undefined)) as Partial<T>;
}

export function runUrl(runId: string): string {
    return `/api/v1/runs/${encodeURIComponent(runId)}`;
}

/** Pantau satu run sampai berhenti. `onUpdate` dipanggil setiap jawaban (untuk progres & aria-live). */
export function pollRun<R = Record<string, unknown>>(
    runId: string,
    options: PollOptions<Run<R>> = {},
): Promise<Run<R>> {
    return poll(
        async (signal) => {
            const body = await apiRequest<{ run: Run<R> }>('GET', runUrl(runId), undefined, { signal });
            if (!body) {
                throw new ApiError(0, 'network_error', 'Jawaban kosong.');
            }
            return body.run;
        },
        (run) => isTerminal(run.status),
        options,
    );
}

/** Mulai run baru untuk proyek (202). */
export async function startRun<R = Record<string, unknown>>(
    projectId: string,
    type: Run['type'],
    params: Record<string, unknown> = {},
): Promise<Run<R>> {
    const body = await apiRequest<{ run: Run<R> }>('POST', `/api/v1/projects/${encodeURIComponent(projectId)}/runs`, {
        type,
        params,
    });
    if (!body) {
        throw new ApiError(0, 'network_error', 'Jawaban kosong.');
    }
    return body.run;
}

/** Batalkan run; idempoten (run yang sudah berhenti dikembalikan apa adanya). */
export async function cancelRun<R = Record<string, unknown>>(runId: string): Promise<Run<R>> {
    const body = await apiRequest<{ run: Run<R> }>('POST', `${runUrl(runId)}/cancel`);
    if (!body) {
        throw new ApiError(0, 'network_error', 'Jawaban kosong.');
    }
    return body.run;
}
