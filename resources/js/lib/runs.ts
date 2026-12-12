import { fill } from '@/lib/format';
import type { Run, RunStrings } from '@/types/runs';

/** Langkah progres yang diumumkan pembaca layar (agar tidak berbicara setiap 400 ms). */
export const ANNOUNCE_STEP = 25;

/**
 * Kalimat status run untuk aria-live. Progres dibulatkan ke bawah per ANNOUNCE_STEP sehingga teks
 * (dan pengumuman) hanya berubah saat status berganti atau progres melewati 25/50/75 %.
 */
export function runMessage(run: Run, strings: RunStrings): string {
    const type = strings.type[run.type] ?? run.type;
    const progress = Math.floor(Math.max(0, Math.min(100, run.progress)) / ANNOUNCE_STEP) * ANNOUNCE_STEP;
    const message = run.error?.message ?? '';
    return fill(strings.status[run.status], { type, progress, message }).trim();
}
