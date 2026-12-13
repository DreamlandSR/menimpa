import { ApiError } from '@/lib/api';
import { PollAbortedError, pollRun, startRun } from '@/lib/polling';
import { useEditorDocument } from '@/stores/editorDocument';
import { isTerminal, type Run } from '@/types/runs';
import { defineStore } from 'pinia';
import { computed, ref, shallowRef } from 'vue';

/** Hasil run `style` (App\Runs\Handlers\EstimateStyle). */
export type StyleResult = {
    revision: number | null;
    layers: { region_id: number; layer_id: string; created: boolean; low_confidence: boolean; reason: string | null }[];
};

export interface StyleNotice {
    created: number;
    updated: number;
    lowConfidence: number;
}

/**
 * Timpa teks (T-20): run `style` untuk area terpilih membaca gaya teks asli dan mengisi lapisan teks di dokumen
 * (revisi baru). Setelah selesai editor memuat ulang revisi aktif.
 */
export const useTextStyle = defineStore('textStyle', () => {
    const projectId = ref('');
    const run = shallowRef<Run<StyleResult> | null>(null);
    const notice = ref<StyleNotice | null>(null);
    const error = ref<string | null>(null);
    let controller = new AbortController();

    const reading = computed(() => run.value !== null && !isTerminal(run.value.status));

    function init(id: string, active: Run<StyleResult> | null): void {
        controller.abort();
        controller = new AbortController();
        projectId.value = id;
        run.value = null;
        notice.value = null;
        error.value = null;
        if (active && !isTerminal(active.status)) void follow(active);
    }

    async function overwrite(ids: readonly number[]): Promise<void> {
        if (ids.length === 0 || reading.value) return;
        error.value = null;
        notice.value = null;
        try {
            const started = await startRun<StyleResult>(projectId.value, 'style', { region_ids: [...ids] });
            await follow(started);
        } catch (e) {
            if (!(e instanceof PollAbortedError)) error.value = e instanceof ApiError ? e.message : null;
        }
    }

    async function follow(started: Run<StyleResult>): Promise<void> {
        run.value = started;
        try {
            const final = await pollRun<StyleResult>(started.id, {
                signal: controller.signal,
                onUpdate: (value) => (run.value = value),
            });
            run.value = final;
            if (final.status === 'failed') {
                error.value = final.error?.message ?? null;
                return;
            }
            if (final.status !== 'done' || !final.result) return;
            await useEditorDocument().resync();
            const layers = final.result.layers;
            notice.value = {
                created: layers.filter((l) => l.created).length,
                updated: layers.filter((l) => !l.created).length,
                lowConfidence: layers.filter((l) => l.low_confidence).length,
            };
        } catch (e) {
            if (!(e instanceof PollAbortedError)) error.value = e instanceof ApiError ? e.message : null;
        }
    }

    return { projectId, run, notice, error, reading, init, overwrite };
});
