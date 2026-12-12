<script setup lang="ts">
/**
 * Panel "Area teks": status deteksi (T-13), alat area manual, gabung/pisah & pengaturan area terpilih (T-14),
 * sakelar Baris/Kata, dan daftar area yang dapat dipilih dengan papan ketik (padanan klik di kanvas).
 */
import RunProgress from '@/components/RunProgress.vue';
import RegionEditor from '@/components/editor/RegionEditor.vue';
import { fill } from '@/lib/format';
import { defaultRect, type Granularity, type Point } from '@/lib/regions';
import { useRegions } from '@/stores/regions';
import type { EditorStrings } from '@/types/editor';
import type { RunStrings } from '@/types/runs';
import { computed, useId } from 'vue';

const props = defineProps<{
    strings: EditorStrings['regions'];
    runStrings: RunStrings;
    autoDetect: boolean;
    image: { width: number; height: number };
    /** Titik tengah tampilan kanvas (koordinat gambar) untuk "Tambah di tengah". */
    viewCenter: Point;
}>();

const regions = useRegions();
const ids = { granularity: useId(), drawHint: useId(), summary: useId() };

const items = computed(() =>
    regions.visible.map((region) => {
        const text = region.text?.trim() || props.strings.untitled;
        const base =
            region.score === null
                ? fill(props.strings.item_no_score, { text })
                : fill(props.strings.item, { text, score: Math.round(region.score * 100) });
        return {
            id: region.id,
            label: region.granularity === 'block' ? fill(props.strings.item_block, { text: base }) : base,
            manual: region.source === 'manual' && region.granularity !== 'block',
            checked: regions.selectedSet.has(region.id),
        };
    }),
);

const lineCount = computed(() => regions.regions.filter((r) => r.granularity === 'line' && r.source === 'ocr').length);
const summary = computed(() =>
    regions.selected.length === 0
        ? props.strings.none_selected
        : fill(props.strings.selected, { count: regions.selected.length, total: items.value.length }),
);
const showRun = computed(() => regions.run !== null && (regions.detecting || regions.run.status === 'failed'));
const selectedWordOnly = computed(
    () => regions.selected.length > 0 && regions.selectedEditable.length < regions.selected.length,
);
const noticeText = computed(() => (regions.notice ? props.strings.notices[regions.notice] : ''));

const options: Granularity[] = ['line', 'word'];

function addAtCenter(): void {
    void regions.add(defaultRect(props.viewCenter, props.image));
}
</script>

<template>
    <section aria-labelledby="panel-regions" class="space-y-3" data-testid="regions-panel">
        <h2 id="panel-regions" class="font-semibold text-stone-900">{{ strings.heading }}</h2>

        <RunProgress v-if="showRun" :run="regions.run" :strings="runStrings" />
        <p v-if="regions.error" role="alert" class="font-medium text-red-800" data-testid="regions-error">
            {{ regions.error }}
        </p>
        <p role="status" class="sr-only" data-testid="regions-notice">{{ noticeText }}</p>

        <template v-if="!regions.detected && !regions.detecting">
            <p class="text-stone-700" data-testid="regions-not-detected">
                {{ strings.not_detected }}
                <template v-if="!autoDetect"> {{ strings.auto_off }}</template>
            </p>
            <button
                type="button"
                class="w-full rounded-md bg-orange-700 px-4 py-2.5 font-semibold text-white hover:bg-orange-800 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-orange-700"
                data-testid="regions-detect"
                @click="regions.detect()"
            >
                {{ strings.detect }}
            </button>
        </template>

        <template v-else-if="regions.detected && items.length === 0 && !regions.drawing">
            <p class="text-stone-800" data-testid="regions-empty">{{ strings.empty }}</p>
            <p class="text-sm text-stone-700">{{ strings.empty_hint }}</p>
            <button
                type="button"
                class="w-full rounded-md bg-orange-700 px-4 py-2.5 font-semibold text-white hover:bg-orange-800 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-orange-700"
                data-testid="regions-add-manual"
                @click="regions.setDrawing(true)"
            >
                {{ strings.add_manual }}
            </button>
        </template>

        <div role="group" :aria-label="strings.tools" class="flex flex-wrap gap-2" data-testid="regions-tools">
            <button
                type="button"
                class="rounded-md border px-3 py-2 text-sm font-medium focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-orange-700"
                :class="
                    regions.drawing
                        ? 'border-orange-800 bg-orange-700 text-white'
                        : 'border-stone-400 text-stone-900 hover:bg-stone-100'
                "
                :aria-pressed="regions.drawing"
                :aria-describedby="regions.drawing ? ids.drawHint : undefined"
                data-testid="regions-draw"
                @click="regions.setDrawing(!regions.drawing)"
            >
                {{ strings.draw }}
            </button>
            <button
                type="button"
                class="rounded-md border border-stone-400 px-3 py-2 text-sm font-medium text-stone-900 hover:bg-stone-100 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-orange-700 disabled:opacity-50"
                :disabled="regions.saving"
                data-testid="regions-add-center"
                @click="addAtCenter"
            >
                {{ strings.add_center }}
            </button>
        </div>
        <p
            v-if="regions.drawing"
            :id="ids.drawHint"
            class="rounded-md bg-orange-50 px-3 py-2 text-sm text-stone-800"
            data-testid="regions-draw-hint"
        >
            {{ strings.draw_hint }}
        </p>

        <template v-if="items.length > 0">
            <p v-if="lineCount > 0" class="text-sm text-stone-700" data-testid="regions-found">
                {{ fill(strings.found, { lines: lineCount }) }}
            </p>

            <fieldset class="flex items-center gap-3">
                <legend class="sr-only">{{ strings.granularity }}</legend>
                <span aria-hidden="true" class="text-sm text-stone-700">{{ strings.granularity }}</span>
                <div class="inline-flex rounded-md border border-stone-300 p-0.5">
                    <label
                        v-for="option in options"
                        :key="option"
                        class="cursor-pointer rounded px-3 py-1.5 text-sm font-medium has-checked:bg-stone-800 has-checked:text-white has-focus-visible:outline-2 has-focus-visible:outline-orange-700"
                    >
                        <input
                            type="radio"
                            class="sr-only"
                            :name="ids.granularity"
                            :value="option"
                            :checked="regions.granularity === option"
                            :data-testid="`granularity-${option}`"
                            @change="regions.setGranularity(option)"
                        />
                        {{ strings[option] }}
                    </label>
                </div>
            </fieldset>

            <p :id="ids.summary" role="status" class="text-sm text-stone-800" data-testid="regions-summary">
                {{ summary }}
            </p>
            <div class="-mt-1 flex flex-wrap items-center gap-2">
                <button
                    type="button"
                    class="rounded px-2 py-1 text-sm font-medium text-orange-800 underline underline-offset-2 hover:bg-stone-100 focus-visible:outline-2 focus-visible:outline-orange-700"
                    data-testid="regions-select-all"
                    @click="regions.selectAll()"
                >
                    {{ strings.select_all }}
                </button>
                <button
                    type="button"
                    class="rounded px-2 py-1 text-sm font-medium text-orange-800 underline underline-offset-2 hover:bg-stone-100 focus-visible:outline-2 focus-visible:outline-orange-700 disabled:no-underline disabled:opacity-50"
                    :disabled="regions.selected.length === 0"
                    data-testid="regions-clear"
                    @click="regions.clear()"
                >
                    {{ strings.clear }}
                </button>
            </div>

            <ul
                :aria-label="strings.list_label"
                class="max-h-64 divide-y divide-stone-200 overflow-y-auto rounded-md border border-stone-300"
                data-testid="regions-list"
            >
                <li v-for="item in items" :key="item.id">
                    <label
                        class="flex min-h-11 cursor-pointer items-center gap-3 px-3 py-2 hover:bg-stone-50 has-checked:bg-orange-50"
                    >
                        <input
                            type="checkbox"
                            class="size-4 shrink-0 accent-orange-700"
                            :checked="item.checked"
                            :data-testid="`region-${item.id}`"
                            @change="regions.toggle(item.id)"
                        />
                        <span class="min-w-0 break-words text-stone-900">{{ item.label }}</span>
                        <span
                            v-if="item.manual"
                            class="ml-auto shrink-0 rounded bg-stone-200 px-1.5 py-0.5 text-xs text-stone-800"
                            >{{ strings.manual_badge }}</span
                        >
                    </label>
                </li>
            </ul>
            <p class="text-sm text-stone-600">{{ strings.canvas_hint }}</p>

            <div v-if="regions.canMerge" class="space-y-1">
                <button
                    type="button"
                    class="w-full rounded-md border border-violet-700 px-3 py-2 text-sm font-semibold text-violet-900 hover:bg-violet-50 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-orange-700 disabled:opacity-50"
                    :disabled="regions.saving"
                    data-testid="regions-merge"
                    @click="regions.merge()"
                >
                    {{ strings.merge }}
                </button>
                <p class="text-sm text-stone-600">{{ strings.merge_hint }}</p>
            </div>
            <p v-if="selectedWordOnly" class="text-sm text-stone-700" data-testid="regions-words-readonly">
                {{ strings.words_readonly }}
            </p>

            <RegionEditor
                v-if="regions.active"
                :region="regions.active"
                :image="image"
                :strings="strings"
                :busy="regions.saving"
                @update="(changes) => regions.active && regions.update(regions.active.id, changes)"
                @remove="regions.active && regions.remove(regions.active.id)"
                @split="regions.active && regions.split(regions.active.id)"
            />
        </template>

        <button
            v-if="regions.detected && !regions.detecting"
            type="button"
            class="rounded-md border border-stone-400 px-3 py-2 text-sm font-medium text-stone-900 hover:bg-stone-100 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-orange-700"
            data-testid="regions-redetect"
            @click="regions.detect()"
        >
            {{ strings.redetect }}
        </button>
    </section>
</template>
