<script setup lang="ts">
/**
 * Panel "Timpa teks" (T-20): baca gaya teks asli area terpilih menjadi lapisan teks (run `style`), dan daftar
 * lapisan beserta gaya terbacanya (isi, outline, bayangan, ukuran, rotasi, perataan, kapitalisasi). Hasilnya
 * revisi biasa: bisa diurungkan. Penyuntingan atribut lewat input angka & pemilih warna menyusul (T-22).
 */
import RunProgress from '@/components/RunProgress.vue';
import { fill } from '@/lib/format';
import { layerFrame } from '@/lib/textLayer';
import { useEditorDocument } from '@/stores/editorDocument';
import { useRegions } from '@/stores/regions';
import { useTextStyle } from '@/stores/textStyle';
import type { TextLayer } from '@/types/document';
import type { EditorStrings } from '@/types/editor';
import type { RunStrings } from '@/types/runs';
import { computed } from 'vue';

const props = defineProps<{
    strings: EditorStrings['layers'];
    runStrings: RunStrings;
}>();

const style = useTextStyle();
const regions = useRegions();
const editor = useEditorDocument();

const layers = computed(() => editor.document?.textLayers ?? []);
const count = computed(() => regions.selected.length);

function round(value: number, digits = 0): string {
    return value.toLocaleString('id-ID', { maximumFractionDigits: digits, minimumFractionDigits: 0 });
}

function rows(layer: TextLayer): { key: string; label: string; value: string; swatches?: string[] }[] {
    const s = props.strings;
    const out = [
        { key: 'fill', label: s.fill, value: layer.fill, swatches: [layer.fill] },
        {
            key: 'stroke',
            label: s.stroke,
            value: layer.stroke
                ? fill(s.stroke_value, { color: layer.stroke.color, width: round(layer.stroke.width, 1) })
                : s.none,
            swatches: layer.stroke ? [layer.stroke.color] : [],
        },
        {
            key: 'shadow',
            label: s.shadow,
            value: layer.shadow
                ? fill(s.shadow_value, {
                      color: layer.shadow.color,
                      dx: round(layer.shadow.dx, 1),
                      dy: round(layer.shadow.dy, 1),
                      blur: round(layer.shadow.blur, 1),
                  })
                : s.none,
            swatches: layer.shadow ? [layer.shadow.color] : [],
        },
        { key: 'size', label: s.size, value: fill(s.size_value, { size: round(layer.fit.size) }) },
        {
            key: 'rotation',
            label: s.rotation,
            value: fill(s.rotation_value, { deg: round(layerFrame(layer.quad).rotation, 1) }),
        },
        { key: 'align', label: s.align, value: s.aligns[layer.align] },
        { key: 'case', label: s.case, value: layer.uppercase ? s.uppercase : s.normal },
        { key: 'line_height', label: s.line_height, value: round(layer.lineHeight, 2) },
        { key: 'tracking', label: s.tracking, value: fill(s.em_value, { value: round(layer.tracking, 2) }) },
    ];
    return out;
}

const noticeText = computed(() => {
    const n = style.notice;
    if (!n) return '';
    const done = fill(props.strings.done, { created: n.created, updated: n.updated });
    return n.lowConfidence > 0 ? `${done} ${fill(props.strings.low_confidence, { count: n.lowConfidence })}` : done;
});
</script>

<template>
    <section
        aria-labelledby="panel-layers"
        class="mt-5 space-y-3 border-t border-stone-200 pt-4"
        data-testid="layers-panel"
    >
        <h2 id="panel-layers" class="font-semibold text-stone-900">{{ strings.heading }}</h2>
        <p class="text-sm text-stone-700">{{ strings.intro }}</p>

        <p v-if="count === 0" class="text-sm text-stone-700" data-testid="layers-pick">{{ strings.pick_first }}</p>
        <button
            type="button"
            class="w-full rounded-md bg-orange-700 px-4 py-2 font-medium text-white hover:bg-orange-800 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-orange-700 disabled:cursor-not-allowed disabled:bg-stone-400"
            :disabled="style.reading || count === 0"
            data-testid="layers-overwrite"
            @click="style.overwrite(regions.selected)"
        >
            {{ fill(strings.overwrite, { count }) }}
        </button>

        <RunProgress v-if="style.run && style.reading" :run="style.run" :strings="runStrings" />
        <p role="status" class="min-h-5 text-sm text-stone-800" data-testid="layers-status">
            <span v-if="style.reading">{{ strings.reading }}</span>
            <span v-else>{{ noticeText }}</span>
        </p>
        <p v-if="style.error" role="alert" class="text-sm font-medium text-red-800" data-testid="layers-error">
            {{ style.error }}
        </p>

        <h3 class="text-sm font-semibold text-stone-900">{{ fill(strings.list, { count: layers.length }) }}</h3>
        <p v-if="layers.length === 0" class="text-sm text-stone-700" data-testid="layers-empty">{{ strings.empty }}</p>
        <ul v-else class="space-y-3" data-testid="layers-list">
            <li
                v-for="layer in layers"
                :key="layer.id"
                class="rounded-md border border-stone-300 bg-white p-3"
                :data-testid="`layer-${layer.id}`"
            >
                <p class="truncate font-medium whitespace-pre-line text-stone-900" :title="layer.text">
                    {{ layer.text.trim() || strings.untitled }}
                </p>
                <dl class="mt-2 grid grid-cols-[auto_minmax(0,1fr)] gap-x-3 gap-y-1 text-sm">
                    <template v-for="row in rows(layer)" :key="row.key">
                        <dt class="text-stone-600">{{ row.label }}</dt>
                        <dd class="flex min-w-0 items-center gap-1.5 text-stone-900" :data-testid="`layer-${row.key}`">
                            <span
                                v-for="color in row.swatches ?? []"
                                :key="color"
                                class="size-4 shrink-0 rounded-sm border border-stone-400"
                                :style="{ backgroundColor: color }"
                                aria-hidden="true"
                            />
                            <span class="min-w-0 break-words">{{ row.value }}</span>
                        </dd>
                    </template>
                </dl>
            </li>
        </ul>
        <p v-if="layers.length > 0" class="text-xs text-stone-600">{{ strings.edit_soon }}</p>
    </section>
</template>
