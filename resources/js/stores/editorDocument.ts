/**
 * Store dokumen editor + riwayat (ARSITEKTUR §3 `stores/editorDocument.ts`).
 *
 * Server adalah sumber kebenaran riwayat (bertahan setelah muat ulang, US-13); store menyimpan:
 * - `confirmed`: keadaan terakhir dari server (seq, dokumen, ringkasan undo/redo);
 * - `history`: yang ditampilkan — sama dengan `confirmed`, atau dokumen optimistis saat simpan masih berjalan.
 *
 * Semua permintaan dijalankan berurutan (satu antrean) dengan `base_seq` = seq terkonfirmasi saat giliran tiba,
 * jadi aksi cepat berturut-turut tidak saling bentrok. 409 membawa keadaan terbaru → editor langsung selaras.
 */
import { ApiError, apiRequest } from '@/lib/api';
import { fill } from '@/lib/format';
import type { EditorDocument } from '@/types/document';
import type { EditorStrings, HistoryState } from '@/types/editor';
import { defineStore } from 'pinia';
import { computed, ref, shallowRef, toRaw } from 'vue';

type HistoryResponse = { history: HistoryState };

function cloneDocument(document: EditorDocument): EditorDocument {
    // Props Inertia bersifat reaktif (Proxy): structuredClone menolak Proxy, jadi salin objek aslinya.
    return structuredClone(toRaw(document));
}

function historyFrom(error: unknown): HistoryState | null {
    if (!(error instanceof ApiError) || error.status !== 409) {
        return null;
    }
    const payload = error.payload as Partial<HistoryResponse> | null;
    return payload?.history ?? null;
}

export const useEditorDocument = defineStore('editorDocument', () => {
    const projectId = ref('');
    const strings = shallowRef<EditorStrings | null>(null);
    const confirmed = shallowRef<HistoryState | null>(null);
    const history = shallowRef<HistoryState | null>(null);
    const pending = ref(0);
    const error = ref<string | null>(null);
    /** Kalimat untuk region aria-live editor. */
    const announcement = ref('');

    let queue: Promise<unknown> = Promise.resolve();

    const document = computed(() => history.value?.document ?? null);
    const seq = computed(() => confirmed.value?.seq ?? 0);
    const busy = computed(() => pending.value > 0);
    const canUndo = computed(() => !!confirmed.value?.undo.available);
    const canRedo = computed(() => !!confirmed.value?.redo.available);

    function actionLabel(key: string | null): string {
        const actions = strings.value?.actions ?? {};
        return (key && actions[key]) || actions.unknown || key || '';
    }

    function init(id: string, state: HistoryState, editorStrings: EditorStrings): void {
        projectId.value = id;
        strings.value = editorStrings;
        confirmed.value = state;
        history.value = state;
        error.value = null;
        announcement.value = '';
        pending.value = 0;
        queue = Promise.resolve();
    }

    function adopt(state: HistoryState): void {
        confirmed.value = state;
        // Jangan menimpa dokumen optimistis milik aksi yang masih mengantre.
        if (pending.value <= 1) {
            history.value = state;
        }
    }

    function enqueue<T>(task: () => Promise<T>): Promise<T> {
        pending.value++;
        const run = queue.then(task).finally(() => {
            pending.value--;
        });
        queue = run.catch(() => undefined);
        return run;
    }

    function fail(e: unknown): void {
        const latest = historyFrom(e);
        const messages = strings.value?.errors;
        if (latest) {
            confirmed.value = latest;
            history.value = latest;
            error.value =
                e instanceof ApiError && e.code in (messages ?? {})
                    ? messages![e.code as keyof EditorStrings['errors']]
                    : (e as ApiError).message;
            return;
        }
        // Galat lain (validasi, jaringan): kembali ke versi tersimpan terakhir.
        history.value = confirmed.value;
        error.value = messages?.save_failed ?? (e instanceof Error ? e.message : String(e));
    }

    /**
     * Terapkan aksi pada salinan dokumen, tampilkan segera, lalu simpan sebagai revisi baru.
     * `action` = kunci aksi (lang/id/editor.php `actions`). Mengembalikan true bila tersimpan.
     */
    function commit(action: string, mutate: (draft: EditorDocument) => void): Promise<boolean> {
        const base = history.value;
        if (!base) {
            return Promise.resolve(false);
        }
        const draft = cloneDocument(base.document);
        mutate(draft);
        history.value = { ...base, document: draft };
        error.value = null;
        if (strings.value) {
            announcement.value = strings.value.status.saving;
        }

        return enqueue(async () => {
            try {
                const body = await apiRequest<HistoryResponse>(
                    'POST',
                    `/api/v1/projects/${projectId.value}/revisions`,
                    {
                        base_seq: confirmed.value?.seq ?? 0,
                        action,
                        document: draft,
                    },
                );
                if (body) {
                    adopt(body.history);
                }
                announcement.value = '';
                return true;
            } catch (e) {
                fail(e);
                return false;
            }
        });
    }

    function disableLabel(acknowledgement: string): Promise<boolean> {
        error.value = null;
        return enqueue(async () => {
            try {
                const body = await apiRequest<HistoryResponse>(
                    'POST',
                    `/api/v1/projects/${projectId.value}/label/disable`,
                    {
                        confirm: true,
                        acknowledgement,
                        base_seq: confirmed.value?.seq ?? 0,
                    },
                );
                if (body) {
                    adopt(body.history);
                }
                return true;
            } catch (e) {
                fail(e);
                return false;
            }
        });
    }

    function move(direction: 'undo' | 'redo'): Promise<boolean> {
        error.value = null;
        return enqueue(async () => {
            const before = confirmed.value;
            const allowed = direction === 'undo' ? before?.undo.available : before?.redo.available;
            if (!before || !allowed) {
                return false;
            }
            // Aksi yang dibatalkan/diulang = aksi revisi aktif (undo) atau revisi berikutnya (redo).
            const named = direction === 'undo' ? before.undo.action : before.redo.action;
            try {
                const body = await apiRequest<HistoryResponse>(
                    'POST',
                    `/api/v1/projects/${projectId.value}/history/${direction}`,
                    { base_seq: before.seq },
                );
                if (body) {
                    adopt(body.history);
                }
                if (strings.value) {
                    const template = direction === 'undo' ? strings.value.status.undone : strings.value.status.redone;
                    announcement.value = fill(template, { action: actionLabel(named) });
                }
                return true;
            } catch (e) {
                fail(e);
                return false;
            }
        });
    }

    /**
     * Muat ulang keadaan dari server (mis. setelah run menghasilkan revisi baru). `prepare` dijalankan sebelum
     * keadaan baru dipakai, mis. memuat gambar patch dulu agar kanvas tidak sempat menampilkan teks asli.
     */
    function resync(prepare?: (state: HistoryState) => Promise<unknown>): Promise<boolean> {
        return enqueue(async () => {
            try {
                const body = await apiRequest<HistoryResponse>('GET', `/api/v1/projects/${projectId.value}`);
                if (body) {
                    if (prepare) await prepare(body.history);
                    adopt(body.history);
                }
                return true;
            } catch (e) {
                fail(e);
                return false;
            }
        });
    }

    function setLayerRenderAsset(layerId: string, assetId: string): void {
        const current = history.value;
        if (!current) return;
        const idx = current.document.textLayers.findIndex((l) => l.id === layerId);
        if (idx === -1) return;
        const draft = cloneDocument(current.document);
        draft.textLayers[idx]!.renderAssetId = assetId;
        history.value = { ...current, document: draft };
    }

    return {
        projectId,
        confirmed,
        history,
        document,
        seq,
        busy,
        canUndo,
        canRedo,
        error,
        announcement,
        actionLabel,
        init,
        commit,
        disableLabel,
        undo: () => move('undo'),
        redo: () => move('redo'),
        resync,
        setLayerRenderAsset,
    };
});
