import type { Run, RunStrings } from '@/types/runs';
import type { StatusReport, StatusStrings } from '@/types/status';

/** Salinan ringkas lang/id/runs.php. */
export const runStrings: RunStrings = {
    type: {
        detect: 'Mendeteksi teks',
        erase: 'Menghapus teks',
        refine: 'Menghaluskan hasil hapus',
        erase_mask: 'Menghapus objek',
        style: 'Membaca gaya teks',
        font_match: 'Mencari font yang mirip',
        render: 'Menggambar teks',
        export: 'Mengekspor gambar',
        ai_fix: 'Memperbaiki dengan AI',
        ai_rank: 'Mengurutkan font dengan AI',
        ai_ideas: 'Mencari ide teks dengan AI',
    },
    status: {
        queued: ':type: menunggu giliran…',
        running: ':type… :progress%',
        done: ':type: selesai.',
        failed: ':type gagal. :message',
        cancelled: ':type dibatalkan.',
        superseded: ':type dilewati karena area sudah diubah.',
    },
    queued_hint: 'Proses belum dimulai.',
    cancel: 'Batalkan',
    errors: { server_error: 'Galat.' },
};

export function makeRun(overrides: Partial<Run> = {}): Run {
    return {
        id: '01jrun0000000000000000000a',
        project_id: '01jproj000000000000000000a',
        type: 'detect',
        status: 'queued',
        progress: 0,
        result: null,
        error: null,
        timings: {},
        created_at: '2026-12-12T10:00:00+07:00',
        started_at: null,
        finished_at: null,
        ...overrides,
    };
}

/** Salinan ringkas lang/id/status.php. */
export const statusStrings: StatusStrings = {
    title: 'Status sistem',
    intro: 'Pemeriksaan layanan.',
    refresh: 'Periksa lagi',
    refreshing: 'Memeriksa…',
    refreshed: 'Status diperbarui pukul :time.',
    refresh_failed: 'Gagal memeriksa status.',
    checked_at: 'Diperiksa pukul :time',
    back_home: 'Kembali ke beranda',
    ok: 'Baik',
    warning: 'Perlu perhatian',
    error: 'Bermasalah',
    yes: 'Ya',
    no: 'Tidak',
    none: '—',
    vision: {
        heading: 'Vision',
        reachable: 'Berjalan, menjawab dalam :ms ms.',
        unreachable: { vision_unavailable: 'Tidak berjalan.', default: 'Jawaban aneh.' },
        token_bad: 'Token tidak cocok.',
        version: 'Versi',
        python: 'Python',
    },
    models: {
        heading: 'Model',
        ready: 'Semua model wajib siap.',
        not_ready: 'Ada model wajib yang belum siap.',
        empty: 'Belum ada model.',
        name: 'Model',
        state: 'Berkas',
        loaded: 'Termuat',
        optional: '(opsional)',
        states: { valid: 'Siap', missing: 'Belum diunduh', unknown: 'Tidak diketahui' },
    },
    provider: {
        heading: 'Provider ONNX Runtime',
        configured: 'Dipilih',
        active: 'Dipakai',
        available: 'Terpasang',
        fallback: 'Memakai CPU.',
        missing: 'ONNX Runtime belum terpasang.',
    },
    queue: {
        heading: 'Antrean',
        driver: 'Koneksi',
        pending: 'Menunggu',
        reserved: 'Dikerjakan',
        oldest: 'Tertua',
        seconds: ':n dtk',
        stalled: 'Menunggu lebih dari :n detik.',
        failed_jobs: 'Job gagal',
        runs_active: 'Aktif',
        runs_failed: 'Gagal 24 jam',
        runs_done: 'Selesai 24 jam',
        last_run: 'Terakhir',
        last_run_value: ':type, :ms ms, pukul :time',
        not_database: 'Bukan database.',
    },
    php: {
        heading: 'PHP',
        version: 'Versi',
        upload: 'Batas unggah',
        upload_low: 'Batas unggah terlalu kecil, minimal :mb.',
        opcache: 'OPcache',
        opcache_off: 'OPcache mati.',
    },
    ninerouter: { heading: '9router', disabled: 'Nonaktif.', enabled: 'Aktif.' },
    run_types: { detect: 'Mendeteksi teks' },
};

export function makeReport(overrides: Partial<StatusReport> = {}): StatusReport {
    return {
        checked_at: '2026-12-12T10:00:00+07:00',
        vision: {
            reachable: true,
            error: null,
            token_ok: true,
            latency_ms: 12,
            version: '0.1.0',
            python: '3.12.8',
            models: [
                { name: 'ppocr_det', optional: false, state: 'valid', loaded: true },
                { name: 'lama', optional: false, state: 'valid', loaded: false },
            ],
            models_ready: true,
            manifest_error: null,
            provider: { configured: 'cpu', available: ['CPUExecutionProvider'], active: ['CPUExecutionProvider'] },
        },
        queue: {
            connection: 'database',
            driver: 'database',
            jobs: {
                pending: 0,
                reserved: 0,
                by_queue: {},
                oldest_pending_seconds: null,
                stalled: false,
                stalled_after_seconds: 30,
            },
            failed_jobs: 0,
            runs: { queued: 0, running: 0, failed_24h: 0, done_24h: 3 },
            last_run: null,
        },
        php: {
            version: '8.3.16',
            upload_max_filesize: '12M',
            post_max_size: '12M',
            required_bytes: 12 * 1024 * 1024,
            upload_ok: true,
            opcache: true,
        },
        ninerouter: { enabled: false },
        ...overrides,
    };
}
