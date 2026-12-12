<script setup lang="ts">
/**
 * Panel "Masker teks" (T-15): tampilkan/sembunyikan lapisan masker area terpilih, pelebaran (px), serta warna
 * dan gaya lapisan. Status & area yang jatuh ke kotak (kurang yakin) disebutkan dengan teks, tidak hanya warna.
 */
import { fill } from '@/lib/format';
import { MASK_COLORS, MASK_STYLES, MAX_DILATE, type MaskColor, type MaskStyle } from '@/lib/mask';
import { useMask } from '@/stores/mask';
import { useRegions } from '@/stores/regions';
import type { EditorStrings } from '@/types/editor';
import { computed, ref, useId, watch } from 'vue';

const props = defineProps<{
    strings: EditorStrings['mask'];
    untitled: string;
}>();

const mask = useMask();
const regions = useRegions();
const ids = { show: useId(), showHint: useId(), dilate: useId(), dilateHint: useId(), color: useId(), style: useId() };
const colors = Object.keys(MASK_COLORS) as MaskColor[];

// Nilai ketikan disimpan lokal; diterapkan saat `change` (Enter/blur) agar tidak memicu run tiap ketukan.
const dilateInput = ref(mask.dilate);
watch(
    () => mask.dilate,
    (value) => (dilateInput.value = value),
);

const status = computed(() => {
    if (!mask.visible) return '';
    if (regions.selected.length === 0) return props.strings.pick_first;
    if (mask.building) return props.strings.building;
    if (mask.result) {
        return fill(props.strings.ready, { count: mask.result.regions.length, dilate: mask.result.dilate });
    }
    return '';
});

const lowConfidence = computed(() =>
    mask.lowConfidence.map((item) => ({
        id: item.id,
        text: regions.byId.get(item.id)?.text?.trim() || props.untitled,
    })),
);

function onDilate(): void {
    void mask.setDilate(Number(dilateInput.value));
    dilateInput.value = mask.dilate;
}

function retry(): void {
    void mask.build(regions.selected);
}
</script>

<template>
    <section
        aria-labelledby="panel-mask"
        class="mt-5 space-y-3 border-t border-stone-200 pt-4"
        data-testid="mask-panel"
    >
        <h2 id="panel-mask" class="font-semibold text-stone-900">{{ strings.heading }}</h2>

        <div class="flex items-start gap-3">
            <input
                :id="ids.show"
                type="checkbox"
                class="mt-1 size-5 shrink-0 accent-orange-700"
                :checked="mask.visible"
                :aria-describedby="ids.showHint"
                data-testid="mask-visible"
                @change="mask.setVisible(($event.target as HTMLInputElement).checked)"
            />
            <div>
                <label :for="ids.show" class="font-medium text-stone-900">{{ strings.show }}</label>
                <p :id="ids.showHint" class="text-sm text-stone-700">{{ strings.show_hint }}</p>
            </div>
        </div>

        <p role="status" class="min-h-5 text-sm text-stone-800" data-testid="mask-status">{{ status }}</p>
        <p v-if="mask.error" role="alert" class="text-sm font-medium text-red-800" data-testid="mask-error">
            {{ mask.error }}
        </p>
        <button
            v-if="mask.error && mask.visible"
            type="button"
            class="rounded-md border border-stone-400 px-3 py-2 text-sm font-medium text-stone-900 hover:bg-stone-100 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-orange-700"
            data-testid="mask-retry"
            @click="retry"
        >
            {{ strings.retry }}
        </button>

        <div v-if="mask.visible && lowConfidence.length > 0" class="text-sm text-stone-800" data-testid="mask-low">
            <p>{{ fill(strings.low_confidence, { count: lowConfidence.length }) }}</p>
            <ul class="mt-1 list-disc pl-5">
                <li v-for="item in lowConfidence" :key="item.id">{{ item.text }}</li>
            </ul>
        </div>

        <div>
            <label :for="ids.dilate" class="block text-sm font-medium text-stone-900">{{ strings.dilate }}</label>
            <input
                :id="ids.dilate"
                v-model.number="dilateInput"
                type="number"
                min="0"
                :max="MAX_DILATE"
                step="1"
                inputmode="numeric"
                :aria-describedby="ids.dilateHint"
                class="mt-1 h-10 w-24 rounded-md border border-stone-300 px-2 tabular-nums"
                data-testid="mask-dilate"
                @change="onDilate"
            />
            <p :id="ids.dilateHint" class="mt-1 text-sm text-stone-700">
                {{ fill(strings.dilate_hint, { max: MAX_DILATE }) }}
            </p>
            <p v-if="mask.settingsError" class="mt-1 text-sm text-stone-700" data-testid="mask-settings-failed">
                {{ strings.settings_failed }}
            </p>
        </div>

        <div class="grid grid-cols-1 gap-3 min-[400px]:grid-cols-2">
            <div>
                <label :for="ids.color" class="block text-sm font-medium text-stone-900">{{ strings.color }}</label>
                <select
                    :id="ids.color"
                    :value="mask.color"
                    class="mt-1 h-10 w-full rounded-md border border-stone-300 bg-white px-2"
                    data-testid="mask-color"
                    @change="mask.setColor(($event.target as HTMLSelectElement).value as MaskColor)"
                >
                    <option v-for="c in colors" :key="c" :value="c">{{ strings.colors[c] }}</option>
                </select>
            </div>
            <div>
                <label :for="ids.style" class="block text-sm font-medium text-stone-900">{{ strings.style }}</label>
                <select
                    :id="ids.style"
                    :value="mask.style"
                    class="mt-1 h-10 w-full rounded-md border border-stone-300 bg-white px-2"
                    data-testid="mask-style"
                    @change="mask.setStyle(($event.target as HTMLSelectElement).value as MaskStyle)"
                >
                    <option v-for="st in MASK_STYLES" :key="st" :value="st">{{ strings.styles[st] }}</option>
                </select>
            </div>
        </div>
    </section>
</template>
