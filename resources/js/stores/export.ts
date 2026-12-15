import { ApiError } from '@/lib/api';
import { cancelRun, PollAbortedError, pollRun, startRun } from '@/lib/polling';
import { isTerminal, type Run } from '@/types/runs';
import { defineStore } from 'pinia';
import { computed, ref, shallowRef } from 'vue';

export type ExportFormat = 'png' | 'jpg';

export type ExportResult = {
    asset_id: string;
    download_url: string;
    filename: string;
    format: ExportFormat;
    width: number;
    height: number;
    bytes: number;
    label_visible: boolean;
};

/**
 * Ekspor hasil (T-25): run `export` ke server (vision `/v1/export`), lalu memicu unduhan attachment.
 */
export const useExport = defineStore('export', () => {
    const projectId = ref('');
    const format = ref<ExportFormat>('png');
    const quality = ref(90);
    const scale = ref(1);
    const run = shallowRef<Run<ExportResult> | null>(null);
    const result = shallowRef<ExportResult | null>(null);
    const error = ref<string | null>(null);
    let controller = new AbortController();

    const exporting = computed(() => run.value !== null && !isTerminal(run.value.status));

    function init(id: string): void {
        controller.abort();
        controller = new AbortController();
        projectId.value = id;
        run.value = null;
        result.value = null;
        error.value = null;
    }

    function setQuality(value: number): void {
        if (!Number.isFinite(value)) return;
        quality.value = Math.max(60, Math.min(100, Math.round(value)));
    }

    async function startExport(): Promise<void> {
        if (exporting.value || !projectId.value) return;
        error.value = null;
        result.value = null;
        controller.abort();
        controller = new AbortController();
        const signal = controller.signal;

        try {
            const started = await startRun<ExportResult>(projectId.value, 'export', {
                format: format.value,
                quality: quality.value,
                scale: scale.value,
            });
            run.value = started;
            const finished = await pollRun<ExportResult>(started.id, {
                signal,
                onUpdate: (next) => {
                    run.value = next;
                },
            });
            run.value = finished;
            if (finished.status === 'done' && finished.result) {
                result.value = finished.result;
                triggerDownload(finished.result.download_url, finished.result.filename);
            } else if (finished.status === 'failed') {
                error.value = finished.error?.message ?? 'Ekspor gagal.';
            }
        } catch (err) {
            if (err instanceof PollAbortedError) return;
            error.value = err instanceof ApiError ? err.message : 'Ekspor gagal.';
        }
    }

    async function cancel(): Promise<void> {
        if (!run.value || isTerminal(run.value.status)) return;
        try {
            run.value = await cancelRun(run.value.id);
        } catch {
            // Biarkan polling mengakhiri status.
        }
    }

    return {
        projectId,
        format,
        quality,
        scale,
        run,
        result,
        error,
        exporting,
        init,
        setQuality,
        startExport,
        cancel,
    };
});

function triggerDownload(url: string, filename: string): void {
    if (typeof document === 'undefined') return;
    const link = document.createElement('a');
    link.href = url;
    link.download = filename;
    link.rel = 'noopener';
    document.body.appendChild(link);
    link.click();
    link.remove();
}
