<script setup lang="ts">
/**
 * Panel "Pilih objek (SAM)" (T-27, US-11): pilih objek dengan titik +/- atau kotak (dan padanan angka),
 * rapikan dengan kuas (T-17), atau langsung hapus (erase_mask).
 */
import { fill } from '@/lib/format';
import { useSegment, type SegmentMode } from '@/stores/segment';
import type { EditorStrings } from '@/types/editor';
import { ref, useId } from 'vue';

const props = defineProps<{
    strings: EditorStrings['segment'];
    image: { width: number; height: number };
}>();

const segment = useSegment();
const ids = { x: useId(), y: useId() };
const modes: SegmentMode[] = ['add', 'remove', 'box'];

const pointX = ref(Math.round(props.image.width / 2));
const pointY = ref(Math.round(props.image.height / 2));

function toggle(): void {
    if (segment.active) {
        segment.deactivate();
    } else {
        void segment.activate('add');
    }
}

function addManualPoint(label: 0 | 1): void {
    const x = Math.max(0, Math.min(props.image.width, Number(pointX.value) || 0));
    const y = Math.max(0, Math.min(props.image.height, Number(pointY.value) || 0));
    void segment.addPoint(x, y, label);
}
</script>

<template>
    <section
        aria-labelledby="panel-segment"
        class="mt-5 space-y-3 border-t border-stone-200 pt-4"
        data-testid="segment-panel"
    >
        <h2 id="panel-segment" class="font-semibold text-stone-900">{{ strings.heading }}</h2>
        <p class="text-xs text-stone-600">{{ strings.hint }}</p>

        <button
            type="button"
            class="w-full rounded-md border px-3 py-2 text-sm font-medium focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-orange-700"
            :class="
                segment.active
                    ? 'border-orange-700 bg-orange-50 text-orange-900'
                    : 'border-stone-300 bg-white text-stone-900 hover:bg-stone-100'
            "
            :aria-pressed="segment.active"
            data-testid="segment-toggle"
            @click="toggle"
        >
            {{ segment.active ? strings.stop : strings.start }}
        </button>

        <div v-if="segment.active" class="space-y-2.5">
            <div class="grid grid-cols-3 gap-1.5">
                <button
                    v-for="m in modes"
                    :key="m"
                    type="button"
                    class="min-h-9 rounded-md border px-2 py-1 text-xs font-medium focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-orange-700"
                    :class="
                        segment.mode === m
                            ? 'border-orange-700 bg-orange-700 text-white'
                            : 'border-stone-300 bg-white text-stone-800 hover:bg-stone-100'
                    "
                    :aria-pressed="segment.mode === m"
                    :data-testid="`segment-mode-${m}`"
                    @click="segment.mode = m"
                >
                    {{ strings.modes[m] }}
                </button>
            </div>

            <div class="grid grid-cols-2 gap-2">
                <div>
                    <label :for="ids.x" class="block text-xs font-medium text-stone-700">{{ strings.point_x }}</label>
                    <input
                        :id="ids.x"
                        v-model.number="pointX"
                        type="number"
                        min="0"
                        :max="image.width"
                        class="mt-1 h-9 w-full rounded-md border border-stone-300 px-2 text-right text-sm tabular-nums"
                        data-testid="segment-point-x"
                    />
                </div>
                <div>
                    <label :for="ids.y" class="block text-xs font-medium text-stone-700">{{ strings.point_y }}</label>
                    <input
                        :id="ids.y"
                        v-model.number="pointY"
                        type="number"
                        min="0"
                        :max="image.height"
                        class="mt-1 h-9 w-full rounded-md border border-stone-300 px-2 text-right text-sm tabular-nums"
                        data-testid="segment-point-y"
                    />
                </div>
            </div>

            <div class="grid grid-cols-2 gap-2">
                <button
                    type="button"
                    class="min-h-9 rounded-md border border-stone-300 bg-white px-2 py-1 text-xs font-medium text-stone-800 hover:bg-stone-100"
                    data-testid="segment-add-plus"
                    @click="addManualPoint(1)"
                >
                    {{ strings.add_point_plus }}
                </button>
                <button
                    type="button"
                    class="min-h-9 rounded-md border border-stone-300 bg-white px-2 py-1 text-xs font-medium text-stone-800 hover:bg-stone-100"
                    data-testid="segment-add-minus"
                    @click="addManualPoint(0)"
                >
                    {{ strings.add_point_minus }}
                </button>
            </div>
        </div>

        <p v-if="segment.embedding" role="status" class="text-sm text-stone-700">{{ strings.preparing }}</p>
        <p v-else-if="segment.predicting" role="status" class="text-sm text-stone-700">{{ strings.predicting }}</p>
        <p v-if="segment.error" role="alert" class="text-sm font-medium text-red-800" data-testid="segment-error">
            {{ segment.error }}
        </p>

        <div v-if="segment.mask" class="space-y-2 rounded-md border border-stone-200 bg-stone-50 p-3 text-sm">
            <p class="text-stone-800 tabular-nums" data-testid="segment-summary">
                {{
                    fill(strings.summary, {
                        points: segment.points.length,
                        area: segment.mask.area_px ?? 0,
                    })
                }}
            </p>
            <div class="grid grid-cols-2 gap-2">
                <button
                    type="button"
                    class="min-h-9 rounded-md border border-stone-300 bg-white px-2 py-1.5 text-xs font-medium text-stone-800 hover:bg-stone-100"
                    data-testid="segment-undo"
                    @click="segment.undoPrompt()"
                >
                    {{ strings.undo }}
                </button>
                <button
                    type="button"
                    class="min-h-9 rounded-md border border-stone-300 bg-white px-2 py-1.5 text-xs font-medium text-stone-800 hover:bg-stone-100"
                    data-testid="segment-clear"
                    @click="segment.clear()"
                >
                    {{ strings.clear }}
                </button>
            </div>
            <button
                type="button"
                class="w-full rounded-md border border-stone-400 bg-white px-3 py-2 text-sm font-medium text-stone-900 hover:bg-stone-100"
                data-testid="segment-to-brush"
                @click="segment.applyToBrush()"
            >
                {{ strings.to_brush }}
            </button>
            <button
                type="button"
                class="w-full rounded-md bg-orange-700 px-3 py-2 text-sm font-semibold text-white hover:bg-orange-800"
                data-testid="segment-erase"
                @click="segment.eraseObject()"
            >
                {{ strings.erase }}
            </button>
        </div>
    </section>
</template>
