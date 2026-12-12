<script setup lang="ts">
/**
 * Panel "Hapus teks" (T-16): metode per area terpilih (Otomatis / Cepat saja / Warna rata), warna untuk
 * Warna rata, "Hapus teks terpilih" dan "Hapus semua teks", serta status hapus & "sedang dihaluskan…".
 * Hasil hapus adalah revisi biasa: bisa diurungkan lewat riwayat.
 */
import RunProgress from '@/components/RunProgress.vue';
import { ERASE_METHODS, type EraseMethod } from '@/lib/erase';
import { fill } from '@/lib/format';
import { useErase } from '@/stores/erase';
import { useRegions } from '@/stores/regions';
import type { EditorStrings } from '@/types/editor';
import type { RunStrings } from '@/types/runs';
import { computed, useId } from 'vue';

const props = defineProps<{
    strings: EditorStrings['erase'];
    runStrings: RunStrings;
    untitled: string;
}>();

const erase = useErase();
const regions = useRegions();
const ids = { perArea: useId(), all: useId(), allHint: useId(), flatAuto: useId(), flatPick: useId() };

const selected = computed(() =>
    regions.selected.map((id) => {
        const name = regions.byId.get(id)?.text?.trim() || props.untitled;
        return { id, name, method: erase.methodOf(id), label: fill(props.strings.area_method, { name }) };
    }),
);
const needsColor = computed(() => erase.allMethod === 'flat' || selected.value.some((item) => item.method === 'flat'));
const busy = computed(() => erase.erasing);

const noticeText = computed(() => {
    switch (erase.notice) {
        case 'done':
            return fill(props.strings.done, { count: erase.patches });
        case 'refined':
            return props.strings.refined;
        case 'superseded':
            return props.strings.superseded;
        case 'refine_failed':
            return fill(props.strings.refine_failed, { message: erase.refineError ?? '' });
        default:
            return '';
    }
});

function onFlatAuto(event: Event): void {
    erase.setFlatColor((event.target as HTMLInputElement).checked ? null : '#ffffff');
}
</script>

<template>
    <section
        aria-labelledby="panel-erase"
        class="mt-5 space-y-3 border-t border-stone-200 pt-4"
        data-testid="erase-panel"
    >
        <h2 id="panel-erase" class="font-semibold text-stone-900">{{ strings.heading }}</h2>

        <p v-if="selected.length === 0" class="text-sm text-stone-700" data-testid="erase-pick">
            {{ strings.pick_first }}
        </p>
        <fieldset v-else class="space-y-2" data-testid="erase-methods">
            <legend :id="ids.perArea" class="text-sm font-medium text-stone-900">{{ strings.per_area }}</legend>
            <div v-for="item in selected" :key="item.id" class="flex flex-wrap items-center gap-x-3 gap-y-1">
                <label :for="`erase-method-${item.id}`" class="min-w-0 flex-1 truncate text-sm text-stone-800">
                    <span class="sr-only">{{ item.label }}</span>
                    <span aria-hidden="true">{{ item.name }}</span>
                </label>
                <select
                    :id="`erase-method-${item.id}`"
                    :value="item.method"
                    class="h-10 w-40 rounded-md border border-stone-300 bg-white px-2 text-sm"
                    :data-testid="`erase-method-${item.id}`"
                    @change="erase.setMethod(item.id, ($event.target as HTMLSelectElement).value as EraseMethod)"
                >
                    <option v-for="m in ERASE_METHODS" :key="m" :value="m">{{ strings.methods[m] }}</option>
                </select>
            </div>
        </fieldset>

        <dl class="space-y-1 text-sm text-stone-700">
            <div v-for="m in ERASE_METHODS" :key="m">
                <dt class="inline font-medium text-stone-900">{{ strings.methods[m] }}:</dt>
                <dd class="inline">{{ strings.method_hints[m] }}</dd>
            </div>
        </dl>

        <button
            type="button"
            class="w-full rounded-md bg-orange-700 px-4 py-2 font-medium text-white hover:bg-orange-800 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-orange-700 disabled:cursor-not-allowed disabled:bg-stone-400"
            :disabled="busy || selected.length === 0"
            data-testid="erase-selected"
            @click="erase.erase(regions.selected)"
        >
            {{ fill(strings.erase_selected, { count: selected.length }) }}
        </button>

        <div>
            <label :for="ids.all" class="block text-sm font-medium text-stone-900">{{ strings.all_method }}</label>
            <div class="mt-1 flex flex-wrap gap-2">
                <select
                    :id="ids.all"
                    :value="erase.allMethod"
                    class="h-10 w-40 rounded-md border border-stone-300 bg-white px-2 text-sm"
                    data-testid="erase-all-method"
                    @change="erase.setAllMethod(($event.target as HTMLSelectElement).value as EraseMethod)"
                >
                    <option v-for="m in ERASE_METHODS" :key="m" :value="m">{{ strings.methods[m] }}</option>
                </select>
                <button
                    type="button"
                    class="rounded-md border border-stone-400 px-3 py-2 text-sm font-medium text-stone-900 hover:bg-stone-100 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-orange-700 disabled:cursor-not-allowed disabled:text-stone-500"
                    :disabled="busy"
                    data-testid="erase-all"
                    @click="erase.eraseAll()"
                >
                    {{ strings.erase_all }}
                </button>
            </div>
        </div>

        <fieldset v-if="needsColor" class="space-y-2" data-testid="erase-flat">
            <legend class="text-sm font-medium text-stone-900">{{ strings.flat_color }}</legend>
            <div class="flex items-center gap-3">
                <input
                    :id="ids.flatAuto"
                    type="checkbox"
                    class="size-5 accent-orange-700"
                    :checked="erase.flatColor === null"
                    data-testid="erase-flat-auto"
                    @change="onFlatAuto"
                />
                <label :for="ids.flatAuto" class="text-sm text-stone-900">{{ strings.flat_auto }}</label>
            </div>
            <div v-if="erase.flatColor !== null" class="flex items-center gap-3">
                <label :for="ids.flatPick" class="text-sm text-stone-900">{{ strings.flat_pick }}</label>
                <input
                    :id="ids.flatPick"
                    type="color"
                    :value="erase.flatColor"
                    class="h-10 w-16 rounded-md border border-stone-300 bg-white"
                    data-testid="erase-flat-color"
                    @change="erase.setFlatColor(($event.target as HTMLInputElement).value)"
                />
                <span class="font-mono text-sm text-stone-800">{{ erase.flatColor }}</span>
            </div>
        </fieldset>

        <RunProgress v-if="erase.run && erase.erasing" :run="erase.run" :strings="runStrings" />
        <p role="status" class="min-h-5 text-sm text-stone-800" data-testid="erase-status">
            <span v-if="erase.erasing">{{ strings.erasing }}</span>
            <span v-else>{{ noticeText }}</span>
        </p>
        <p
            v-if="erase.refining.length > 0"
            class="flex items-center gap-2 text-sm font-medium text-stone-900"
            data-testid="erase-refining"
        >
            <span
                class="size-2.5 animate-pulse rounded-full bg-orange-700 motion-reduce:animate-none"
                aria-hidden="true"
            />
            <span role="status">{{ fill(strings.refining, { count: erase.refining.length }) }}</span>
        </p>
        <p v-if="erase.error" role="alert" class="text-sm font-medium text-red-800" data-testid="erase-error">
            {{ erase.error }}
        </p>
    </section>
</template>
