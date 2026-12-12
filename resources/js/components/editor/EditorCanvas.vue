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
 */
import { assetUrl, useImageCache } from '@/composables/useImageCache';
import { canvasMeasure, labelBox } from '@/lib/labelLayout';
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
import type { EditorDocument, TextLayer } from '@/types/document';
import type { CanvasRegion, CompareMode } from '@/types/editor';
import type Konva from 'konva';
import { computed, onBeforeUnmount, onMounted, ref, shallowRef, watch } from 'vue';
import {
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
}>();

const emit = defineEmits<{
    'update:view': [view: View];
    resize: [size: Size];
    'image-state': [state: 'loading' | 'ready' | 'error'];
    'region-click': [id: number | null, additive: boolean];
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
    draggable: !pinching.value,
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

const patches = computed(() =>
    props.document.patches.map((patch, index) => ({
        key: `${patch.assetId}-${index}`,
        config: { image: images.imageOf(assetUrl(patch.assetId)), x: patch.x, y: patch.y, listening: false },
    })),
);

function quadBounds(layer: TextLayer) {
    const xs = layer.quad.map((p) => p[0]);
    const ys = layer.quad.map((p) => p[1]);
    const x = Math.min(...xs);
    const y = Math.min(...ys);
    return { x, y, width: Math.max(...xs) - x, height: Math.max(...ys) - y };
}

/** Pratinjau sederhana; render teks akurat (font, perspektif, tekstur) menyusul di tahap 4. */
const textLayers = computed(() =>
    props.document.textLayers.map((layer) => {
        const box = quadBounds(layer);
        const rendered = layer.renderAssetId ? images.imageOf(assetUrl(layer.renderAssetId)) : null;
        return {
            key: layer.id,
            rendered: rendered ? { image: rendered, x: box.x, y: box.y, listening: false } : null,
            text: {
                ...box,
                text: layer.uppercase ? layer.text.toUpperCase() : layer.text,
                fontSize: layer.fit.size,
                lineHeight: layer.lineHeight,
                align: layer.align,
                verticalAlign: 'middle',
                fill: layer.fill,
                stroke: layer.stroke?.color,
                strokeWidth: layer.stroke?.width ?? 0,
                fillAfterStrokeEnabled: true,
                fontFamily: 'Impact, Anton, sans-serif',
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

const regionShapes = computed(() => {
    const stroke = 2 / props.view.scale;
    return (props.regions ?? []).map((region) => ({
        key: region.id,
        config: {
            id: `region-${region.id}`,
            name: 'region',
            points: region.polygon.flat(),
            closed: true,
            stroke: region.selected ? '#c2410c' : '#0369a1',
            strokeWidth: region.selected ? stroke * 1.5 : stroke,
            dash: region.selected ? undefined : [6 / props.view.scale, 4 / props.view.scale],
            fill: region.selected ? 'rgba(234, 88, 12, 0.28)' : 'rgba(3, 105, 161, 0.08)',
            hitStrokeWidth: 12 / props.view.scale,
            perfectDrawEnabled: false,
        },
    }));
});

// ---- interaksi ----

// Klik vs seret: klik yang didahului geseran > 4 px (menggeser kanvas) tidak mengubah pilihan.
let downAt: { x: number; y: number } | null = null;

function onStagePointerDown(e: { evt: PointerEvent | MouseEvent | TouchEvent }): void {
    const evt = e.evt as PointerEvent;
    downAt = { x: evt.clientX ?? 0, y: evt.clientY ?? 0 };
}

function onStageClick(e: { evt: MouseEvent; target: Konva.Node }): void {
    const evt = e.evt;
    if (downAt && Math.hypot((evt.clientX ?? 0) - downAt.x, (evt.clientY ?? 0) - downAt.y) > 4) return;
    if (pinching.value) return;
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
            <VLayer :config="{ visible: !showOriginal, name: 'regions' }">
                <VLine v-for="shape in regionShapes" :key="shape.key" :config="shape.config" />
            </VLayer>
        </VStage>
    </div>
</template>
