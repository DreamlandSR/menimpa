<script setup lang="ts">
/**
 * Panel "Timpa teks" (T-20): baca gaya teks asli area terpilih menjadi lapisan teks (run `style`), dan daftar
 * lapisan beserta gaya terbacanya (isi, outline, bayangan, ukuran, rotasi, perataan, kapitalisasi). Hasilnya
 * revisi biasa: bisa diurungkan. Penyuntingan atribut lewat input angka & pemilih warna menyusul (T-22).
 */
import FontPicker from '@/components/FontPicker.vue';
import FontPreview from '@/components/FontPreview.vue';
import RunProgress from '@/components/RunProgress.vue';
import { fitText, type FitTextResult } from '@/lib/fit-text';
import { fill } from '@/lib/format';
import { frameToQuad, layerFrame, type LayerFrame } from '@/lib/textLayer';
import { useEditorDocument } from '@/stores/editorDocument';
import { useRegions } from '@/stores/regions';
import { useTextStyle } from '@/stores/textStyle';
import { ALIGNS, type Quad, type TextAlign, type TextLayer } from '@/types/document';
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

function fitInfo(layer: TextLayer): FitTextResult {
    const frame = layerFrame(layer.quad);
    const info = fontsById.value.get(layer.font.id);
    return fitText({
        text: layer.text,
        width: frame.width,
        height: frame.height,
        mode: layer.fit.mode,
        size: layer.fit.size,
        minSize: layer.fit.minSize,
        lineHeight: layer.lineHeight,
        tracking: layer.tracking,
        uppercase: layer.uppercase,
        latinExt: info?.latin_ext ?? true,
    });
}

function num(event: Event, fallback: number): number {
    const v = Number((event.target as HTMLInputElement).value);
    return Number.isFinite(v) ? v : fallback;
}

function validHex(value: string): string | null {
    const m = /^#([0-9a-f]{6})$/i.exec(value.trim());
    return m ? `#${m[1]!.toLowerCase()}` : null;
}

function setFrameField(layer: TextLayer, key: keyof LayerFrame, value: number): void {
    const frame = layerFrame(layer.quad);
    frame[key] = value;
    void style.updateLayer(layer.id, 'text.transform', (l) => {
        l.quad = frameToQuad(frame);
    });
}

function setCornerCoord(layer: TextLayer, index: number, axis: 0 | 1, value: number): void {
    void style.updateLayer(layer.id, 'text.transform', (l) => {
        const next = l.quad.map((pt) => [...pt]) as Quad;
        next[index]![axis] = Math.round(Math.max(0, Math.min(16384, value)) * 10) / 10;
        l.quad = next;
    });
}

function setAlign(layer: TextLayer, align: TextAlign): void {
    void style.updateLayer(layer.id, 'text.edit', (l) => {
        l.align = align;
    });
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
                class="rounded-md border bg-white p-3"
                :class="
                    style.activeLayerId === layer.id ? 'border-orange-700 ring-1 ring-orange-700' : 'border-stone-300'
                "
                :data-testid="`layer-${layer.id}`"
            >
                <div class="flex items-start justify-between gap-2">
                    <p class="min-w-0 truncate font-medium whitespace-pre-line text-stone-900" :title="layer.text">
                        {{ layer.text.trim() || strings.untitled }}
                    </p>
                    <button
                        type="button"
                        class="min-h-8 shrink-0 rounded border border-stone-300 px-2 py-1 text-xs font-medium text-stone-800 hover:bg-stone-100 focus-visible:outline-2 focus-visible:outline-offset-1 focus-visible:outline-orange-700"
                        :aria-expanded="style.activeLayerId === layer.id"
                        :data-testid="`layer-edit-toggle-${layer.id}`"
                        @click="style.selectLayer(style.activeLayerId === layer.id ? null : layer.id)"
                    >
                        {{ strings.edit_layer }}
                    </button>
                </div>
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

                <div
                    v-if="style.activeLayerId === layer.id"
                    class="mt-3 space-y-3 border-t border-stone-200 pt-3 text-xs"
                    :data-testid="`layer-editor-${layer.id}`"
                >
                    <p
                        v-if="fitInfo(layer).overflow"
                        role="status"
                        class="rounded border border-amber-300 bg-amber-50 px-2 py-1.5 font-medium text-amber-950"
                        data-testid="layer-fit-overflow"
                    >
                        {{ fill(strings.fit_overflow, { min: layer.fit.minSize }) }}
                    </p>
                    <p
                        v-if="fitInfo(layer).missingGlyphs.length > 0"
                        role="status"
                        class="rounded border border-amber-300 bg-amber-50 px-2 py-1.5 font-medium text-amber-950"
                        data-testid="layer-missing-glyphs"
                    >
                        {{ fill(strings.missing_glyphs, { chars: fitInfo(layer).missingGlyphs.join(' ') }) }}
                    </p>
                    <p
                        v-if="style.eyedropper?.layerId === layer.id"
                        role="status"
                        class="rounded border border-orange-300 bg-orange-50 px-2 py-1.5 font-medium text-orange-950"
                        data-testid="layer-eyedropper-hint"
                    >
                        {{ strings.eyedropper_active }}
                    </p>

                    <div>
                        <label :for="`layer-text-${layer.id}`" class="mb-1 block font-medium text-stone-800">
                            {{ strings.text_label }}
                        </label>
                        <textarea
                            :id="`layer-text-${layer.id}`"
                            rows="2"
                            maxlength="500"
                            :placeholder="strings.text_placeholder"
                            :value="layer.text"
                            class="w-full rounded border border-stone-400 bg-white px-2 py-1.5 text-sm text-stone-900 focus-visible:outline-2 focus-visible:outline-orange-700"
                            data-testid="layer-input-text"
                            @input="
                                (e) =>
                                    style.updateLayer(layer.id, 'text.edit', (l) => {
                                        l.text = (e.target as HTMLTextAreaElement).value.slice(0, 500);
                                    })
                            "
                        />
                    </div>

                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <label class="inline-flex min-h-8 cursor-pointer items-center gap-1.5 text-stone-800">
                            <input
                                type="checkbox"
                                :checked="layer.uppercase"
                                data-testid="layer-input-uppercase"
                                @change="
                                    (e) =>
                                        style.updateLayer(layer.id, 'text.edit', (l) => {
                                            l.uppercase = (e.target as HTMLInputElement).checked;
                                        })
                                "
                            />
                            {{ strings.uppercase }}
                        </label>
                        <div class="flex gap-1" role="group" :aria-label="strings.align">
                            <button
                                v-for="a in ALIGNS"
                                :key="a"
                                type="button"
                                class="min-h-8 rounded border px-2 py-1 capitalize"
                                :class="
                                    layer.align === a
                                        ? 'border-orange-700 bg-orange-50 font-semibold text-orange-900'
                                        : 'border-stone-300 bg-white text-stone-800'
                                "
                                :aria-pressed="layer.align === a"
                                :data-testid="`layer-input-align-${a}`"
                                @click="setAlign(layer, a)"
                            >
                                {{ strings.aligns[a] }}
                            </button>
                        </div>
                    </div>

                    <div class="flex items-center gap-2">
                        <label :for="`layer-fill-${layer.id}`" class="w-16 shrink-0 font-medium text-stone-800">
                            {{ strings.fill }}
                        </label>
                        <input
                            :id="`layer-fill-${layer.id}`"
                            type="color"
                            :value="layer.fill.slice(0, 7)"
                            class="h-8 w-10 cursor-pointer rounded border border-stone-400"
                            data-testid="layer-input-fill-color"
                            @input="
                                (e) =>
                                    style.updateLayer(layer.id, 'text.edit', (l) => {
                                        l.fill = (e.target as HTMLInputElement).value;
                                    })
                            "
                        />
                        <input
                            type="text"
                            :value="layer.fill"
                            :aria-label="strings.fill"
                            class="min-w-0 flex-1 rounded border border-stone-400 px-2 py-1 font-mono text-stone-900"
                            @change="
                                (e) => {
                                    const hex = validHex((e.target as HTMLInputElement).value);
                                    if (hex)
                                        void style.updateLayer(layer.id, 'text.edit', (l) => {
                                            l.fill = hex;
                                        });
                                }
                            "
                        />
                        <button
                            type="button"
                            class="min-h-8 rounded border px-2 py-1"
                            :class="
                                style.eyedropper?.layerId === layer.id && style.eyedropper?.field === 'fill'
                                    ? 'border-orange-700 bg-orange-100 font-semibold text-orange-950'
                                    : 'border-stone-300 bg-stone-50 text-stone-800'
                            "
                            :aria-label="strings.eyedropper"
                            data-testid="layer-eyedropper-fill"
                            @click="style.toggleEyedropper(layer.id, 'fill')"
                        >
                            Pipet
                        </button>
                    </div>

                    <div class="space-y-1.5 rounded border border-stone-200 bg-stone-50 p-2">
                        <label class="inline-flex cursor-pointer items-center gap-1.5 font-medium text-stone-800">
                            <input
                                type="checkbox"
                                :checked="layer.stroke !== null"
                                data-testid="layer-input-stroke-enable"
                                @change="
                                    (e) =>
                                        style.updateLayer(layer.id, 'text.edit', (l) => {
                                            l.stroke = (e.target as HTMLInputElement).checked
                                                ? (l.stroke ?? { color: '#000000', width: 3 })
                                                : null;
                                        })
                                "
                            />
                            {{ strings.stroke_enable }}
                        </label>
                        <div v-if="layer.stroke" class="flex flex-wrap items-center gap-2">
                            <input
                                type="color"
                                :aria-label="strings.stroke"
                                :value="layer.stroke.color.slice(0, 7)"
                                class="h-8 w-10 cursor-pointer rounded border border-stone-400"
                                @input="
                                    (e) =>
                                        style.updateLayer(layer.id, 'text.edit', (l) => {
                                            if (l.stroke) l.stroke.color = (e.target as HTMLInputElement).value;
                                        })
                                "
                            />
                            <button
                                type="button"
                                class="min-h-8 rounded border border-stone-300 bg-white px-2 py-1"
                                :aria-label="strings.eyedropper"
                                data-testid="layer-eyedropper-stroke"
                                @click="style.toggleEyedropper(layer.id, 'stroke')"
                            >
                                Pipet
                            </button>
                            <label class="flex items-center gap-1 text-stone-700">
                                {{ strings.stroke_width }}
                                <input
                                    type="number"
                                    min="0"
                                    max="50"
                                    step="0.5"
                                    :value="layer.stroke.width"
                                    class="w-16 rounded border border-stone-400 bg-white px-1.5 py-1 text-stone-900"
                                    data-testid="layer-input-stroke-width"
                                    @change="
                                        (e) =>
                                            style.updateLayer(layer.id, 'text.edit', (l) => {
                                                if (l.stroke)
                                                    l.stroke.width = Math.max(0, Math.min(50, num(e, l.stroke.width)));
                                            })
                                    "
                                />
                            </label>
                        </div>
                    </div>

                    <div class="space-y-1.5 rounded border border-stone-200 bg-stone-50 p-2">
                        <label class="inline-flex cursor-pointer items-center gap-1.5 font-medium text-stone-800">
                            <input
                                type="checkbox"
                                :checked="layer.shadow !== null"
                                data-testid="layer-input-shadow-enable"
                                @change="
                                    (e) =>
                                        style.updateLayer(layer.id, 'text.edit', (l) => {
                                            l.shadow = (e.target as HTMLInputElement).checked
                                                ? (l.shadow ?? { color: '#000000', dx: 2, dy: 2, blur: 2 })
                                                : null;
                                        })
                                "
                            />
                            {{ strings.shadow_enable }}
                        </label>
                        <div v-if="layer.shadow" class="grid grid-cols-2 gap-1.5">
                            <div class="col-span-2 flex items-center gap-2">
                                <input
                                    type="color"
                                    :aria-label="strings.shadow"
                                    :value="layer.shadow.color.slice(0, 7)"
                                    class="h-8 w-10 cursor-pointer rounded border border-stone-400"
                                    @input="
                                        (e) =>
                                            style.updateLayer(layer.id, 'text.edit', (l) => {
                                                if (l.shadow) l.shadow.color = (e.target as HTMLInputElement).value;
                                            })
                                    "
                                />
                                <button
                                    type="button"
                                    class="min-h-8 rounded border border-stone-300 bg-white px-2 py-1"
                                    :aria-label="strings.eyedropper"
                                    data-testid="layer-eyedropper-shadow"
                                    @click="style.toggleEyedropper(layer.id, 'shadow')"
                                >
                                    Pipet
                                </button>
                            </div>
                            <label class="flex flex-col gap-0.5 text-stone-700">
                                {{ strings.shadow_dx }}
                                <input
                                    type="number"
                                    min="-200"
                                    max="200"
                                    step="0.5"
                                    :value="layer.shadow.dx"
                                    class="rounded border border-stone-400 bg-white px-1.5 py-1 text-stone-900"
                                    @change="
                                        (e) =>
                                            style.updateLayer(layer.id, 'text.edit', (l) => {
                                                if (l.shadow)
                                                    l.shadow.dx = Math.max(-200, Math.min(200, num(e, l.shadow.dx)));
                                            })
                                    "
                                />
                            </label>
                            <label class="flex flex-col gap-0.5 text-stone-700">
                                {{ strings.shadow_dy }}
                                <input
                                    type="number"
                                    min="-200"
                                    max="200"
                                    step="0.5"
                                    :value="layer.shadow.dy"
                                    class="rounded border border-stone-400 bg-white px-1.5 py-1 text-stone-900"
                                    @change="
                                        (e) =>
                                            style.updateLayer(layer.id, 'text.edit', (l) => {
                                                if (l.shadow)
                                                    l.shadow.dy = Math.max(-200, Math.min(200, num(e, l.shadow.dy)));
                                            })
                                    "
                                />
                            </label>
                            <label class="col-span-2 flex items-center justify-between gap-2 text-stone-700">
                                {{ strings.shadow_blur }}
                                <input
                                    type="number"
                                    min="0"
                                    max="100"
                                    step="0.5"
                                    :value="layer.shadow.blur"
                                    class="w-20 rounded border border-stone-400 bg-white px-1.5 py-1 text-stone-900"
                                    @change="
                                        (e) =>
                                            style.updateLayer(layer.id, 'text.edit', (l) => {
                                                if (l.shadow)
                                                    l.shadow.blur = Math.max(0, Math.min(100, num(e, l.shadow.blur)));
                                            })
                                    "
                                />
                            </label>
                        </div>
                    </div>

                    <div class="grid grid-cols-2 gap-2">
                        <label
                            class="col-span-2 inline-flex cursor-pointer items-center gap-1.5 font-medium text-stone-800"
                        >
                            <input
                                type="checkbox"
                                :checked="layer.fit.mode === 'auto'"
                                data-testid="layer-input-fit-auto"
                                @change="
                                    (e) =>
                                        style.updateLayer(layer.id, 'text.edit', (l) => {
                                            l.fit.mode = (e.target as HTMLInputElement).checked ? 'auto' : 'fixed';
                                        })
                                "
                            />
                            {{ strings.fit_auto }}
                        </label>
                        <label v-if="layer.fit.mode === 'auto'" class="flex flex-col gap-0.5 text-stone-700">
                            {{ strings.fit_min }}
                            <input
                                type="number"
                                min="4"
                                max="200"
                                step="1"
                                :value="layer.fit.minSize"
                                class="rounded border border-stone-400 bg-white px-1.5 py-1 text-stone-900"
                                data-testid="layer-input-fit-min"
                                @change="
                                    (e) =>
                                        style.updateLayer(layer.id, 'text.edit', (l) => {
                                            l.fit.minSize = Math.round(
                                                Math.max(4, Math.min(200, num(e, l.fit.minSize))),
                                            );
                                        })
                                "
                            />
                        </label>
                        <label v-else class="flex flex-col gap-0.5 text-stone-700">
                            {{ strings.fit_size }}
                            <input
                                type="number"
                                min="4"
                                max="2000"
                                step="1"
                                :value="layer.fit.size"
                                class="rounded border border-stone-400 bg-white px-1.5 py-1 text-stone-900"
                                data-testid="layer-input-fit-size"
                                @change="
                                    (e) =>
                                        style.updateLayer(layer.id, 'text.edit', (l) => {
                                            l.fit.size = Math.max(4, Math.min(2000, num(e, l.fit.size)));
                                        })
                                "
                            />
                        </label>
                        <label class="flex flex-col gap-0.5 text-stone-700">
                            {{ strings.line_height }}
                            <input
                                type="number"
                                min="0.5"
                                max="3"
                                step="0.05"
                                :value="layer.lineHeight"
                                class="rounded border border-stone-400 bg-white px-1.5 py-1 text-stone-900"
                                @change="
                                    (e) =>
                                        style.updateLayer(layer.id, 'text.edit', (l) => {
                                            l.lineHeight = Math.max(0.5, Math.min(3, num(e, l.lineHeight)));
                                        })
                                "
                            />
                        </label>
                        <label class="flex flex-col gap-0.5 text-stone-700">
                            {{ strings.tracking }}
                            <input
                                type="number"
                                min="-1"
                                max="2"
                                step="0.05"
                                :value="layer.tracking"
                                class="rounded border border-stone-400 bg-white px-1.5 py-1 text-stone-900"
                                @change="
                                    (e) =>
                                        style.updateLayer(layer.id, 'text.edit', (l) => {
                                            l.tracking = Math.max(-1, Math.min(2, num(e, l.tracking)));
                                        })
                                "
                            />
                        </label>
                    </div>

                    <div class="grid grid-cols-2 gap-2">
                        <label class="flex flex-col gap-0.5 text-stone-700">
                            {{ strings.box_x }}
                            <input
                                type="number"
                                step="1"
                                :value="Math.round(layerFrame(layer.quad).x)"
                                class="rounded border border-stone-400 bg-white px-1.5 py-1 text-stone-900"
                                data-testid="layer-input-x"
                                @change="(e) => setFrameField(layer, 'x', num(e, layerFrame(layer.quad).x))"
                            />
                        </label>
                        <label class="flex flex-col gap-0.5 text-stone-700">
                            {{ strings.box_y }}
                            <input
                                type="number"
                                step="1"
                                :value="Math.round(layerFrame(layer.quad).y)"
                                class="rounded border border-stone-400 bg-white px-1.5 py-1 text-stone-900"
                                data-testid="layer-input-y"
                                @change="(e) => setFrameField(layer, 'y', num(e, layerFrame(layer.quad).y))"
                            />
                        </label>
                        <label class="flex flex-col gap-0.5 text-stone-700">
                            {{ strings.box_width }}
                            <input
                                type="number"
                                min="12"
                                step="1"
                                :value="Math.round(layerFrame(layer.quad).width)"
                                class="rounded border border-stone-400 bg-white px-1.5 py-1 text-stone-900"
                                data-testid="layer-input-width"
                                @change="(e) => setFrameField(layer, 'width', Math.max(12, num(e, 100)))"
                            />
                        </label>
                        <label class="flex flex-col gap-0.5 text-stone-700">
                            {{ strings.box_height }}
                            <input
                                type="number"
                                min="12"
                                step="1"
                                :value="Math.round(layerFrame(layer.quad).height)"
                                class="rounded border border-stone-400 bg-white px-1.5 py-1 text-stone-900"
                                data-testid="layer-input-height"
                                @change="(e) => setFrameField(layer, 'height', Math.max(12, num(e, 40)))"
                            />
                        </label>
                        <label class="col-span-2 flex items-center justify-between gap-2 text-stone-700">
                            {{ strings.rotation }}
                            <input
                                type="number"
                                min="-180"
                                max="180"
                                step="0.5"
                                :value="Math.round(layerFrame(layer.quad).rotation * 10) / 10"
                                class="w-24 rounded border border-stone-400 bg-white px-1.5 py-1 text-stone-900"
                                data-testid="layer-input-rotation"
                                @change="(e) => setFrameField(layer, 'rotation', num(e, 0))"
                            />
                        </label>
                    </div>

                    <details class="rounded border border-stone-200 bg-stone-50 p-2">
                        <summary class="cursor-pointer font-medium text-stone-800">{{ strings.quad_corners }}</summary>
                        <div class="mt-2 grid grid-cols-2 gap-1.5">
                            <template v-for="(pt, ci) in layer.quad" :key="ci">
                                <label class="flex items-center gap-1 text-stone-700">
                                    X{{ ci + 1 }}
                                    <input
                                        type="number"
                                        step="1"
                                        :value="Math.round(pt[0])"
                                        class="min-w-0 flex-1 rounded border border-stone-400 bg-white px-1.5 py-0.5 text-stone-900"
                                        @change="(e) => setCornerCoord(layer, ci, 0, num(e, pt[0]))"
                                    />
                                </label>
                                <label class="flex items-center gap-1 text-stone-700">
                                    Y{{ ci + 1 }}
                                    <input
                                        type="number"
                                        step="1"
                                        :value="Math.round(pt[1])"
                                        class="min-w-0 flex-1 rounded border border-stone-400 bg-white px-1.5 py-0.5 text-stone-900"
                                        @change="(e) => setCornerCoord(layer, ci, 1, num(e, pt[1]))"
                                    />
                                </label>
                            </template>
                        </div>
                    </details>

                    <div class="space-y-1.5 rounded border border-stone-200 bg-stone-50 p-2">
                        <label class="inline-flex cursor-pointer items-center gap-1.5 font-medium text-stone-800">
                            <input
                                type="checkbox"
                                :checked="layer.texture.enabled"
                                data-testid="layer-input-texture-enable"
                                @change="
                                    (e) =>
                                        style.updateLayer(layer.id, 'text.edit', (l) => {
                                            l.texture.enabled = (e.target as HTMLInputElement).checked;
                                        })
                                "
                            />
                            {{ strings.texture_enable }}
                        </label>
                        <div v-if="layer.texture.enabled" class="space-y-1.5">
                            <label class="flex items-center justify-between gap-2 text-stone-700">
                                <span>{{ strings.texture_strength }}</span>
                                <input
                                    type="number"
                                    min="0"
                                    max="100"
                                    step="5"
                                    :value="Math.round(layer.texture.strength * 100)"
                                    class="w-16 rounded border border-stone-400 bg-white px-1.5 py-0.5 text-stone-900"
                                    data-testid="layer-input-texture-strength"
                                    @change="
                                        (e) =>
                                            style.updateLayer(layer.id, 'text.edit', (l) => {
                                                l.texture.strength = Math.max(0, Math.min(100, num(e, 80))) / 100;
                                            })
                                    "
                                />
                            </label>
                            <input
                                type="range"
                                min="0"
                                max="100"
                                step="5"
                                :aria-label="strings.texture_strength"
                                :value="Math.round(layer.texture.strength * 100)"
                                class="w-full accent-orange-700"
                                @change="
                                    (e) =>
                                        style.updateLayer(layer.id, 'text.edit', (l) => {
                                            l.texture.strength = Math.max(0, Math.min(100, num(e, 80))) / 100;
                                        })
                                "
                            />
                            <button
                                type="button"
                                class="min-h-8 w-full rounded border border-stone-300 bg-white px-2 py-1 text-stone-800 hover:bg-stone-100"
                                :aria-pressed="!!style.bypassTexture[layer.id]"
                                data-testid="layer-texture-compare"
                                @click="style.toggleBypassTexture(layer.id)"
                            >
                                {{ style.bypassTexture[layer.id] ? strings.texture_after : strings.texture_before }}
                            </button>
                        </div>
                    </div>

                    <button
                        type="button"
                        class="min-h-9 w-full rounded border border-red-300 bg-red-50 px-3 py-1 font-medium text-red-900 hover:bg-red-100"
                        data-testid="layer-delete"
                        @click="style.deleteLayer(layer.id)"
                    >
                        {{ strings.delete_layer }}
                    </button>
                </div>
            </li>
        </ul>
        <p v-if="layers.length > 0" class="text-xs text-stone-600">{{ strings.edit_soon }}</p>
    </section>
</template>
