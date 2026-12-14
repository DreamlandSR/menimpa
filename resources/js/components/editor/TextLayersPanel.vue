<script setup lang="ts">
/**
 * Panel "Timpa teks" (T-20): baca gaya teks asli area terpilih menjadi lapisan teks (run `style`), dan daftar
 * lapisan beserta gaya terbacanya (isi, outline, bayangan, ukuran, rotasi, perataan, kapitalisasi). Hasilnya
 * revisi biasa: bisa diurungkan. Penyuntingan atribut lewat input angka & pemilih warna menyusul (T-22).
 */
import FontPicker from '@/components/FontPicker.vue';
import FontPreview from '@/components/FontPreview.vue';
import RunProgress from '@/components/RunProgress.vue';
import { fill } from '@/lib/format';
import { layerFrame } from '@/lib/textLayer';
import { useEditorDocument } from '@/stores/editorDocument';
import { useRegions } from '@/stores/regions';
import { useTextStyle } from '@/stores/textStyle';
import type { TextLayer } from '@/types/document';
import type { EditorStrings } from '@/types/editor';
import type { FontCategory, FontInfo, FontsStrings } from '@/types/fonts';
import type { RunStrings } from '@/types/runs';
import { computed, ref } from 'vue';

const props = withDefaults(
    defineProps<{
        strings: EditorStrings['layers'];
        runStrings: RunStrings;
        fonts?: FontInfo[];
        fontStrings?: FontsStrings | null;
    }>(),
    { fonts: () => [], fontStrings: null },
);

const style = useTextStyle();
const regions = useRegions();
const editor = useEditorDocument();

const layers = computed(() => editor.document?.textLayers ?? []);
const count = computed(() => regions.selected.length);
const fontsById = computed(() => new Map(props.fonts.map((f) => [f.id, f])));
const pickerLayerId = ref<string | null>(null);
const pickerQuery = ref('');
const pickerCategory = ref<FontCategory | null>(null);

function fontLabel(id: string): string {
    const f = fontsById.value.get(id);
    if (!f) return id;
    return f.style === 'Regular' ? f.family : `${f.family} (${f.style})`;
}

function candidateFonts(layer: TextLayer): FontInfo[] {
    const list: FontInfo[] = [];
    for (const id of layer.font.candidates) {
        const info = fontsById.value.get(id);
        if (info) list.push(info);
    }
    return list;
}

function previewText(layer: TextLayer): string {
    const raw = layer.text.trim() || props.strings.untitled;
    return layer.uppercase ? raw.toUpperCase() : raw;
}

function isLightHex(hex: string): boolean {
    const m = /^#([0-9a-f]{6})/i.exec(hex);
    if (!m?.[1]) return false;
    const raw = m[1];
    const r = Number.parseInt(raw.slice(0, 2), 16);
    const g = Number.parseInt(raw.slice(2, 4), 16);
    const b = Number.parseInt(raw.slice(4, 6), 16);
    return (0.299 * r + 0.587 * g + 0.114 * b) / 255 > 0.6;
}

function previewBoxClass(layer: TextLayer): string {
    return isLightHex(layer.fill) ? 'bg-stone-800' : 'bg-stone-100';
}

function previewTextStyle(layer: TextLayer): Record<string, string> {
    const out: Record<string, string> = { color: layer.fill };
    if (layer.stroke) {
        const c = layer.stroke.color;
        out.WebkitTextStroke = `${Math.min(2, Math.max(0.5, layer.stroke.width * 0.25))}px ${c}`;
        out.textShadow = `-1px -1px 0 ${c}, 1px -1px 0 ${c}, -1px 1px 0 ${c}, 1px 1px 0 ${c}`;
    }
    return out;
}

function togglePicker(layerId: string): void {
    if (pickerLayerId.value === layerId) {
        pickerLayerId.value = null;
        return;
    }
    pickerQuery.value = '';
    pickerCategory.value = null;
    pickerLayerId.value = layerId;
}

function round(value: number, digits = 0): string {
    return value.toLocaleString('id-ID', { maximumFractionDigits: digits, minimumFractionDigits: 0 });
}

function rows(layer: TextLayer): { key: string; label: string; value: string; swatches?: string[] }[] {
    const s = props.strings;
    const out = [
        { key: 'font', label: s.font, value: fontLabel(layer.font.id) },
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

                <div
                    v-if="candidateFonts(layer).length > 0 || style.fontLowConfidence[layer.id]"
                    class="mt-3 space-y-2 border-t border-stone-200 pt-2"
                >
                    <p
                        v-if="style.fontLowConfidence[layer.id]"
                        role="status"
                        class="rounded border border-amber-300 bg-amber-50 px-2 py-1.5 text-xs font-medium text-amber-950"
                        data-testid="layer-font-low-confidence"
                    >
                        {{ strings.font_low_confidence }}
                    </p>
                    <p v-if="candidateFonts(layer).length > 0" class="text-xs font-semibold text-stone-700">
                        {{ strings.font_candidates }}
                    </p>
                    <ul v-if="candidateFonts(layer).length > 0" class="space-y-1.5" data-testid="layer-font-candidates">
                        <li v-for="cand in candidateFonts(layer)" :key="cand.id">
                            <button
                                type="button"
                                class="flex min-h-11 w-full flex-col gap-1 rounded border px-2.5 py-1.5 text-left transition-colors focus-visible:outline-2 focus-visible:outline-offset-1 focus-visible:outline-orange-700"
                                :class="
                                    layer.font.id === cand.id
                                        ? 'border-orange-700 bg-orange-50'
                                        : 'border-stone-300 bg-white hover:border-stone-400'
                                "
                                :aria-pressed="layer.font.id === cand.id"
                                :data-testid="`layer-font-candidate-${cand.id}`"
                                @click="style.chooseFont(layer.id, cand.id)"
                            >
                                <span class="flex w-full items-center justify-between gap-2 text-xs text-stone-700">
                                    <span class="truncate font-medium">{{ fontLabel(cand.id) }}</span>
                                    <span
                                        v-if="layer.font.id === cand.id"
                                        class="shrink-0 rounded bg-orange-700 px-1.5 py-0.5 text-[11px] font-semibold text-white"
                                    >
                                        {{ strings.font_active }}
                                    </span>
                                </span>
                                <span
                                    class="block w-full overflow-hidden rounded px-2 py-1 text-base leading-tight"
                                    :class="previewBoxClass(layer)"
                                    :style="previewTextStyle(layer)"
                                >
                                    <FontPreview :font="cand" :text="previewText(layer)" eager />
                                </span>
                            </button>
                        </li>
                    </ul>
                </div>

                <div v-if="fonts.length > 0 && fontStrings" class="mt-2">
                    <button
                        type="button"
                        class="min-h-11 w-full rounded border border-stone-400 bg-stone-50 px-3 py-1.5 text-xs font-medium text-stone-900 hover:bg-stone-100 focus-visible:outline-2 focus-visible:outline-offset-1 focus-visible:outline-orange-700"
                        :aria-expanded="pickerLayerId === layer.id"
                        data-testid="layer-font-pick-other"
                        @click="togglePicker(layer.id)"
                    >
                        {{ pickerLayerId === layer.id ? strings.font_close_picker : strings.font_pick_other }}
                    </button>
                    <div v-if="pickerLayerId === layer.id" class="mt-2 rounded border border-stone-300 bg-stone-50 p-2">
                        <FontPicker
                            v-model:query="pickerQuery"
                            v-model:category="pickerCategory"
                            :fonts="fonts"
                            :strings="fontStrings"
                            :preview-text="previewText(layer)"
                            :id-prefix="`layer-${layer.id}`"
                            :model-value="layer.font.id"
                            @update:model-value="(fid) => fid && style.chooseFont(layer.id, fid)"
                        />
                    </div>
                </div>
            </li>
        </ul>
        <p v-if="layers.length > 0" class="text-xs text-stone-600">{{ strings.edit_soon }}</p>
    </section>
</template>
