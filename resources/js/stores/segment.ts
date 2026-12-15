import { ApiError, apiRequest } from '@/lib/api';
import { renderMask } from '@/lib/mask';
import { useBrush } from '@/stores/brush';
import { useErase } from '@/stores/erase';
import type { EraseMethod } from '@/lib/erase';
import { defineStore } from 'pinia';
import { ref, shallowRef } from 'vue';

export type SegmentMode = 'add' | 'remove' | 'box';

export interface SegmentPoint {
    x: number;
    y: number;
    label: 0 | 1;
}

export interface SegmentMaskResult {
    id: string;
    width: number;
    height: number;
    url: string;
    iou: number | null;
    area_px: number | null;
}

type EmbedResponse = { ready: boolean; asset_id: string; cached: boolean };
type PredictResponse = {
    asset: { id: string; width: number; height: number; url: string };
    iou: number | null;
    area_px: number | null;
};

/**
 * Pilih objek dengan klik/kotak (MobileSAM, T-27, US-11).
 * Menghitung embedding sekali per gambar, memprediksi masker dari titik +/- & kotak, lalu dapat
 * dikirim ke masker kuas (T-17) untuk dirapikan atau langsung dihapus (`erase_mask`).
 */
export const useSegment = defineStore('segment', () => {
    const projectId = ref('');
    const active = ref(false);
    const mode = ref<SegmentMode>('add');
    const points = ref<SegmentPoint[]>([]);
    const box = ref<[number, number, number, number] | null>(null);
    const embedded = ref(false);
    const embedding = ref(false);
    const predicting = ref(false);
    const mask = shallowRef<SegmentMaskResult | null>(null);
    const overlay = shallowRef<HTMLCanvasElement | null>(null);
    const eraseMethod = ref<EraseMethod>('auto');
    const error = ref<string | null>(null);
    let predictTicket = 0;

    function init(id: string): void {
        projectId.value = id;
        active.value = false;
        mode.value = 'add';
        points.value = [];
        box.value = null;
        embedded.value = false;
        embedding.value = false;
        predicting.value = false;
        mask.value = null;
        overlay.value = null;
        error.value = null;
        predictTicket++;
    }

    async function ensureEmbedded(): Promise<boolean> {
        if (embedded.value) return true;
        if (!projectId.value || embedding.value) return false;
        embedding.value = true;
        error.value = null;
        try {
            await apiRequest<EmbedResponse>('POST', `/api/v1/projects/${projectId.value}/segment/embed`);
            embedded.value = true;
            return true;
        } catch (e) {
            error.value = e instanceof ApiError ? e.message : 'Gagal menyiapkan segmentasi objek.';
            return false;
        } finally {
            embedding.value = false;
        }
    }

    async function activate(nextMode: SegmentMode = 'add'): Promise<void> {
        active.value = true;
        mode.value = nextMode;
        await ensureEmbedded();
    }

    function deactivate(): void {
        active.value = false;
    }

    async function addPoint(x: number, y: number, label: 0 | 1): Promise<void> {
        points.value = [...points.value, { x: Math.round(x), y: Math.round(y), label }];
        await predict();
    }

    async function setBox(next: [number, number, number, number]): Promise<void> {
        box.value = next.map((v) => Math.round(v)) as [number, number, number, number];
        await predict();
    }

    async function undoPrompt(): Promise<void> {
        if (points.value.length > 0) {
            points.value = points.value.slice(0, -1);
        } else if (box.value !== null) {
            box.value = null;
        }
        if (points.value.length === 0 && box.value === null) {
            mask.value = null;
            overlay.value = null;
            error.value = null;
            return;
        }
        await predict();
    }

    function clear(): void {
        points.value = [];
        box.value = null;
        mask.value = null;
        overlay.value = null;
        error.value = null;
        predictTicket++;
    }

    async function predict(): Promise<void> {
        if (!projectId.value || (points.value.length === 0 && box.value === null)) return;
        const ticket = ++predictTicket;
        predicting.value = true;
        error.value = null;
        try {
            const res = await apiRequest<PredictResponse>(
                'POST',
                `/api/v1/projects/${projectId.value}/segment/predict`,
                {
                    points: points.value,
                    box: box.value,
                },
            );
            if (!res || ticket !== predictTicket) return;
            embedded.value = true;
            mask.value = {
                ...res.asset,
                iou: res.iou,
                area_px: res.area_px,
            };
            const canvas = await renderMask(res.asset.url, 'blue', 'fill');
            if (ticket === predictTicket) {
                overlay.value = canvas;
            }
        } catch (e) {
            if (ticket === predictTicket) {
                error.value = e instanceof ApiError ? e.message : 'Gagal memilih objek.';
            }
        } finally {
            if (ticket === predictTicket) {
                predicting.value = false;
            }
        }
    }

    async function applyToBrush(): Promise<boolean> {
        if (!mask.value) return false;
        const brush = useBrush();
        const ok = await brush.applyExternalMask(mask.value.url);
        if (ok) {
            clear();
            active.value = false;
            brush.setTool('add');
        }
        return ok;
    }

    async function eraseObject(): Promise<void> {
        if (!mask.value) return;
        const brush = useBrush();
        const ok = await brush.applyExternalMask(mask.value.url);
        if (!ok) return;
        clear();
        active.value = false;
        const erase = useErase();
        erase.remaskMethod = eraseMethod.value;
        await erase.eraseMask();
    }

    return {
        projectId,
        active,
        mode,
        points,
        box,
        embedded,
        embedding,
        predicting,
        mask,
        overlay,
        eraseMethod,
        error,
        init,
        activate,
        deactivate,
        addPoint,
        setBox,
        undoPrompt,
        clear,
        predict,
        applyToBrush,
        eraseObject,
    };
});
