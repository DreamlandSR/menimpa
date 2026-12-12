import { ApiError, apiRequest } from '@/lib/api';
import { PollAbortedError, pollRun } from '@/lib/polling';
import {
    clickSelection,
    isEditable,
    mapSelection,
    visibleRegions,
    type Granularity,
    type Point,
    type TextRegion,
} from '@/lib/regions';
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

interface RegionsReply {
    regions: TextRegion[];
    region_id?: number;
    region_ids?: number[];
}

/** Pesan status singkat setelah perubahan berhasil (kunci `editor.regions.*`). */
export type RegionNotice = 'added' | 'saved' | 'deleted' | 'merged' | 'splitted';

/**
 * Area teks hasil deteksi + pilihan (T-13) dan perubahan manual (T-14). Pilihan = status UI (tidak masuk
 * revisi/undo); area yang dihapus/ditimpa nanti tercatat di dokumen sebagai patch/teks (T-16+).
 * Semua perubahan dikirim berurutan; jawaban server (daftar lengkap) menggantikan state.
 */
export const useRegions = defineStore('regions', () => {
    const projectId = ref('');
    const regions = shallowRef<TextRegion[]>([]);
    const run = shallowRef<Run<DetectResult> | null>(null);
    const granularity = ref<Granularity>('line');
    const selected = ref<number[]>([]);
    const error = ref<string | null>(null);
    const notice = ref<RegionNotice | null>(null);
    const drawing = ref(false);
    const saving = ref(false);
    /** Naik setiap perubahan selesai (berhasil atau gagal); kanvas membuang draf seret pegangan. */
    const version = ref(0);
    let controller: AbortController | null = null;
    let queue: Promise<unknown> = Promise.resolve();

    const visible = computed(() => visibleRegions(regions.value, granularity.value));
    const detecting = computed(() => run.value !== null && !isTerminal(run.value.status));
    const detected = computed(() => run.value?.status === 'done' || regions.value.length > 0);
    const selectedSet = computed(() => new Set(selected.value));
    const byId = computed(() => new Map(regions.value.map((r) => [r.id, r])));
    /** Area terpilih yang dapat diubah (bukan kata). */
    const selectedEditable = computed(() =>
        selected.value.map((id) => byId.value.get(id)).filter((r): r is TextRegion => isEditable(r)),
    );
    /** Satu-satunya area terpilih bila dapat diubah: titik sudutnya diberi pegangan di kanvas. */
    const active = computed(() => (selected.value.length === 1 ? (selectedEditable.value[0] ?? null) : null));
    const canMerge = computed(
        () => selected.value.length >= 2 && selectedEditable.value.length === selected.value.length,
    );

    function init(id: string, state: DetectionState): void {
        stop();
        projectId.value = id;
        regions.value = state.regions;
        run.value = state.detect_run as Run<DetectResult> | null;
        selected.value = [];
        error.value = null;
        notice.value = null;
        drawing.value = false;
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

    const base = () => `/api/v1/projects/${encodeURIComponent(projectId.value)}/regions`;

    /** Jalankan satu perubahan setelah perubahan sebelumnya selesai; galat ditampilkan di panel. */
    function mutate(
        request: () => Promise<RegionsReply | null>,
        after: (reply: RegionsReply) => void,
        done: RegionNotice,
    ): Promise<boolean> {
        const job = queue.then(async () => {
            saving.value = true;
            error.value = null;
            notice.value = null;
            try {
                const reply = await request();
                if (!reply) return false;
                regions.value = reply.regions;
                after(reply);
                const ids = new Set(visibleRegions(reply.regions, granularity.value).map((r) => r.id));
                selected.value = selected.value.filter((id) => ids.has(id));
                notice.value = done;
                return true;
            } catch (e) {
                error.value = e instanceof ApiError ? e.message : null;
                return false;
            } finally {
                saving.value = false;
                version.value++;
            }
        });
        queue = job.catch(() => undefined);
        return job;
    }

    function add(polygon: Point[], text: string | null = null): Promise<boolean> {
        drawing.value = false;
        return mutate(
            () => apiRequest<RegionsReply>('POST', base(), { polygon, text }),
            (reply) => {
                // Area manual tidak punya kata: tampil di kedua mode; tetap pilih agar langsung bisa diatur.
                selected.value = reply.region_id === undefined ? [] : [reply.region_id];
            },
            'added',
        );
    }

    function update(id: number, changes: { polygon?: Point[]; text?: string | null }): Promise<boolean> {
        return mutate(
            () => apiRequest<RegionsReply>('PATCH', `${base()}/${id}`, changes),
            () => undefined,
            'saved',
        );
    }

    function remove(id: number): Promise<boolean> {
        return mutate(
            () => apiRequest<RegionsReply>('DELETE', `${base()}/${id}`),
            () => (selected.value = selected.value.filter((s) => s !== id)),
            'deleted',
        );
    }

    function merge(): Promise<boolean> {
        const ids = [...selected.value];
        return mutate(
            () => apiRequest<RegionsReply>('POST', `${base()}/merge`, { region_ids: ids }),
            (reply) => {
                granularity.value = 'line';
                selected.value = reply.region_id === undefined ? [] : [reply.region_id];
            },
            'merged',
        );
    }

    function split(id: number): Promise<boolean> {
        return mutate(
            () => apiRequest<RegionsReply>('POST', `${base()}/${id}/split`),
            (reply) => (selected.value = reply.region_ids ?? []),
            'splitted',
        );
    }

    function setDrawing(on: boolean): void {
        drawing.value = on;
        if (on) error.value = null;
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
        notice,
        drawing,
        saving,
        version,
        visible,
        byId,
        selectedEditable,
        active,
        canMerge,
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
        setDrawing,
        add,
        update,
        remove,
        merge,
        split,
    };
});
