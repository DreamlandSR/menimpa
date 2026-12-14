<script setup lang="ts">
/**
 * Kanvas editor (Konva): gambar asli + lapisan patch, teks, overlay, dan label.
 *
 * Zoom/geser: roda mouse (di titik kursor), seret (mouse/satu jari), pinch dua jari, dan papan ketik saat kanvas
 * fokus (panah = geser, + / − = zoom, 0 = sesuaikan, 1 = 100%). Padanan tombol & angka ada di toolbar/panel
 * (WCAG 2.5.7). Bandingkan: lapisan editan dipotong pada garis pembatas (mode slider) atau disembunyikan
 * (tahan untuk lihat asli).
 *
 * Area teks (T-13): poligon hasil deteksi; klik/ketuk = pilih satu, Shift/Ctrl/⌘ = tambah/lepas, klik di luar
 * area atau Esc = hapus pilihan. Padanan papan ketik ada di daftar panel samping.
 *
 * T-14: mode gambar (`drawing`) = seret untuk membuat kotak area baru; area aktif (`activeId`) mendapat
 * 4 pegangan titik sudut yang dapat diseret. Padanan angka untuk keduanya ada di panel (WCAG 2.5.7).
 *
 * T-15: lapisan masker teks (kanvas berwarna dari lib/mask) di atas editan, di bawah garis area.
 *
 * T-17: kuas (`brush`): tekan-seret (mouse, pena, satu jari) = satu sapuan, ketuk = satu titik; dua jari tetap
 * untuk zoom (sapuan dibatalkan). Lingkaran ukuran kuas mengikuti penunjuk. Padanan angka (kotak) ada di panel.
 * Patch bersumber `restore` = gambar asli di bawah masker potongannya (lib/brush `restoreLayer`).
 */
import { assetUrl, useImageCache } from '@/composables/useImageCache';
import { restoreLayer, type BrushTool } from '@/lib/brush';
import { fontStyle, loadFont } from '@/lib/fonts';
import { canvasMeasure, labelBox } from '@/lib/labelLayout';
import { effectConfig, layerFrame } from '@/lib/textLayer';
import { rectFromDrag, type Point } from '@/lib/regions';
import {
    distance,
    fitView,
    midpoint,
    pan,
    PAN_STEP,
    pinchView,
    wheelFactor,
    zoomAt,
    zoomBy,
    ZOOM_STEP,
    type PinchStart,
    type Size,
    type View,
} from '@/lib/viewport';
import type { EditorDocument } from '@/types/document';
import type { CanvasRegion, CompareMode } from '@/types/editor';
import type { FontInfo } from '@/types/fonts';
import type Konva from 'konva';
import { computed, onBeforeUnmount, onMounted, ref, shallowRef, watch } from 'vue';
import {
    Circle as VCircle,
    Group as VGroup,
    Image as VImage,
    Layer as VLayer,
    Line as VLine,
    Rect as VRect,
    Stage as VStage,
    Text as VText,
} from 'vue-konva';

const props = defineProps<{
    imageUrl: string;
    imageWidth: number;
    imageHeight: number;
    document: EditorDocument;
    labelText: string;
    view: View;
    compareMode: CompareMode;
    /** Posisi pembatas sebelum/sesudah, 0–100 (% lebar gambar). */
    split: number;
    showOriginal: boolean;
    canvasLabel: string;
    regions?: CanvasRegion[];
    drawing?: boolean;
    activeId?: number | null;
    /** Naik setiap kali perubahan area selesai (berhasil/gagal): draf seret pegangan dibuang. */
    regionsVersion?: number;
    /** Lapisan masker teks yang sudah diwarnai (T-15), seukuran gambar; null = tidak ditampilkan. */
    mask?: HTMLCanvasElement | null;
    fonts?: FontInfo[];
    /** Kuas aktif (T-17); null = tidak ada. Ukuran = diameter dalam piksel gambar. */
    brush?: { tool: BrushTool; size: number } | null;
}>();

const emit = defineEmits<{
    'update:view': [view: View];
    resize: [size: Size];
    'image-state': [state: 'loading' | 'ready' | 'error'];
    'region-click': [id: number | null, additive: boolean];
    'region-draw': [polygon: Point[]];
    'region-reshape': [id: number, polygon: Point[]];
    'draw-cancel': [];
    'brush-stroke': [points: Point[]];
    'brush-cancel': [];
}>();

const container = ref<HTMLDivElement | null>(null);
const stageRef = shallowRef<{ getStage(): Konva.Stage } | null>(null);
defineExpose({ stage: () => stageRef.value?.getStage() ?? null });
const size = ref<Size>({ width: 0, height: 0 });
const images = useImageCache();

let observer: ResizeObserver | null = null;
onMounted(() => {
    const el = container.value;
    if (!el) return;
    const measure = () => {
        const next = { width: el.clientWidth, height: el.clientHeight };
        if (next.width !== size.value.width || next.height !== size.value.height) {
            size.value = next;
            emit('resize', next);
        }
    };
    measure();
    observer = new ResizeObserver(measure);
    observer.observe(el);
});
onBeforeUnmount(() => observer?.disconnect());

const original = computed(() => images.get(props.imageUrl));
watch(
    () => original.value.status,
    (status) => emit('image-state', status),
    { immediate: true },
);

const stageConfig = computed(() => ({
    width: size.value.width,
    height: size.value.height,
    scaleX: props.view.scale,
    scaleY: props.view.scale,
    x: props.view.x,
    y: props.view.y,
    draggable: !pinching.value && !props.drawing && !props.brush,
}));

const editsConfig = computed(() => {
    const base = { visible: !props.showOriginal };
    if (props.compareMode !== 'slider') return base;
    // Kiri pembatas = sebelum (asli), kanan = sesudah (editan).
    const x = (props.split / 100) * props.imageWidth;
    return { ...base, clipX: x, clipY: 0, clipWidth: props.imageWidth - x, clipHeight: props.imageHeight };
});

const backdropConfig = computed(() => ({
    width: props.imageWidth,
    height: props.imageHeight,
    fill: '#ffffff',
    listening: false,
}));

// Lapisan Pulihkan dibuat sekali per asset (masker imutabel, gambar asli tetap).
const restored = new Map<string, HTMLCanvasElement>();
function restoreImage(assetId: string, x: number, y: number): HTMLCanvasElement | null {
    const known = restored.get(assetId);
    if (known) return known;
    const mask = images.imageOf(assetUrl(assetId));
    if (!mask || original.value.status !== 'ready') return null;
    const layer = restoreLayer(original.value.image, mask, x, y);
    if (layer) restored.set(assetId, layer);
    return layer;
}

const patches = computed(() =>
    props.document.patches.map((patch, index) => ({
        key: `${patch.assetId}-${index}`,
        config: {
            image:
                patch.source === 'restore'
                    ? restoreImage(patch.assetId, patch.x, patch.y)
                    : images.imageOf(assetUrl(patch.assetId)),
            x: patch.x,
            y: patch.y,
            listening: false,
        },
    })),
);

/**
 * Pratinjau sederhana: kotak berotasi dari quad, warna/outline/bayangan hasil estimasi gaya (T-20). Font web,
 * perspektif & render akurat menyusul (T-22/T-23).
 */
const loadedFonts = ref<Record<string, boolean>>({});
const fontsById = computed(() => new Map((props.fonts ?? []).map((f) => [f.id, f])));

watch(
    () => props.document.textLayers.map((l) => l.font.id),
    (ids) => {
        for (const id of ids) {
            const info = fontsById.value.get(id);
            if (!info || loadedFonts.value[id]) continue;
            void loadFont(info)
                .then(() => {
                    loadedFonts.value = { ...loadedFonts.value, [id]: true };
                })
                .catch(() => undefined);
        }
    },
    { immediate: true },
);

const textLayers = computed(() =>
    props.document.textLayers.map((layer) => {
        const frame = layerFrame(layer.quad);
        const rendered = layer.renderAssetId ? images.imageOf(assetUrl(layer.renderAssetId)) : null;
        const fontInfo = fontsById.value.get(layer.font.id);
        const fStyle = fontInfo ? fontStyle(fontInfo, Boolean(loadedFonts.value[fontInfo.id])) : null;
        return {
            key: layer.id,
            // Render server sudah di-warp: gambar sejajar sumbu seukuran kotak pembatas quad.
            rendered: rendered
                ? {
                      image: rendered,
                      x: Math.min(...layer.quad.map((p) => p[0])),
                      y: Math.min(...layer.quad.map((p) => p[1])),
                      listening: false,
                  }
                : null,
            text: {
                ...frame,
                text: layer.uppercase ? layer.text.toUpperCase() : layer.text,
                fontSize: layer.fit.size,
                lineHeight: layer.lineHeight,
                letterSpacing: layer.tracking * layer.fit.size,
                align: layer.align,
                verticalAlign: 'middle',
                fill: layer.fill,
                ...effectConfig(layer),
                fontFamily: fStyle ? fStyle.fontFamily : 'Impact, Anton, sans-serif',
                fontStyle: fStyle ? `${fStyle.fontStyle} ${fStyle.fontWeight}` : 'normal',
                listening: false,
            },
        };
    }),
);

const overlays = computed(() =>
    props.document.overlays.map((overlay) => {
        const image = images.imageOf(assetUrl(overlay.assetId));
        return {
            key: overlay.id,
            config: {
                image,
                x: overlay.x,
                y: overlay.y,
                scaleX: overlay.scale * (overlay.flipX ? -1 : 1),
                scaleY: overlay.scale,
                offsetX: overlay.flipX && image ? image.width : 0,
                rotation: overlay.rotation,
                opacity: overlay.opacity,
                listening: false,
            },
        };
    }),
);

const label = computed(() => {
    const doc = props.document.label;
    if (!doc.enabled) return null;
    const box = labelBox(doc, { width: props.imageWidth, height: props.imageHeight }, props.labelText, canvasMeasure);
    return {
        group: { x: box.x, y: box.y, opacity: box.opacity, listening: false },
        tag: { width: box.width, height: box.height, fill: '#000000', opacity: 0.55, cornerRadius: box.height * 0.15 },
        text: {
            x: box.padding,
            y: box.padding,
            text: props.labelText,
            fontSize: box.fontSize,
            fontStyle: '600',
            fontFamily: 'system-ui, sans-serif',
            fill: '#ffffff',
        },
    };
});

const dividerConfig = computed(() => {
    const x = (props.split / 100) * props.imageWidth;
    return {
        points: [x, 0, x, props.imageHeight],
        stroke: '#ea580c',
        strokeWidth: 2 / props.view.scale,
        listening: false,
    };
});

const image = computed(() => ({ width: props.imageWidth, height: props.imageHeight }));

// Draf titik sudut area aktif selama pegangan diseret (dikirim ke server saat dilepas).
const draft = ref<Point[] | null>(null);
watch(
    () => [props.activeId, props.regionsVersion],
    () => (draft.value = null),
);
const activeRegion = computed(() =>
    props.activeId == null ? null : ((props.regions ?? []).find((r) => r.id === props.activeId) ?? null),
);
const activePolygon = computed(() => draft.value ?? activeRegion.value?.polygon ?? null);

const COLORS = { line: '#0369a1', word: '#0369a1', block: '#7c3aed' } as const;

const regionShapes = computed(() => {
    const stroke = 2 / props.view.scale;
    return (props.regions ?? []).map((region) => {
        const polygon = region.id === props.activeId && activePolygon.value ? activePolygon.value : region.polygon;
        const color = COLORS[region.kind ?? 'line'];
        return {
            key: region.id,
            config: {
                id: `region-${region.id}`,
                name: 'region',
                points: polygon.flat(),
                closed: true,
                stroke: region.selected ? '#c2410c' : color,
                strokeWidth: region.selected ? stroke * 1.5 : stroke,
                dash: region.selected ? undefined : [6 / props.view.scale, 4 / props.view.scale],
                // Saat masker tampil, isi area terpilih dibuat tipis agar warna masker tidak tertutup.
                fill: region.selected
                    ? props.mask
                        ? 'rgba(234, 88, 12, 0.06)'
                        : 'rgba(234, 88, 12, 0.28)'
                    : 'rgba(3, 105, 161, 0.08)',
                hitStrokeWidth: 12 / props.view.scale,
                perfectDrawEnabled: false,
            },
        };
    });
});

const handles = computed(() => {
    const polygon = activePolygon.value;
    if (!polygon || props.drawing) return [];
    const r = 7 / props.view.scale;
    return polygon.map((p, index) => ({
        key: index,
        index,
        config: {
            name: 'handle',
            x: p[0],
            y: p[1],
            radius: r,
            fill: '#ffffff',
            stroke: '#c2410c',
            strokeWidth: 2 / props.view.scale,
            hitStrokeWidth: 14 / props.view.scale,
            draggable: true,
        },
    }));
});

function clampToImage(x: number, y: number): Point {
    return [Math.min(Math.max(x, 0), props.imageWidth), Math.min(Math.max(y, 0), props.imageHeight)];
}

function onHandleMove(index: number, e: { target: Konva.Node }): void {
    const base = activePolygon.value;
    if (!base) return;
    const point = clampToImage(e.target.x(), e.target.y());
    e.target.position({ x: point[0], y: point[1] });
    draft.value = base.map((p, i) => (i === index ? point : p));
}

function onHandleEnd(): void {
    if (props.activeId == null || !draft.value) return;
    const polygon = draft.value.map((p) => [Math.round(p[0] * 10) / 10, Math.round(p[1] * 10) / 10] as Point);
    emit('region-reshape', props.activeId, polygon);
}

// Mode gambar: seret dari titik awal ke titik akhir (koordinat gambar).
const drawStart = ref<Point | null>(null);
const drawEnd = ref<Point | null>(null);
const drawPreview = computed(() => {
    if (!drawStart.value || !drawEnd.value) return null;
    return {
        points: rectFromDrag(drawStart.value, drawEnd.value, image.value).flat(),
        closed: true,
        stroke: '#c2410c',
        strokeWidth: 2 / props.view.scale,
        dash: [6 / props.view.scale, 4 / props.view.scale],
        fill: 'rgba(234, 88, 12, 0.15)',
        listening: false,
    };
});

function imagePoint(): Point | null {
    const stage = stageRef.value?.getStage();
    const p = stage?.getRelativePointerPosition();
    return p ? clampToImage(p.x, p.y) : null;
}

function onDrawMove(): void {
    if (drawStart.value) drawEnd.value = imagePoint();
}

function finishDraw(): void {
    window.removeEventListener('pointerup', finishDraw);
    const start = drawStart.value;
    const end = drawEnd.value;
    drawStart.value = drawEnd.value = null;
    if (!start || !end) return;
    // Seret ≥ 4 px layar pada kedua sumbu; klik biasa tidak membuat area.
    const minSize = 4 / props.view.scale;
    if (Math.abs(end[0] - start[0]) < minSize || Math.abs(end[1] - start[1]) < minSize) return;
    emit('region-draw', rectFromDrag(start, end, image.value));
}
watch(
    () => props.drawing,
    (on) => {
        if (!on) {
            drawStart.value = drawEnd.value = null;
            window.removeEventListener('pointerup', finishDraw);
        }
    },
);
onBeforeUnmount(() => window.removeEventListener('pointerup', finishDraw));

// ---- kuas (T-17) ----
const strokePoints = ref<Point[] | null>(null);
const hover = ref<Point | null>(null);
const BRUSH_COLORS: Record<BrushTool, string> = { add: '#dc2626', subtract: '#2563eb', restore: '#16a34a' };

const strokePreview = computed(() => {
    const points = strokePoints.value;
    const brush = props.brush;
    if (!points || !brush || points.length === 0) return null;
    const color = BRUSH_COLORS[brush.tool];
    if (points.length === 1) {
        return {
            kind: 'dot' as const,
            config: {
                x: points[0]![0],
                y: points[0]![1],
                radius: brush.size / 2,
                fill: color,
                opacity: 0.5,
                listening: false,
            },
        };
    }
    return {
        kind: 'line' as const,
        config: {
            points: points.flat(),
            stroke: color,
            strokeWidth: brush.size,
            lineCap: 'round',
            lineJoin: 'round',
            opacity: 0.5,
            listening: false,
        },
    };
});

const brushCursor = computed(() => {
    if (!props.brush || !hover.value) return null;
    return {
        x: hover.value[0],
        y: hover.value[1],
        radius: props.brush.size / 2,
        stroke: '#ffffff',
        strokeWidth: 1.5 / props.view.scale,
        shadowColor: '#000000',
        shadowBlur: 2 / props.view.scale,
        dash: [4 / props.view.scale, 3 / props.view.scale],
        listening: false,
    };
});

function finishStroke(): void {
    window.removeEventListener('pointerup', finishStroke);
    const points = strokePoints.value;
    strokePoints.value = null;
    if (points && points.length > 0 && !pinching.value) {
        emit(
            'brush-stroke',
            points.map((p) => [Math.round(p[0] * 10) / 10, Math.round(p[1] * 10) / 10] as Point),
        );
    }
}

function cancelStroke(): void {
    window.removeEventListener('pointerup', finishStroke);
    strokePoints.value = null;
}

function onBrushMove(): void {
    if (!props.brush) return;
    const point = imagePoint();
    hover.value = point;
    const points = strokePoints.value;
    if (!points || !point) return;
    const last = points[points.length - 1]!;
    // Titik baru bila penunjuk bergeser ≥ 1 px layar (sapuan cepat tetap halus, data tidak membengkak).
    if (Math.hypot(point[0] - last[0], point[1] - last[1]) * props.view.scale >= 1) {
        strokePoints.value = [...points, point];
    }
}

watch(
    () => props.brush?.tool ?? null,
    (tool) => {
        if (!tool) {
            cancelStroke();
            hover.value = null;
        }
    },
);
onBeforeUnmount(() => window.removeEventListener('pointerup', finishStroke));

// ---- interaksi ----

// Klik vs seret: klik yang didahului geseran > 4 px (menggeser kanvas) tidak mengubah pilihan.
let downAt: { x: number; y: number } | null = null;

function onStagePointerDown(e: { evt: PointerEvent | MouseEvent | TouchEvent }): void {
    const evt = e.evt as PointerEvent;
    downAt = { x: evt.clientX ?? 0, y: evt.clientY ?? 0 };
    if (props.brush && !pinching.value && (evt.button ?? 0) === 0) {
        const point = imagePoint();
        if (point) {
            strokePoints.value = [point];
            window.addEventListener('pointerup', finishStroke);
        }
        return;
    }
    if (props.drawing && !pinching.value && (evt.button ?? 0) === 0) {
        drawStart.value = imagePoint();
        drawEnd.value = drawStart.value;
        window.addEventListener('pointerup', finishDraw);
    }
}

function onStageClick(e: { evt: MouseEvent; target: Konva.Node }): void {
    const evt = e.evt;
    if (downAt && Math.hypot((evt.clientX ?? 0) - downAt.x, (evt.clientY ?? 0) - downAt.y) > 4) return;
    if (pinching.value || props.drawing || props.brush || e.target.hasName('handle')) return;
    const additive = !!(evt.shiftKey || evt.ctrlKey || evt.metaKey);
    const id = e.target.hasName('region') ? Number(e.target.id().slice('region-'.length)) : null;
    emit('region-click', Number.isFinite(id) ? id : null, additive);
}

function onDragMove(e: { target: Konva.Node }): void {
    const stage = e.target.getStage();
    if (!stage || e.target !== stage) return;
    emit('update:view', { ...props.view, x: stage.x(), y: stage.y() });
}

function onWheel(e: { evt: WheelEvent; target: Konva.Node }): void {
    e.evt.preventDefault();
    const stage = e.target.getStage();
    const pointer = stage?.getPointerPosition();
    if (!pointer) return;
    emit('update:view', zoomBy(props.view, wheelFactor(e.evt.deltaY, e.evt.ctrlKey), pointer));
}

// Pinch dua jari lewat pointer event DOM (tidak bergantung pada event sentuh Konva): selama dua jari aktif,
// seret stage dimatikan dan skala/posisi dihitung dari jarak & titik tengah jari.
const pointers = new Map<number, { x: number; y: number }>();
const pinching = ref(false);
let pinch: PinchStart | null = null;

function localPoint(event: PointerEvent) {
    const rect = container.value?.getBoundingClientRect();
    return { x: event.clientX - (rect?.left ?? 0), y: event.clientY - (rect?.top ?? 0) };
}

function twoPointers() {
    const [a, b] = [...pointers.values()];
    return a && b ? ([a, b] as const) : null;
}

function onPointerDown(event: PointerEvent): void {
    if (event.pointerType !== 'touch') return;
    pointers.set(event.pointerId, localPoint(event));
    const pair = twoPointers();
    if (pair && !pinch) {
        stageRef.value?.getStage().stopDrag();
        pinching.value = true;
        cancelStroke(); // jari kedua: ini zoom, bukan sapuan
        pinch = { view: props.view, distance: distance(pair[0], pair[1]), center: midpoint(pair[0], pair[1]) };
    }
}

function onPointerMove(event: PointerEvent): void {
    if (!pointers.has(event.pointerId)) return;
    pointers.set(event.pointerId, localPoint(event));
    const pair = twoPointers();
    if (pinch && pair) {
        event.preventDefault();
        emit('update:view', pinchView(pinch, distance(pair[0], pair[1]), midpoint(pair[0], pair[1])));
    }
}

function onPointerEnd(event: PointerEvent): void {
    pointers.delete(event.pointerId);
    if (pointers.size < 2) {
        pinch = null;
        pinching.value = false;
    }
}

function onKeydown(event: KeyboardEvent): void {
    if (event.ctrlKey || event.metaKey || event.altKey) return;
    if (event.key === 'Escape' && props.drawing) {
        event.preventDefault();
        emit('draw-cancel');
        return;
    }
    if (event.key === 'Escape' && props.brush) {
        event.preventDefault();
        cancelStroke();
        emit('brush-cancel');
        return;
    }
    if (event.key === 'Escape' && (props.regions ?? []).some((r) => r.selected)) {
        event.preventDefault();
        emit('region-click', null, false);
        return;
    }
    const step = PAN_STEP * (event.shiftKey ? 4 : 1);
    const center = { x: size.value.width / 2, y: size.value.height / 2 };
    const next: View | null = (() => {
        switch (event.key) {
            case 'ArrowLeft':
                return pan(props.view, step, 0);
            case 'ArrowRight':
                return pan(props.view, -step, 0);
            case 'ArrowUp':
                return pan(props.view, 0, step);
            case 'ArrowDown':
                return pan(props.view, 0, -step);
            case '+':
            case '=':
                return zoomBy(props.view, ZOOM_STEP, center);
            case '-':
            case '_':
                return zoomBy(props.view, 1 / ZOOM_STEP, center);
            case '0':
                return fitView(size.value, { width: props.imageWidth, height: props.imageHeight });
            case '1':
                return zoomAt(props.view, 1, center);
            default:
                return null;
        }
    })();
    if (next) {
        event.preventDefault();
        emit('update:view', next);
    }
}
</script>

<template>
    <div
        ref="container"
        :class="{ 'cursor-crosshair': drawing, 'cursor-none': !!brush }"
        class="relative h-full w-full touch-none overflow-hidden bg-[repeating-conic-gradient(#e7e5e4_0_25%,#f5f5f4_0_50%)] bg-[length:16px_16px] outline-none focus-visible:ring-2 focus-visible:ring-orange-700 focus-visible:ring-inset"
        tabindex="0"
        role="region"
        aria-roledescription="kanvas"
        :aria-label="canvasLabel"
        data-testid="editor-canvas"
        @keydown="onKeydown"
        @pointerdown.capture="onPointerDown"
        @pointermove.capture="onPointerMove"
        @pointerup.capture="onPointerEnd"
        @pointercancel.capture="onPointerEnd"
    >
        <VStage
            v-if="size.width > 0 && size.height > 0"
            ref="stageRef"
            :config="stageConfig"
            @dragmove="onDragMove"
            @dragend="onDragMove"
            @wheel="onWheel"
            @pointerdown="onStagePointerDown"
            @pointermove="
                () => {
                    onDrawMove();
                    onBrushMove();
                }
            "
            @pointerleave="hover = null"
            @click="onStageClick"
            @tap="onStageClick"
        >
            <VLayer :config="{ listening: false }">
                <VRect :config="backdropConfig" />
                <VImage v-if="original.status === 'ready'" :config="{ image: original.image, listening: false }" />
            </VLayer>
            <VLayer :config="{ listening: false }">
                <VGroup :config="editsConfig">
                    <VGroup :config="{ name: 'patches' }">
                        <VImage v-for="patch in patches" :key="patch.key" :config="patch.config" />
                    </VGroup>
                    <VGroup :config="{ name: 'overlays' }">
                        <VImage v-for="overlay in overlays" :key="overlay.key" :config="overlay.config" />
                    </VGroup>
                    <VGroup :config="{ name: 'text' }">
                        <template v-for="layer in textLayers" :key="layer.key">
                            <VImage v-if="layer.rendered" :config="layer.rendered" />
                            <VText v-else :config="layer.text" />
                        </template>
                    </VGroup>
                    <VGroup v-if="label" :config="{ ...label.group, name: 'label' }">
                        <VRect :config="label.tag" />
                        <VText :config="label.text" />
                    </VGroup>
                </VGroup>
                <VLine v-if="compareMode === 'slider' && !showOriginal" :config="dividerConfig" />
            </VLayer>
            <VLayer :config="{ listening: false, visible: !showOriginal && !!mask, name: 'mask' }">
                <VImage v-if="mask" :config="{ image: mask, listening: false }" />
            </VLayer>
            <VLayer :config="{ visible: !showOriginal, name: 'regions' }">
                <VLine v-for="shape in regionShapes" :key="shape.key" :config="shape.config" />
                <VLine v-if="drawPreview" :config="drawPreview" />
                <template v-if="strokePreview">
                    <VCircle v-if="strokePreview.kind === 'dot'" :config="strokePreview.config" />
                    <VLine v-else :config="strokePreview.config" />
                </template>
                <VCircle v-if="brushCursor" :config="brushCursor" />
                <VCircle
                    v-for="handle in handles"
                    :key="handle.key"
                    :config="handle.config"
                    @dragmove="(e: { target: Konva.Node }) => onHandleMove(handle.index, e)"
                    @dragend="onHandleEnd"
                />
            </VLayer>
        </VStage>
    </div>
</template>
