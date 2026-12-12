<script setup lang="ts">
/**
 * Pengaturan area terpilih (T-14): isi teks lama, titik sudut sebagai input angka (padanan seret pegangan
 * di kanvas, WCAG 2.5.7), hapus, dan pisah blok.
 */
import { fill } from '@/lib/format';
import type { Point, TextRegion } from '@/lib/regions';
import type { EditorStrings } from '@/types/editor';
import { computed, ref, useId, watch } from 'vue';

const props = defineProps<{
    region: TextRegion;
    image: { width: number; height: number };
    strings: EditorStrings['regions'];
    busy: boolean;
}>();

const emit = defineEmits<{
    update: [changes: { polygon?: Point[]; text?: string | null }];
    remove: [];
    split: [];
}>();

const ids = { text: useId(), textHint: useId(), corners: useId() };
const corners = ['tl', 'tr', 'br', 'bl'] as const;

const text = ref(props.region.text ?? '');
watch(
    () => [props.region.id, props.region.text],
    () => (text.value = props.region.text ?? ''),
);
const textChanged = computed(() => text.value.trim() !== (props.region.text ?? '').trim());

function saveText(): void {
    if (textChanged.value) emit('update', { text: text.value.trim() === '' ? null : text.value.trim() });
}

function round(v: number): number {
    return Math.round(v * 10) / 10;
}

function onCorner(index: number, axis: 0 | 1, event: Event): void {
    const input = event.target as HTMLInputElement;
    const raw = Number(input.value);
    if (input.value.trim() === '' || !Number.isFinite(raw)) {
        input.value = String(round(props.region.polygon[index]![axis]));
        return;
    }
    const max = axis === 0 ? props.image.width : props.image.height;
    const value = round(Math.min(Math.max(raw, 0), max));
    if (value === round(props.region.polygon[index]![axis])) {
        input.value = String(value);
        return;
    }
    const polygon = props.region.polygon.map((p, i) => {
        if (i !== index) return [p[0], p[1]] as Point;
        return (axis === 0 ? [value, p[1]] : [p[0], value]) as Point;
    });
    emit('update', { polygon });
}
</script>

<template>
    <section
        aria-labelledby="panel-region-selected"
        class="space-y-3 rounded-md border border-stone-300 p-3"
        data-testid="region-editor"
    >
        <h3 id="panel-region-selected" class="font-semibold text-stone-900">
            {{ region.granularity === 'block' ? strings.selected_block : strings.selected_heading }}
        </h3>

        <div>
            <label :for="ids.text" class="block text-sm font-medium text-stone-800">{{ strings.old_text }}</label>
            <textarea
                :id="ids.text"
                v-model="text"
                rows="2"
                maxlength="500"
                :aria-describedby="ids.textHint"
                class="mt-1 w-full rounded-md border border-stone-300 px-2 py-1.5 text-stone-900"
                data-testid="region-text"
                @keydown.ctrl.enter.prevent="saveText"
            />
            <p :id="ids.textHint" class="text-sm text-stone-600">{{ strings.old_text_hint }}</p>
            <button
                type="button"
                class="mt-1 rounded-md border border-stone-400 px-3 py-1.5 text-sm font-medium hover:bg-stone-100 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-orange-700 disabled:opacity-50"
                :disabled="busy || !textChanged"
                data-testid="region-text-save"
                @click="saveText"
            >
                {{ strings.save_text }}
            </button>
        </div>

        <fieldset :aria-describedby="ids.corners">
            <legend class="text-sm font-medium text-stone-800">{{ strings.corners }}</legend>
            <p :id="ids.corners" class="text-sm text-stone-600">{{ strings.corner_hint }}</p>
            <div class="mt-2 grid grid-cols-2 gap-x-3 gap-y-2">
                <template v-for="(corner, index) in corners" :key="corner">
                    <label class="block text-sm text-stone-700">
                        {{ fill(strings.corner_x, { corner: strings.corner_names[corner] }) }}
                        <input
                            type="number"
                            step="1"
                            min="0"
                            :max="image.width"
                            :value="round(region.polygon[index]![0])"
                            :disabled="busy"
                            class="mt-0.5 h-10 w-full rounded-md border border-stone-300 px-2 tabular-nums"
                            :data-testid="`corner-${corner}-x`"
                            @change="onCorner(index, 0, $event)"
                        />
                    </label>
                    <label class="block text-sm text-stone-700">
                        {{ fill(strings.corner_y, { corner: strings.corner_names[corner] }) }}
                        <input
                            type="number"
                            step="1"
                            min="0"
                            :max="image.height"
                            :value="round(region.polygon[index]![1])"
                            :disabled="busy"
                            class="mt-0.5 h-10 w-full rounded-md border border-stone-300 px-2 tabular-nums"
                            :data-testid="`corner-${corner}-y`"
                            @change="onCorner(index, 1, $event)"
                        />
                    </label>
                </template>
            </div>
        </fieldset>

        <div class="flex flex-wrap gap-2">
            <button
                v-if="region.granularity === 'block'"
                type="button"
                class="rounded-md border border-stone-400 px-3 py-2 text-sm font-medium hover:bg-stone-100 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-orange-700 disabled:opacity-50"
                :disabled="busy"
                data-testid="region-split"
                @click="emit('split')"
            >
                {{ strings.split }}
            </button>
            <button
                type="button"
                class="rounded-md border border-red-700 px-3 py-2 text-sm font-medium text-red-800 hover:bg-red-50 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-orange-700 disabled:opacity-50"
                :disabled="busy"
                data-testid="region-delete"
                @click="emit('remove')"
            >
                {{ strings.delete }}
            </button>
        </div>
    </section>
</template>
