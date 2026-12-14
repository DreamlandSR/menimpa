import { ApiError, apiRequest } from '@/lib/api';
import { PollAbortedError, pollRun, startRun } from '@/lib/polling';
import { useEditorDocument } from '@/stores/editorDocument';
import type { TextLayer } from '@/types/document';
import { isTerminal, type Run } from '@/types/runs';
import { defineStore } from 'pinia';
import { computed, ref, shallowRef } from 'vue';

/** Hasil run `style` (App\Runs\Handlers\EstimateStyle). */
export type StyleResult = {
    revision: number | null;
    layers: {
        region_id: number;
        layer_id: string;
        created: boolean;
        low_confidence: boolean;
        reason: string | null;
        font_low_confidence?: boolean;
        font_reason?: string | null;
    }[];
};

export interface StyleNotice {
    created: number;
    updated: number;
    lowConfidence: number;
}

export type EyedropperField = 'fill' | 'stroke' | 'shadow';

export const RENDER_PREVIEW_DEBOUNCE_MS = 600;

interface RenderPreviewResponse {
    asset_id: string;
    url: string;
    width: number;
    height: number;
    font_size: number;
    lines: string[];
    overflow: boolean;
    missing_glyphs: string[];
}

/**
 * Timpa teks (T-20/T-21/T-22): run `style` untuk area terpilih membaca gaya teks asli & mencocokkan font
 * lalu mengisi lapisan teks di dokumen (revisi baru). Setelah selesai editor memuat ulang revisi aktif.
 */
export const useTextStyle = defineStore('textStyle', () => {
    const projectId = ref('');
    const run = shallowRef<Run<StyleResult> | null>(null);
    const notice = ref<StyleNotice | null>(null);
    const error = ref<string | null>(null);
    const fontLowConfidence = ref<Record<string, boolean>>({});
    const activeLayerId = ref<string | null>(null);
    const eyedropper = ref<{ layerId: string; field: EyedropperField } | null>(null);
    const serverOverflow = ref<Record<string, boolean>>({});
    const serverMissingGlyphs = ref<Record<string, string[]>>({});
    const bypassTexture = ref<Record<string, boolean>>({});
    let controller = new AbortController();
    const renderTimers = new Map<string, ReturnType<typeof setTimeout>>();
    const renderControllers = new Map<string, AbortController>();

    const reading = computed(() => run.value !== null && !isTerminal(run.value.status));

    function clearRenderPreviews(): void {
        for (const t of renderTimers.values()) clearTimeout(t);
        renderTimers.clear();
        for (const c of renderControllers.values()) c.abort();
        renderControllers.clear();
    }

    function init(id: string, active: Run<StyleResult> | null): void {
        controller.abort();
        controller = new AbortController();
        clearRenderPreviews();
        projectId.value = id;
        run.value = null;
        notice.value = null;
        error.value = null;
        fontLowConfidence.value = {};
        activeLayerId.value = null;
        eyedropper.value = null;
        serverOverflow.value = {};
        serverMissingGlyphs.value = {};
        bypassTexture.value = {};
        if (active && !isTerminal(active.status)) void follow(active);
    }

    function scheduleRenderPreview(layer: TextLayer): void {
        if (!projectId.value || !layer.text.trim()) return;
        const prevTimer = renderTimers.get(layer.id);
        if (prevTimer) clearTimeout(prevTimer);
        renderControllers.get(layer.id)?.abort();
        renderControllers.delete(layer.id);

        const snapshot = JSON.parse(JSON.stringify(layer)) as TextLayer;
        const timer = setTimeout(() => {
            renderTimers.delete(layer.id);
            const ac = new AbortController();
            renderControllers.set(layer.id, ac);
            void apiRequest<RenderPreviewResponse>('POST', `/api/v1/projects/${projectId.value}/render-preview`, {
                body: { layer: snapshot },
                signal: ac.signal,
            })
                .then((res) => {
                    if (!res || ac.signal.aborted) return;
                    const doc = useEditorDocument();
                    const current = doc.document?.textLayers.find((l) => l.id === layer.id);
                    if (current && current.renderAssetId === null) {
                        doc.setLayerRenderAsset(layer.id, res.asset_id);
                    }
                    serverOverflow.value = { ...serverOverflow.value, [layer.id]: res.overflow };
                    serverMissingGlyphs.value = { ...serverMissingGlyphs.value, [layer.id]: res.missing_glyphs };
                })
                .catch(() => undefined)
                .finally(() => {
                    if (renderControllers.get(layer.id) === ac) renderControllers.delete(layer.id);
                });
        }, RENDER_PREVIEW_DEBOUNCE_MS);
        renderTimers.set(layer.id, timer);
    }

    function selectLayer(id: string | null): void {
        activeLayerId.value = id;
    }

    function toggleBypassTexture(layerId: string): void {
        bypassTexture.value = { ...bypassTexture.value, [layerId]: !bypassTexture.value[layerId] };
    }

    function toggleEyedropper(layerId: string, field: EyedropperField): void {
        if (eyedropper.value?.layerId === layerId && eyedropper.value.field === field) {
            eyedropper.value = null;
            return;
        }
        eyedropper.value = { layerId, field };
    }

    function cancelEyedropper(): void {
        eyedropper.value = null;
    }

    async function updateLayer(layerId: string, action: string, mutate: (layer: TextLayer) => void): Promise<void> {
        const doc = useEditorDocument();
        await doc.commit(action, (draft) => {
            const layer = draft.textLayers.find((l) => l.id === layerId);
            if (!layer) return;
            mutate(layer);
            layer.renderAssetId = null;
        });
        const updated = doc.document?.textLayers.find((l) => l.id === layerId);
        if (updated) scheduleRenderPreview(updated);
    }

    async function applyEyedropper(hex: string): Promise<void> {
        const target = eyedropper.value;
        if (!target) return;
        eyedropper.value = null;
        await updateLayer(target.layerId, 'text.edit', (layer) => {
            if (target.field === 'fill') {
                layer.fill = hex;
            } else if (target.field === 'stroke') {
                layer.stroke = { color: hex, width: layer.stroke?.width ?? 3 };
            } else if (target.field === 'shadow') {
                layer.shadow = {
                    color: hex,
                    dx: layer.shadow?.dx ?? 2,
                    dy: layer.shadow?.dy ?? 2,
                    blur: layer.shadow?.blur ?? 2,
                };
            }
        });
    }

    async function deleteLayer(layerId: string): Promise<void> {
        if (activeLayerId.value === layerId) activeLayerId.value = null;
        if (eyedropper.value?.layerId === layerId) eyedropper.value = null;
        await useEditorDocument().commit('text.delete', (draft) => {
            draft.textLayers = draft.textLayers.filter((l) => l.id !== layerId);
        });
    }

    async function chooseFont(layerId: string, fontId: string): Promise<void> {
        await updateLayer(layerId, 'font', (layer) => {
            layer.font = { ...layer.font, id: fontId };
        });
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
            const docLayers = useEditorDocument().document?.textLayers ?? [];
            for (const l of docLayers) {
                if (l.renderAssetId === null) scheduleRenderPreview(l);
            }
            const layers = final.result.layers;
            const lowFonts: Record<string, boolean> = { ...fontLowConfidence.value };
            for (const l of layers) {
                lowFonts[l.layer_id] = Boolean(l.font_low_confidence);
            }
            fontLowConfidence.value = lowFonts;
            notice.value = {
                created: layers.filter((l) => l.created).length,
                updated: layers.filter((l) => !l.created).length,
                lowConfidence: layers.filter((l) => l.low_confidence).length,
            };
        } catch (e) {
            if (!(e instanceof PollAbortedError)) error.value = e instanceof ApiError ? e.message : null;
        }
    }

    return {
        projectId,
        run,
        notice,
        error,
        fontLowConfidence,
        activeLayerId,
        eyedropper,
        serverOverflow,
        serverMissingGlyphs,
        bypassTexture,
        reading,
        init,
        overwrite,
        chooseFont,
        selectLayer,
        toggleBypassTexture,
        toggleEyedropper,
        cancelEyedropper,
        applyEyedropper,
        updateLayer,
        deleteLayer,
        scheduleRenderPreview,
        clearRenderPreviews,
    };
});
