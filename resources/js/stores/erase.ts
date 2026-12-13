import { ApiError } from '@/lib/api';
import {
    eraseAllParams,
    eraseMaskParams,
    eraseParams,
    preloadPatches,
    type EraseMaskResult,
    type EraseMethod,
    type EraseResult,
    type ErasingState,
    type RefineResult,
} from '@/lib/erase';
import { PollAbortedError, pollRun, startRun } from '@/lib/polling';
import { useEditorDocument } from '@/stores/editorDocument';
import { useRegions } from '@/stores/regions';
import { isTerminal, type Run } from '@/types/runs';
import { defineStore } from 'pinia';
import { computed, ref, shallowRef } from 'vue';

export type EraseNotice = 'done' | 'remasked' | 'refined' | 'superseded' | 'refine_failed';

type AnyEraseResult = EraseResult | EraseMaskResult;

/**
 * Hapus teks (T-16): run `erase` (hasil cepat langsung jadi revisi baru), lalu run `refine` per kelompok
 * Otomatis dipantau sampai LaMa selesai ("sedang dihaluskan…"). Setiap run yang mengubah dokumen membuat
 * editor memuat ulang revisi aktif dari server.
 *
 * T-17: Hapus ulang (run `erase_mask`, masker kuas) memakai jalur yang sama; `remasked` = jumlah tambalan dan
 * area yang dipulihkan.
 */
export const useErase = defineStore('erase', () => {
    const projectId = ref('');
    /** Metode pilihan per area (id area → metode); area tanpa pilihan memakai Otomatis. */
    const methods = ref<Record<number, EraseMethod>>({});
    const allMethod = ref<EraseMethod>('auto');
    /** Warna untuk Warna rata; null = ambil warna latar otomatis. */
    const flatColor = ref<string | null>(null);
    const run = shallowRef<Run<AnyEraseResult> | null>(null);
    /** Jumlah area yang dipulihkan oleh Hapus ulang terakhir. */
    const restores = ref(0);
    /** Pilihan metode untuk Hapus ulang (panel Kuas masker). */
    const remaskMethod = ref<EraseMethod>('auto');
    const refining = ref<string[]>([]);
    const notice = ref<EraseNotice | null>(null);
    const patches = ref(0);
    const error = ref<string | null>(null);
    const refineError = ref<string | null>(null);
    let controller = new AbortController();

    const erasing = computed(() => run.value !== null && !isTerminal(run.value.status));

    function init(id: string, state: ErasingState): void {
        controller.abort();
        controller = new AbortController();
        projectId.value = id;
        methods.value = {};
        run.value = null;
        refining.value = [];
        notice.value = null;
        error.value = null;
        refineError.value = null;
        const active = [state.erase_run, state.erase_mask_run ?? null].find((r) => r && !isTerminal(r.status));
        if (active) {
            void follow(active);
        }
        for (const refine of state.refine_runs) {
            if (!isTerminal(refine.status)) void followRefine(refine.id);
        }
    }

    function methodOf(id: number): EraseMethod {
        return methods.value[id] ?? 'auto';
    }

    function setMethod(id: number, method: EraseMethod): void {
        methods.value = { ...methods.value, [id]: method };
    }

    async function erase(ids: readonly number[]): Promise<void> {
        if (ids.length === 0) return;
        await launch(eraseParams(ids, methodOf, flatColor.value));
    }

    async function eraseAll(): Promise<void> {
        await launch(eraseAllParams(allMethod.value, flatColor.value));
    }

    /** Hapus ulang: terapkan masker kuas (hanya area yang berubah). */
    async function eraseMask(): Promise<void> {
        await launch(eraseMaskParams(remaskMethod.value, flatColor.value), 'erase_mask');
    }

    function setRemaskMethod(method: EraseMethod): void {
        remaskMethod.value = method;
    }

    async function launch(params: Record<string, unknown>, type: 'erase' | 'erase_mask' = 'erase'): Promise<void> {
        if (erasing.value) return;
        error.value = null;
        notice.value = null;
        try {
            const started = await startRun<AnyEraseResult>(projectId.value, type, params);
            await follow(started);
        } catch (e) {
            if (!(e instanceof PollAbortedError)) error.value = e instanceof ApiError ? e.message : null;
        }
    }

    async function follow(started: Run<AnyEraseResult>): Promise<void> {
        run.value = started;
        try {
            const final = await pollRun<AnyEraseResult>(started.id, {
                signal: controller.signal,
                onUpdate: (value) => (run.value = value),
            });
            run.value = final;
            if (final.status === 'failed') {
                error.value = final.error?.message ?? null;
                return;
            }
            if (final.status !== 'done' || !final.result) return;
            const result = final.result;
            patches.value = result.patches;
            restores.value = 'restores' in result ? result.restores : 0;
            await useEditorDocument().resync((state) => preloadPatches(state.document));
            // Status diumumkan setelah kanvas menampilkan hasilnya.
            notice.value = final.type === 'erase_mask' ? 'remasked' : 'done';
            if ('detected_lines' in result && result.detected_lines !== null) await useRegions().load();
            for (const id of result.refine_run_ids) void followRefine(id);
        } catch (e) {
            if (!(e instanceof PollAbortedError)) error.value = e instanceof ApiError ? e.message : null;
        }
    }

    async function followRefine(id: string): Promise<void> {
        if (refining.value.includes(id)) return;
        refining.value = [...refining.value, id];
        try {
            // LaMa butuh beberapa detik: jeda polling awal 1 dtk (lib/polling.ts).
            const final = await pollRun<RefineResult>(id, { signal: controller.signal, initialInterval: 1000 });
            if (final.status === 'done') {
                await useEditorDocument().resync((state) => preloadPatches(state.document));
                notice.value = 'refined';
            } else if (final.status === 'superseded') {
                notice.value = 'superseded';
            } else if (final.status === 'failed') {
                refineError.value = final.error?.message ?? '';
                notice.value = 'refine_failed';
            }
        } catch (e) {
            if (!(e instanceof PollAbortedError)) {
                refineError.value = e instanceof ApiError ? e.message : '';
                notice.value = 'refine_failed';
            }
        } finally {
            refining.value = refining.value.filter((item) => item !== id);
        }
    }

    function setAllMethod(method: EraseMethod): void {
        allMethod.value = method;
    }

    function setFlatColor(value: string | null): void {
        flatColor.value = value;
    }

    return {
        projectId,
        methods,
        allMethod,
        flatColor,
        remaskMethod,
        restores,
        run,
        refining,
        notice,
        patches,
        error,
        refineError,
        erasing,
        init,
        methodOf,
        setMethod,
        setAllMethod,
        setFlatColor,
        erase,
        eraseAll,
        eraseMask,
        setRemaskMethod,
        followRefine,
    };
});
