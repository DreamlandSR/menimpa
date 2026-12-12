import { ApiError, apiRequest } from '@/lib/api';
import { PollAbortedError, pollRun } from '@/lib/polling';
import { clickSelection, mapSelection, visibleRegions, type Granularity, type TextRegion } from '@/lib/regions';
import { isTerminal, type Run } from '@/types/runs';
import { defineStore } from 'pinia';
import { computed, ref, shallowRef } from 'vue';

export interface DetectionState {
    regions: TextRegion[];
    detect_run: Run | null;
}

export type DetectResult = {
    lines: number;
    words: number;
};

/**
 * Area teks hasil deteksi + pilihan (T-13). Pilihan = status UI (tidak masuk revisi/undo); area yang
 * dihapus/ditimpa nanti tercatat di dokumen sebagai patch/teks (T-16+).
 */
export const useRegions = defineStore('regions', () => {
    const projectId = ref('');
    const regions = shallowRef<TextRegion[]>([]);
    const run = shallowRef<Run<DetectResult> | null>(null);
    const granularity = ref<Granularity>('line');
    const selected = ref<number[]>([]);
    const error = ref<string | null>(null);
    let controller: AbortController | null = null;

    const visible = computed(() => visibleRegions(regions.value, granularity.value));
    const detecting = computed(() => run.value !== null && !isTerminal(run.value.status));
    const detected = computed(() => run.value?.status === 'done' || regions.value.length > 0);
    const selectedSet = computed(() => new Set(selected.value));

    function init(id: string, state: DetectionState): void {
        stop();
        projectId.value = id;
        regions.value = state.regions;
        run.value = state.detect_run as Run<DetectResult> | null;
        selected.value = [];
        error.value = null;
        if (run.value && !isTerminal(run.value.status)) {
            void follow(run.value.id);
        }
    }

    function stop(): void {
        controller?.abort();
        controller = null;
    }

    async function load(): Promise<void> {
        const body = await apiRequest<DetectionState>(
            'GET',
            `/api/v1/projects/${encodeURIComponent(projectId.value)}/regions`,
        );
        if (body) {
            regions.value = body.regions;
            const ids = new Set(visibleRegions(body.regions, granularity.value).map((r) => r.id));
            selected.value = selected.value.filter((id) => ids.has(id));
        }
    }

    async function follow(runId: string): Promise<void> {
        stop();
        const own = new AbortController();
        controller = own;
        try {
            const final = await pollRun<DetectResult>(runId, {
                signal: own.signal,
                onUpdate: (value) => (run.value = value),
            });
            run.value = final;
            if (final.status === 'done') {
                selected.value = [];
                await load();
            }
        } catch (e) {
            if (!(e instanceof PollAbortedError)) {
                error.value = e instanceof ApiError ? e.message : null;
            }
        } finally {
            if (controller === own) controller = null;
        }
    }

    async function detect(): Promise<void> {
        error.value = null;
        try {
            const body = await apiRequest<{ run: Run<DetectResult> }>(
                'POST',
                `/api/v1/projects/${encodeURIComponent(projectId.value)}/detect`,
            );
            if (body) {
                run.value = body.run;
                await follow(body.run.id);
            }
        } catch (e) {
            error.value = e instanceof ApiError ? e.message : null;
        }
    }

    function click(id: number | null, additive = false): void {
        if (id === null) {
            if (!additive) selected.value = [];
            return;
        }
        selected.value = clickSelection(selected.value, id, additive);
    }

    function toggle(id: number): void {
        selected.value = clickSelection(selected.value, id, true);
    }

    function selectAll(): void {
        selected.value = visible.value.map((r) => r.id);
    }

    function clear(): void {
        selected.value = [];
    }

    function setGranularity(next: Granularity): void {
        if (next === granularity.value) return;
        selected.value = mapSelection(regions.value, selected.value, next);
        granularity.value = next;
    }

    return {
        projectId,
        regions,
        run,
        granularity,
        selected,
        error,
        visible,
        detecting,
        detected,
        selectedSet,
        init,
        stop,
        load,
        detect,
        click,
        toggle,
        selectAll,
        clear,
        setGranularity,
    };
});
