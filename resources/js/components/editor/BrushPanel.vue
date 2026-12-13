<script setup lang="ts">
/**
 * Panel "Kuas masker" (T-17): alat Tambah / Kurangi / Pulihkan, ukuran kuas (slider + angka), sapuan kotak
 * dengan angka (padanan tanpa seret, WCAG 2.5.7), dan "Hapus ulang" yang hanya memproses area yang berubah.
 * Setiap sapuan adalah satu langkah riwayat.
 */
import RunProgress from '@/components/RunProgress.vue';
import { clampBrush, maskChanged, maskSources, MAX_BRUSH, MIN_BRUSH, type BrushTool } from '@/lib/brush';
import { ERASE_METHODS, type EraseMethod } from '@/lib/erase';
import { fill } from '@/lib/format';
import { useBrush } from '@/stores/brush';
import { useEditorDocument } from '@/stores/editorDocument';
import { useErase } from '@/stores/erase';
import type { EditorStrings } from '@/types/editor';
import type { RunStrings } from '@/types/runs';
import { computed, reactive, ref, useId, watch } from 'vue';

const props = defineProps<{
    strings: EditorStrings['brush'];
    methods: EditorStrings['erase']['methods'];
    runStrings: RunStrings;
    image: { width: number; height: number };
}>();

const brush = useBrush();
const editor = useEditorDocument();
const erase = useErase();
const ids = {
    toolHint: useId(),
    size: useId(),
    sizeNumber: useId(),
    sizeHint: useId(),
    method: useId(),
    rectHint: useId(),
};
const TOOLS = ['off', 'add', 'subtract', 'restore'] as const;

const sizeInput = ref(brush.size);
watch(
    () => brush.size,
    (value) => (sizeInput.value = value),
);
function onSize(value: number): void {
    brush.setSize(value);
    sizeInput.value = brush.size;
}

const rect = reactive({ x: 0, y: 0, width: 100, height: 100 });
const rectError = ref<string | null>(null);

const current = computed(() => brush.tool ?? 'off');
const changed = computed(() => maskChanged(editor.document));
const hasMask = computed(() => !!editor.document && maskSources(editor.document).length > 0);
const busyErase = computed(() => erase.erasing);
const remasking = computed(() => erase.erasing && erase.run?.type === 'erase_mask');

const maskStatus = computed(() => {
    if (changed.value) return props.strings.changed;
    return hasMask.value ? props.strings.unchanged : props.strings.empty;
});

/** Status terbaru yang diumumkan: sapuan atau Hapus ulang, mana yang terakhir terjadi. */
const last = ref<'brush' | 'erase'>('brush');
watch(
    () => brush.notice,
    () => (last.value = 'brush'),
);
watch(
    () => erase.notice,
    () => (last.value = 'erase'),
);
watch(
    () => brush.saving,
    (n) => {
        if (n > 0) last.value = 'brush';
    },
);

const status = computed(() => {
    if (brush.loading) return props.strings.loading;
    if (brush.saving > 0) return props.strings.saving;
    if (remasking.value) return props.strings.rerunning;
    if (last.value === 'erase' && erase.notice === 'remasked') {
        return fill(props.strings.rerun_done, { patches: erase.patches, restores: erase.restores });
    }
    return brush.notice === 'saved' ? props.strings.saved : '';
});

function setTool(value: (typeof TOOLS)[number]): void {
    brush.setTool(value === 'off' ? null : (value as BrushTool));
}

function clampRect(): { x: number; y: number; width: number; height: number } | null {
    const x = Math.min(Math.max(Math.round(rect.x), 0), props.image.width - 1);
    const y = Math.min(Math.max(Math.round(rect.y), 0), props.image.height - 1);
    const width = Math.min(Math.max(Math.round(rect.width), 1), props.image.width - x);
    const height = Math.min(Math.max(Math.round(rect.height), 1), props.image.height - y);
    if (![x, y, width, height].every(Number.isFinite)) return null;
    return { x, y, width, height };
}

function applyRect(): void {
    rectError.value = null;
    if (!brush.tool) {
        rectError.value = props.strings.pick_tool;
        return;
    }
    const box = clampRect();
    if (!box) return;
    Object.assign(rect, box);
    void brush.apply({ kind: 'rect', rect: box });
}
</script>

<template>
    <section
        aria-labelledby="panel-brush"
        class="mt-5 space-y-3 border-t border-stone-200 pt-4"
        data-testid="brush-panel"
    >
        <h2 id="panel-brush" class="font-semibold text-stone-900">{{ strings.heading }}</h2>

        <fieldset class="space-y-1" :aria-describedby="ids.toolHint">
            <legend class="text-sm font-medium text-stone-900">{{ strings.tool }}</legend>
            <div v-for="t in TOOLS" :key="t" class="flex items-center gap-3">
                <input
                    :id="`brush-tool-${t}`"
                    type="radio"
                    name="brush-tool"
                    class="size-5 accent-orange-700"
                    :value="t"
                    :checked="current === t"
                    :data-testid="`brush-tool-${t}`"
                    @change="setTool(t)"
                />
                <label :for="`brush-tool-${t}`" class="text-sm text-stone-900">{{ strings.tools[t] }}</label>
            </div>
        </fieldset>
        <p :id="ids.toolHint" class="text-sm text-stone-700" data-testid="brush-tool-hint">
            {{ strings.tool_hints[current] }}
            <template v-if="brush.tool"> {{ strings.canvas_hint }}</template>
        </p>

        <div>
            <label :for="ids.size" class="block text-sm font-medium text-stone-900">{{ strings.size }}</label>
            <div class="mt-1 flex items-center gap-3">
                <input
                    :id="ids.size"
                    type="range"
                    :min="MIN_BRUSH"
                    :max="MAX_BRUSH"
                    step="1"
                    :value="brush.size"
                    :aria-describedby="ids.sizeHint"
                    class="h-10 min-w-0 flex-1 accent-orange-700"
                    data-testid="brush-size-slider"
                    @input="onSize(Number(($event.target as HTMLInputElement).value))"
                />
                <input
                    :id="ids.sizeNumber"
                    v-model.number="sizeInput"
                    type="number"
                    :min="MIN_BRUSH"
                    :max="MAX_BRUSH"
                    step="1"
                    inputmode="numeric"
                    :aria-label="strings.size"
                    :aria-describedby="ids.sizeHint"
                    class="h-10 w-20 rounded-md border border-stone-300 px-2 text-right tabular-nums"
                    data-testid="brush-size"
                    @change="onSize(clampBrush(Number(sizeInput)))"
                />
            </div>
            <p :id="ids.sizeHint" class="mt-1 text-sm text-stone-700">
                {{ fill(strings.size_hint, { min: MIN_BRUSH, max: MAX_BRUSH }) }}
            </p>
        </div>

        <details class="rounded-md border border-stone-300 px-3 py-2" data-testid="brush-rect">
            <summary class="cursor-pointer text-sm font-medium text-stone-900">{{ strings.rect }}</summary>
            <p :id="ids.rectHint" class="mt-2 text-sm text-stone-700">{{ strings.rect_hint }}</p>
            <div class="mt-2 grid grid-cols-2 gap-2">
                <div v-for="field in ['x', 'y', 'width', 'height'] as const" :key="field">
                    <label :for="`brush-rect-${field}`" class="block text-sm text-stone-800">
                        {{ strings[`rect_${field}`] }}
                    </label>
                    <input
                        :id="`brush-rect-${field}`"
                        v-model.number="rect[field]"
                        type="number"
                        :min="field === 'x' || field === 'y' ? 0 : 1"
                        :max="field === 'x' || field === 'width' ? image.width : image.height"
                        step="1"
                        inputmode="numeric"
                        :aria-describedby="ids.rectHint"
                        class="mt-1 h-10 w-full rounded-md border border-stone-300 px-2 tabular-nums"
                        :data-testid="`brush-rect-${field}`"
                    />
                </div>
            </div>
            <button
                type="button"
                class="mt-2 rounded-md border border-stone-400 px-3 py-2 text-sm font-medium text-stone-900 hover:bg-stone-100 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-orange-700 disabled:cursor-not-allowed disabled:text-stone-500"
                :disabled="brush.loading"
                data-testid="brush-rect-apply"
                @click="applyRect"
            >
                {{ strings.rect_apply }}
            </button>
            <p
                v-if="rectError"
                role="alert"
                class="mt-1 text-sm font-medium text-red-800"
                data-testid="brush-rect-error"
            >
                {{ rectError }}
            </p>
        </details>

        <p class="text-sm text-stone-800" data-testid="brush-mask-status">{{ maskStatus }}</p>
        <div>
            <label :for="ids.method" class="block text-sm font-medium text-stone-900">{{ strings.rerun_method }}</label>
            <div class="mt-1 flex flex-wrap gap-2">
                <select
                    :id="ids.method"
                    :value="erase.remaskMethod"
                    class="h-10 w-40 rounded-md border border-stone-300 bg-white px-2 text-sm"
                    data-testid="brush-rerun-method"
                    @change="erase.setRemaskMethod(($event.target as HTMLSelectElement).value as EraseMethod)"
                >
                    <option v-for="m in ERASE_METHODS" :key="m" :value="m">{{ methods[m] }}</option>
                </select>
                <button
                    type="button"
                    class="rounded-md bg-orange-700 px-3 py-2 text-sm font-medium text-white hover:bg-orange-800 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-orange-700 disabled:cursor-not-allowed disabled:bg-stone-400"
                    :disabled="!changed || busyErase || brush.saving > 0"
                    data-testid="brush-rerun"
                    @click="erase.eraseMask()"
                >
                    {{ strings.rerun }}
                </button>
            </div>
        </div>

        <RunProgress v-if="remasking && erase.run" :run="erase.run" :strings="runStrings" />
        <p role="status" class="min-h-5 text-sm text-stone-800" data-testid="brush-status">{{ status }}</p>
        <p
            v-if="erase.error && erase.run?.type === 'erase_mask'"
            role="alert"
            class="text-sm font-medium text-red-800"
            data-testid="brush-rerun-error"
        >
            {{ erase.error }}
        </p>
        <p v-if="brush.error" role="alert" class="text-sm font-medium text-red-800" data-testid="brush-error">
            {{ brush.error }}
        </p>
    </section>
</template>
