<script setup lang="ts">
import AppFooter from '@/components/AppFooter.vue';
import BrushPanel from '@/components/editor/BrushPanel.vue';
import ConfirmDialog from '@/components/ConfirmDialog.vue';
import EditorCanvas from '@/components/editor/EditorCanvas.vue';
import EditorPanel from '@/components/editor/EditorPanel.vue';
import EditorToolbar from '@/components/editor/EditorToolbar.vue';
import ErasePanel from '@/components/editor/ErasePanel.vue';
import ExportPanel from '@/components/editor/ExportPanel.vue';
import LabelPanel from '@/components/editor/LabelPanel.vue';
import MaskPanel from '@/components/editor/MaskPanel.vue';
import RegionsPanel from '@/components/editor/RegionsPanel.vue';
import SegmentPanel from '@/components/editor/SegmentPanel.vue';
import TextLayersPanel from '@/components/editor/TextLayersPanel.vue';
import RemainingTime from '@/components/RemainingTime.vue';
import { ApiError, apiRequest } from '@/lib/api';
import { fill, formatDate } from '@/lib/format';
import { renderMask } from '@/lib/mask';
import { historyShortcut, isHoldOriginalKey } from '@/lib/shortcuts';
import { centerOf, centerOn, fitView, zoomAt, zoomBy, ZOOM_STEP, type Size, type View } from '@/lib/viewport';
import type { ErasingState } from '@/lib/erase';
import { useBrush } from '@/stores/brush';
import { useEditorDocument } from '@/stores/editorDocument';
import { useErase } from '@/stores/erase';
import { useExport } from '@/stores/export';
import { useMask } from '@/stores/mask';
import { useRegions, type DetectionState } from '@/stores/regions';
import { useSegment } from '@/stores/segment';
import { useTextStyle, type StyleResult } from '@/stores/textStyle';
import type { CanvasRegion, EditorStrings, HistoryState } from '@/types/editor';
import type { FontInfo, FontsStrings } from '@/types/fonts';
import type { Run, RunStrings } from '@/types/runs';
import type { ProjectStrings, ProjectSummary } from '@/types/projects';
import { Head, Link } from '@inertiajs/vue3';
import { computed, onBeforeUnmount, onMounted, ref, shallowRef, useId, watch } from 'vue';

const props = defineProps<{
    project: ProjectSummary;
    history: HistoryState;
    strings: ProjectStrings;
    editorStrings: EditorStrings;
    detection: DetectionState;
    autoDetect: boolean;
    maskDilate: number;
    erasing: ErasingState;
    styling?: Run<StyleResult> | null;
    fonts?: FontInfo[];
    fontStrings?: FontsStrings | null;
    runStrings: RunStrings;
}>();

const editor = useEditorDocument();
editor.init(props.project.id, props.history, props.editorStrings);

const regions = useRegions();
regions.init(props.project.id, props.detection);
const canvasRegions = computed<CanvasRegion[]>(() =>
    regions.visible.map((r) => ({
        id: r.id,
        polygon: r.polygon,
        selected: regions.selectedSet.has(r.id),
        kind: r.granularity,
    })),
);

// ---- hapus teks (T-16) ----
const erase = useErase();
erase.init(props.project.id, props.erasing);

// ---- ekspor (T-25) ----
const exp = useExport();
exp.init(props.project.id);

// ---- pilih objek (MobileSAM, T-27) ----
const segment = useSegment();
segment.init(props.project.id);

// ---- timpa teks: gaya → lapisan teks (T-20) ----
const textStyle = useTextStyle();
textStyle.init(props.project.id, props.styling ?? null);

// ---- masker teks (T-15) ----
const mask = useMask();
mask.init(props.project.id, props.maskDilate);
/** Pratinjau dibuat ulang saat lapisan dinyalakan, pilihan/pelebaran berubah, atau area selesai diubah. */
const maskRequest = computed(() =>
    mask.visible ? `${regions.selected.join(',')}|${mask.dilate}|${regions.version}` : 'off',
);
let maskTimer: ReturnType<typeof setTimeout> | undefined;
watch(maskRequest, (key) => {
    clearTimeout(maskTimer);
    if (key === 'off') {
        void mask.build([]);
        return;
    }
    if (regions.selected.length > 0) mask.schedule();
    maskTimer = setTimeout(() => void mask.build(regions.selected), 300);
});
const maskCanvas = shallowRef<HTMLCanvasElement | null>(null);
let maskPaint = 0;
watch(
    () => [mask.visible ? (mask.result?.url ?? null) : null, mask.color, mask.style] as const,
    async ([url, color, style]) => {
        const mine = ++maskPaint;
        if (url === null) {
            maskCanvas.value = null;
            return;
        }
        const canvas = await renderMask(url, color, style);
        if (mine === maskPaint) maskCanvas.value = canvas;
    },
);

const s = computed(() => props.editorStrings);
const image = computed(() => ({ width: props.project.width, height: props.project.height }));

// ---- kuas masker (T-17) ----
const brush = useBrush();
brush.init(props.project.id, image.value, props.editorStrings.brush);
/** Tambah/Kurangi butuh masker hapus di kanvas kerja; dimuat ulang saat dokumen (undo/redo/run) mengubahnya. */
const editingMask = computed(() => brush.tool === 'add' || brush.tool === 'subtract');
watch(
    () => [editingMask.value, editor.document] as const,
    ([on, document]) => {
        if (on) void brush.sync(document);
    },
);
watch(
    () => [mask.color, mask.style] as const,
    ([color, style]) => brush.setTint(color, style),
    { immediate: true },
);
const canvasMask = computed(() => (editingMask.value ? brush.overlay : maskCanvas.value));
const canvasBrush = computed(() => (brush.tool ? { tool: brush.tool, size: brush.size } : null));

// ---- tampilan (zoom/geser) ----
const containerSize = ref<Size>({ width: 0, height: 0 });
const view = ref<View>({ scale: 1, x: 0, y: 0 });
/** Selama true, tampilan menyesuaikan diri saat wadah berubah ukuran (mis. rotasi ponsel). */
const autoFit = ref(true);
const imageState = ref<'loading' | 'ready' | 'error'>('loading');

function onResize(size: Size): void {
    containerSize.value = size;
    if (autoFit.value) {
        view.value = fitView(size, image.value);
    }
}

function setView(next: View): void {
    autoFit.value = false;
    view.value = next;
}

function screenCenter() {
    return { x: containerSize.value.width / 2, y: containerSize.value.height / 2 };
}

function fit(): void {
    autoFit.value = true;
    view.value = fitView(containerSize.value, image.value);
}

function onLabelMove(x: number, y: number): void {
    void editor.commit('label.move', (doc) => {
        doc.label.x = x;
        doc.label.y = y;
    });
}

const center = computed(() => centerOf(view.value, containerSize.value));
const centerXId = useId();
const centerYId = useId();

function onCenterInput(axis: 'x' | 'y', event: Event): void {
    const value = Number((event.target as HTMLInputElement).value);
    if (!Number.isFinite(value)) return;
    const point = {
        ...center.value,
        [axis]: Math.min(Math.max(value, 0), axis === 'x' ? image.value.width : image.value.height),
    };
    setView(centerOn(view.value, containerSize.value, point));
}

// ---- bandingkan ----
const comparing = ref(false);
const split = ref(50);
const holding = ref(false);
const splitId = useId();

// ---- riwayat & pintasan ----
const undoLabel = computed(() => (editor.canUndo ? editor.actionLabel(editor.confirmed?.undo.action ?? null) : null));
const redoLabel = computed(() => (editor.canRedo ? editor.actionLabel(editor.confirmed?.redo.action ?? null) : null));
const labelText = computed(() => {
    const key = editor.document?.label.textKey ?? 'editan_parodi';
    return s.value.label_texts[key] ?? key;
});

function onKeydown(event: KeyboardEvent): void {
    if (event.key === 'Escape' && brush.tool) {
        event.preventDefault();
        brush.setTool(null);
        return;
    }
    if (event.key === 'Escape' && regions.drawing) {
        event.preventDefault();
        regions.setDrawing(false);
        return;
    }
    const command = historyShortcut(event);
    if (command) {
        event.preventDefault();
        void (command === 'undo' ? editor.undo() : editor.redo());
        return;
    }
    if (isHoldOriginalKey(event)) {
        event.preventDefault();
        if (!event.repeat) holding.value = true;
    }
}

function onKeyup(event: KeyboardEvent): void {
    if (event.key === ' ') holding.value = false;
}

function release(): void {
    holding.value = false;
}

onMounted(() => {
    window.addEventListener('keydown', onKeydown);
    window.addEventListener('keyup', onKeyup);
    window.addEventListener('blur', release);
});
onBeforeUnmount(() => {
    window.removeEventListener('keydown', onKeydown);
    window.removeEventListener('keyup', onKeyup);
    window.removeEventListener('blur', release);
    regions.stop();
    clearTimeout(maskTimer);
    mask.stop();
});

const panelOpen = ref(false);
// Di layar sempit panel menutupi kanvas: tutup saat mode gambar atau kuas diaktifkan agar kanvas bisa diseret.
watch(
    () => regions.drawing || brush.tool !== null,
    (on) => {
        if (on) panelOpen.value = false;
    },
);
// Kuas dan mode gambar area tidak aktif bersamaan.
watch(
    () => brush.tool,
    (tool) => {
        if (tool && regions.drawing) regions.setDrawing(false);
    },
);
watch(
    () => regions.drawing,
    (on) => {
        if (on) brush.setTool(null);
    },
);

// ---- simpan proyek (T-10) ----
const savedAt = ref(props.project.savedAt);
const expiresAt = ref(props.project.expiresAt);
const dialogOpen = ref(false);
const consent = ref(false);
const busy = ref(false);
const message = ref<string | null>(null);
const error = ref<string | null>(null);
const consentId = useId();

type SaveResponse = { saved_at: string | null; expires_at: string | null };

function openSave(): void {
    consent.value = false;
    error.value = null;
    dialogOpen.value = true;
}

async function request(method: 'POST' | 'DELETE', body?: unknown): Promise<SaveResponse | null> {
    busy.value = true;
    error.value = null;
    try {
        return await apiRequest<SaveResponse>(method, `/api/v1/projects/${props.project.id}/save`, body);
    } catch (e) {
        error.value = e instanceof ApiError ? e.message : props.strings.failed;
        return null;
    } finally {
        busy.value = false;
    }
}

async function confirmSave(): Promise<void> {
    if (!consent.value) {
        error.value = props.strings.save.consent_required;
        return;
    }
    const result = await request('POST', { consent: true });
    if (result) {
        savedAt.value = result.saved_at;
        expiresAt.value = null;
        message.value = props.strings.save.saved;
        dialogOpen.value = false;
    }
}

async function unsave(): Promise<void> {
    const result = await request('DELETE');
    if (result) {
        savedAt.value = null;
        expiresAt.value = result.expires_at;
        message.value = props.strings.save.unsaved;
    }
}
</script>

<template>
    <Head :title="s.title" />
    <main class="flex h-dvh flex-col bg-stone-100">
        <header
            class="flex flex-wrap items-center justify-between gap-x-3 gap-y-1 border-b border-stone-300 bg-white px-3 py-2"
        >
            <div class="flex items-baseline gap-2">
                <h1 class="text-lg font-bold text-stone-900">{{ s.title }}</h1>
                <span class="text-sm text-stone-600" data-testid="image-info">{{ fill(s.image_info, image) }}</span>
            </div>
            <Link
                href="/"
                class="rounded text-sm font-medium text-orange-800 underline underline-offset-2 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-orange-700"
            >
                {{ s.back_home }}
            </Link>
        </header>

        <div class="border-b border-stone-300 bg-white px-3 py-2">
            <EditorToolbar
                :strings="s"
                :can-undo="editor.canUndo"
                :can-redo="editor.canRedo"
                :undo-label="undoLabel"
                :redo-label="redoLabel"
                :scale="view.scale"
                :comparing="comparing"
                :holding="holding"
                @undo="editor.undo()"
                @redo="editor.redo()"
                @zoom-in="setView(zoomBy(view, ZOOM_STEP, screenCenter()))"
                @zoom-out="setView(zoomBy(view, 1 / ZOOM_STEP, screenCenter()))"
                @zoom-to="(scale) => setView(zoomAt(view, scale, screenCenter()))"
                @fit="fit"
                @actual="setView(zoomAt(view, 1, screenCenter()))"
                @toggle-compare="comparing = !comparing"
                @hold="(value) => (holding = value)"
            />
        </div>

        <!-- Pengumuman editor (simpan, urungkan, ulangi) untuk pembaca layar. -->
        <p role="status" aria-live="polite" class="sr-only" data-testid="editor-announcement">
            {{ editor.announcement }}
        </p>
        <p
            v-if="editor.error"
            role="alert"
            class="border-b border-red-300 bg-red-50 px-3 py-2 text-sm font-medium text-red-900"
            data-testid="editor-error"
        >
            {{ editor.error }}
        </p>

        <div class="flex min-h-0 flex-1">
            <div class="relative flex min-w-0 flex-1 flex-col pb-11 md:pb-0">
                <div class="relative min-h-0 flex-1">
                    <EditorCanvas
                        v-if="editor.document"
                        :image-url="project.originalUrl ?? ''"
                        :image-width="project.width"
                        :image-height="project.height"
                        :document="editor.document"
                        :fonts="fonts"
                        :label-text="labelText"
                        :view="view"
                        :compare-mode="comparing ? 'slider' : 'off'"
                        :split="split"
                        :show-original="holding"
                        :canvas-label="fill(s.canvas_label, image)"
                        :regions="canvasRegions"
                        :drawing="regions.drawing"
                        :active-id="regions.active?.id ?? null"
                        :regions-version="regions.version"
                        :mask="canvasMask"
                        :brush="canvasBrush"
                        :active-layer-id="textStyle.activeLayerId"
                        :eyedropper-active="textStyle.eyedropper !== null"
                        :bypass-texture-ids="
                            Object.keys(textStyle.bypassTexture).filter((k) => textStyle.bypassTexture[k])
                        "
                        :segment-mode="segment.active ? segment.mode : null"
                        :segment-points="segment.points"
                        :segment-box="segment.box"
                        :segment-mask="segment.overlay"
                        @update:view="setView"
                        @resize="onResize"
                        @image-state="(state) => (imageState = state)"
                        @region-click="(id, additive) => regions.click(id, additive)"
                        @region-draw="(polygon) => regions.add(polygon)"
                        @region-reshape="(id, polygon) => regions.update(id, { polygon })"
                        @draw-cancel="regions.setDrawing(false)"
                        @brush-stroke="(points) => brush.apply({ kind: 'stroke', points, size: brush.size })"
                        @brush-cancel="brush.setTool(null)"
                        @layer-select="(id) => textStyle.selectLayer(id)"
                        @layer-transform="
                            (id, quad) =>
                                textStyle.updateLayer(id, 'text.transform', (layer) => {
                                    layer.quad = quad;
                                })
                        "
                        @eyedropper-sample="(hex) => textStyle.applyEyedropper(hex)"
                        @eyedropper-cancel="textStyle.cancelEyedropper()"
                        @label-move="onLabelMove"
                        @segment-point="(x, y, label) => segment.addPoint(x, y, label)"
                        @segment-box="(box) => segment.setBox(box)"
                    />
                    <p
                        v-if="imageState !== 'ready'"
                        :role="imageState === 'error' ? 'alert' : undefined"
                        class="pointer-events-none absolute inset-x-0 top-4 mx-auto w-fit rounded-md bg-white/90 px-3 py-1.5 text-sm text-stone-800 shadow"
                        data-testid="image-state"
                    >
                        {{ imageState === 'error' ? s.image_failed : s.loading_image }}
                    </p>
                    <!-- Status dibacakan panel Hapus teks; penanda ini untuk mata saat panel tertutup (ponsel). -->
                    <p
                        v-if="erase.refining.length > 0 && !holding"
                        aria-hidden="true"
                        class="pointer-events-none absolute top-3 right-3 flex items-center gap-2 rounded-md bg-white/90 px-2.5 py-1 text-sm font-medium text-stone-900 shadow"
                        data-testid="refining-badge"
                    >
                        <span class="size-2.5 animate-pulse rounded-full bg-orange-700 motion-reduce:animate-none" />
                        {{ fill(s.erase.refining, { count: erase.refining.length }) }}
                    </p>
                    <p
                        v-if="holding"
                        aria-live="polite"
                        class="pointer-events-none absolute top-3 left-3 rounded-md bg-stone-900/85 px-2.5 py-1 text-sm font-medium text-white"
                        data-testid="showing-original"
                    >
                        {{ s.compare.showing_original }}
                    </p>
                    <template v-if="comparing && !holding">
                        <span
                            class="pointer-events-none absolute top-3 left-3 rounded bg-stone-900/80 px-2 py-0.5 text-xs font-semibold text-white"
                        >
                            {{ s.compare.before }}
                        </span>
                        <span
                            class="pointer-events-none absolute top-3 right-3 rounded bg-orange-700/90 px-2 py-0.5 text-xs font-semibold text-white"
                        >
                            {{ s.compare.after }}
                        </span>
                    </template>
                </div>
                <div
                    v-if="comparing"
                    class="flex items-center gap-3 border-t border-stone-300 bg-white px-3 py-2"
                    data-testid="compare-controls"
                >
                    <label :for="splitId" class="shrink-0 text-sm text-stone-700">{{ s.compare.slider }}</label>
                    <input
                        :id="splitId"
                        v-model.number="split"
                        type="range"
                        min="0"
                        max="100"
                        step="1"
                        class="h-10 min-w-0 flex-1 accent-orange-700"
                        data-testid="compare-slider"
                    />
                    <input
                        v-model.number="split"
                        type="number"
                        min="0"
                        max="100"
                        :aria-label="s.compare.slider"
                        class="h-10 w-16 rounded-md border border-stone-300 px-1.5 text-right text-sm tabular-nums"
                        data-testid="compare-value"
                    />
                </div>
            </div>

            <EditorPanel v-model:open="panelOpen" :strings="s">
                <RegionsPanel
                    :strings="s.regions"
                    :run-strings="runStrings"
                    :auto-detect="autoDetect"
                    :image="image"
                    :view-center="[center.x, center.y]"
                />
                <MaskPanel :strings="s.mask" :untitled="s.regions.untitled" />
                <ErasePanel :strings="s.erase" :run-strings="runStrings" :untitled="s.regions.untitled" />
                <BrushPanel :strings="s.brush" :methods="s.erase.methods" :run-strings="runStrings" :image="image" />
                <SegmentPanel :strings="s.segment" :image="image" />
                <TextLayersPanel
                    :strings="s.layers"
                    :run-strings="runStrings"
                    :fonts="fonts"
                    :font-strings="fontStrings"
                />
                <LabelPanel :strings="s.label_panel" :label-texts="s.label_texts" :image="image" />
                <ExportPanel :strings="s.export" :run-strings="runStrings" :image="image" />

                <section aria-labelledby="panel-project" class="mt-5 space-y-3 border-t border-stone-200 pt-4">
                    <h2 id="panel-project" class="font-semibold text-stone-900">{{ s.panel.project }}</h2>
                    <p class="text-sm text-stone-700">
                        <template v-if="savedAt">{{
                            fill(strings.list.saved_on, { date: formatDate(savedAt) })
                        }}</template>
                        <RemainingTime v-else :expires-at="expiresAt" :strings="strings.remaining" />
                    </p>
                    <button
                        v-if="!savedAt"
                        type="button"
                        class="w-full rounded-md bg-orange-700 px-4 py-2.5 font-semibold text-white hover:bg-orange-800 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-orange-700"
                        data-testid="save-project"
                        @click="openSave"
                    >
                        {{ strings.save.button }}
                    </button>
                    <button
                        v-else
                        type="button"
                        class="w-full rounded-md border border-stone-400 px-4 py-2.5 font-medium hover:bg-stone-100 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-orange-700 disabled:opacity-70"
                        :disabled="busy"
                        data-testid="unsave-project"
                        @click="unsave"
                    >
                        {{ strings.save.unsave }}
                    </button>
                    <p role="status" class="min-h-5 text-sm text-stone-700" data-testid="save-status">
                        {{ message ?? '' }}
                    </p>
                    <p v-if="error && !dialogOpen" role="alert" class="text-sm font-medium text-red-800">{{ error }}</p>
                </section>

                <section aria-labelledby="panel-history" class="mt-5 space-y-1 border-t border-stone-200 pt-4 text-sm">
                    <h2 id="panel-history" class="text-base font-semibold text-stone-900">{{ s.panel.history }}</h2>
                    <p class="text-stone-700" data-testid="history-steps">
                        {{
                            fill(s.panel.history_steps, {
                                undo: editor.confirmed?.undo.steps ?? 0,
                                redo: editor.confirmed?.redo.steps ?? 0,
                            })
                        }}
                    </p>
                    <p class="text-stone-700" data-testid="history-current">
                        {{
                            fill(s.panel.history_current, {
                                action: editor.actionLabel(editor.confirmed?.action ?? null),
                            })
                        }}
                    </p>
                </section>

                <section aria-labelledby="panel-view" class="mt-5 border-t border-stone-200 pt-4 text-sm">
                    <h2 id="panel-view" class="text-base font-semibold text-stone-900">{{ s.view.heading }}</h2>
                    <div class="mt-2 grid grid-cols-2 gap-3">
                        <div>
                            <label :for="centerXId" class="block text-stone-700">{{ s.view.center_x }}</label>
                            <input
                                :id="centerXId"
                                type="number"
                                min="0"
                                :max="project.width"
                                :value="Math.round(center.x)"
                                class="mt-1 h-10 w-full rounded-md border border-stone-300 px-2 tabular-nums"
                                data-testid="center-x"
                                @change="onCenterInput('x', $event)"
                            />
                        </div>
                        <div>
                            <label :for="centerYId" class="block text-stone-700">{{ s.view.center_y }}</label>
                            <input
                                :id="centerYId"
                                type="number"
                                min="0"
                                :max="project.height"
                                :value="Math.round(center.y)"
                                class="mt-1 h-10 w-full rounded-md border border-stone-300 px-2 tabular-nums"
                                data-testid="center-y"
                                @change="onCenterInput('y', $event)"
                            />
                        </div>
                    </div>
                </section>

                <p class="mt-5 border-t border-stone-200 pt-4 text-sm text-stone-600">{{ s.panel.tools_soon }}</p>

                <AppFooter />
            </EditorPanel>
        </div>

        <ConfirmDialog
            :open="dialogOpen"
            :title="strings.save.dialog_title"
            :confirm-label="strings.save.confirm"
            :cancel-label="strings.save.cancel"
            :busy="busy"
            @confirm="confirmSave"
            @cancel="dialogOpen = false"
        >
            <p class="text-stone-700">{{ strings.save.dialog_body }}</p>
            <div class="flex items-start gap-3">
                <input
                    :id="consentId"
                    v-model="consent"
                    type="checkbox"
                    class="mt-1 size-5 shrink-0 accent-orange-700"
                    :aria-invalid="error !== null && !consent"
                    data-testid="save-consent"
                />
                <label :for="consentId">{{ strings.save.consent }}</label>
            </div>
            <p v-if="error" role="alert" class="font-medium text-red-800" data-testid="dialog-error">{{ error }}</p>
        </ConfirmDialog>
    </main>
</template>
