<script setup lang="ts">
import EditorIcon from '@/components/editor/EditorIcon.vue';
import { fill } from '@/lib/format';
import { MAX_SCALE, MIN_SCALE } from '@/lib/viewport';
import type { EditorStrings } from '@/types/editor';
import { computed, useId } from 'vue';

/**
 * Toolbar: urungkan/ulangi, zoom (tombol + angka), bandingkan, tahan-untuk-asli.
 * Tombol hanya-ikon tetap punya nama aksesibel (aria-label) dan tooltip; target sentuh ≥ 40 px.
 */
const props = defineProps<{
    strings: EditorStrings;
    canUndo: boolean;
    canRedo: boolean;
    undoLabel: string | null;
    redoLabel: string | null;
    /** Skala tampilan (1 = 100%). */
    scale: number;
    comparing: boolean;
    holding: boolean;
}>();

const emit = defineEmits<{
    undo: [];
    redo: [];
    zoomIn: [];
    zoomOut: [];
    fit: [];
    actual: [];
    zoomTo: [scale: number];
    toggleCompare: [];
    hold: [holding: boolean];
}>();

const zoomId = useId();
const t = computed(() => props.strings.toolbar);
const undoTitle = computed(() =>
    props.undoLabel ? fill(t.value.undo_named, { action: props.undoLabel }) : t.value.undo,
);
const redoTitle = computed(() =>
    props.redoLabel ? fill(t.value.redo_named, { action: props.redoLabel }) : t.value.redo,
);
const percent = computed(() => Math.round(props.scale * 100));

function onZoomInput(event: Event): void {
    const value = Number((event.target as HTMLInputElement).value);
    if (Number.isFinite(value) && value > 0) {
        emit('zoomTo', value / 100);
    }
}

const button =
    'inline-flex min-h-9 min-w-8 sm:min-h-10 sm:min-w-10 items-center justify-center gap-1.5 rounded-md border border-stone-300 bg-white px-1 text-sm sm:px-2 font-medium text-stone-900 hover:bg-stone-100 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-orange-700 disabled:cursor-not-allowed disabled:opacity-50';
</script>

<template>
    <div
        role="toolbar"
        :aria-label="t.label"
        class="relative flex items-center gap-0.5 overflow-x-auto sm:flex-wrap sm:gap-1.5 sm:overflow-visible"
        data-testid="editor-toolbar"
    >
        <div class="flex shrink-0 gap-1 sm:gap-1.5">
            <button
                type="button"
                :class="button"
                :disabled="!canUndo"
                :aria-label="undoTitle"
                :title="`${undoTitle} (${t.shortcut_undo})`"
                aria-keyshortcuts="Control+Z"
                data-testid="undo"
                @click="emit('undo')"
            >
                <EditorIcon name="undo" />
                <span class="hidden lg:inline">{{ t.undo }}</span>
            </button>
            <button
                type="button"
                :class="button"
                :disabled="!canRedo"
                :aria-label="redoTitle"
                :title="`${redoTitle} (${t.shortcut_redo})`"
                aria-keyshortcuts="Control+Y Control+Shift+Z"
                data-testid="redo"
                @click="emit('redo')"
            >
                <EditorIcon name="redo" />
                <span class="hidden lg:inline">{{ t.redo }}</span>
            </button>
        </div>

        <div class="flex shrink-0 items-center gap-1 sm:gap-1.5">
            <button
                type="button"
                :class="button"
                :aria-label="t.zoom_out"
                :title="t.zoom_out"
                data-testid="zoom-out"
                @click="emit('zoomOut')"
            >
                <EditorIcon name="zoom-out" />
            </button>
            <label :for="zoomId" class="sr-only">{{ t.zoom_value }}</label>
            <input
                :id="zoomId"
                type="number"
                inputmode="numeric"
                :min="Math.round(MIN_SCALE * 100)"
                :max="Math.round(MAX_SCALE * 100)"
                step="5"
                :value="percent"
                class="h-9 w-13 rounded-md border border-stone-300 bg-white px-1.5 text-right text-sm tabular-nums focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-orange-700 sm:h-10 sm:w-16"
                data-testid="zoom-value"
                @change="onZoomInput"
            />
            <button
                type="button"
                :class="button"
                :aria-label="t.zoom_in"
                :title="t.zoom_in"
                data-testid="zoom-in"
                @click="emit('zoomIn')"
            >
                <EditorIcon name="zoom-in" />
            </button>
            <button
                type="button"
                :class="button"
                :aria-label="t.zoom_fit"
                :title="t.zoom_fit"
                data-testid="zoom-fit"
                @click="emit('fit')"
            >
                <EditorIcon name="fit" />
            </button>
            <button
                type="button"
                :class="button"
                :aria-label="t.zoom_actual"
                :title="t.zoom_actual"
                data-testid="zoom-actual"
                @click="emit('actual')"
            >
                <span aria-hidden="true" class="font-semibold tabular-nums">1:1</span>
            </button>
        </div>

        <div class="flex shrink-0 gap-1 sm:gap-1.5">
            <button
                type="button"
                :class="[button, comparing ? 'border-orange-700 bg-orange-50' : '']"
                :aria-pressed="comparing"
                :title="t.compare"
                data-testid="compare-toggle"
                @click="emit('toggleCompare')"
            >
                <EditorIcon name="compare" />
                <span class="hidden sm:inline">{{ t.compare }}</span>
                <span class="sr-only sm:hidden">{{ t.compare }}</span>
            </button>
            <button
                type="button"
                :class="[button, holding ? 'border-orange-700 bg-orange-50' : '', 'touch-none select-none']"
                :aria-pressed="holding"
                :title="t.hold_original_hint"
                aria-keyshortcuts="Space"
                data-hold-original
                data-testid="hold-original"
                @pointerdown.prevent="emit('hold', true)"
                @pointerup="emit('hold', false)"
                @pointercancel="emit('hold', false)"
                @pointerleave="holding && emit('hold', false)"
                @contextmenu.prevent
            >
                <EditorIcon name="eye" />
                <span class="hidden sm:inline">{{ t.hold_original }}</span>
                <span class="sr-only sm:hidden">{{ t.hold_original }}</span>
            </button>
        </div>
    </div>
</template>
