<script setup lang="ts">
/**
 * Panel "Label penanda" (T-26, US-17): atur posisi (pojok & angka), ukuran (min 1,5% & ≥ 10 px),
 * opasitas (min 30%), teks dari daftar tetap, serta dialog konfirmasi nonaktif per proyek.
 */
import ConfirmDialog from '@/components/ConfirmDialog.vue';
import { fill } from '@/lib/format';
import { useEditorDocument } from '@/stores/editorDocument';
import type { LabelAnchor, LabelTextKey } from '@/types/document';
import type { EditorStrings } from '@/types/editor';
import { computed, ref, useId } from 'vue';

const props = defineProps<{
    strings: EditorStrings['label_panel'];
    labelTexts: EditorStrings['label_texts'];
    image: { width: number; height: number };
}>();

const editor = useEditorDocument();
const label = computed(() => editor.document?.label ?? null);

const ids = {
    text: useId(),
    x: useId(),
    y: useId(),
    size: useId(),
    opacity: useId(),
    consent: useId(),
};

const corners: { key: LabelAnchor; x: number; y: number }[] = [
    { key: 'tl', x: 0.02, y: 0.02 },
    { key: 'tr', x: 0.98, y: 0.02 },
    { key: 'bl', x: 0.02, y: 0.98 },
    { key: 'br', x: 0.98, y: 0.98 },
];

const textKeys: LabelTextKey[] = ['editan_parodi', 'parodi', 'edited'];

const minSizeFraction = computed(() => Math.max(0.015, 10 / Math.max(1, props.image.height)));
const minSizePct = computed(() => Math.min(20, Math.ceil(minSizeFraction.value * 1000) / 10));
const sizePct = computed(() => (label.value ? Math.round(label.value.size * 1000) / 10 : 2));
const sizePx = computed(() => (label.value ? Math.round(label.value.size * props.image.height) : 10));
const opacityPct = computed(() => (label.value ? Math.round(label.value.opacity * 100) : 70));
const posXPct = computed(() => (label.value ? Math.round(label.value.x * 100) : 98));
const posYPct = computed(() => (label.value ? Math.round(label.value.y * 100) : 98));

function setCorner(corner: { key: LabelAnchor; x: number; y: number }): void {
    void editor.commit('label.move', (doc) => {
        doc.label.anchor = corner.key;
        doc.label.x = corner.x;
        doc.label.y = corner.y;
    });
}

function setCoord(axis: 'x' | 'y', pct: number): void {
    if (!Number.isFinite(pct)) return;
    const clamped = Math.round(Math.max(0, Math.min(100, pct)) * 100) / 10000;
    void editor.commit('label.move', (doc) => {
        doc.label[axis] = clamped;
    });
}

function setSize(pct: number): void {
    if (!Number.isFinite(pct)) return;
    const clampedPct = Math.max(minSizePct.value, Math.min(20, pct));
    const fraction = Math.min(0.2, Math.ceil(Math.max(minSizeFraction.value, clampedPct / 100) * 10000) / 10000);
    void editor.commit('label.style', (doc) => {
        doc.label.size = fraction;
    });
}

function setOpacity(pct: number): void {
    if (!Number.isFinite(pct)) return;
    const fraction = Math.round(Math.max(30, Math.min(100, pct))) / 100;
    void editor.commit('label.style', (doc) => {
        doc.label.opacity = fraction;
    });
}

function setTextKey(key: LabelTextKey): void {
    void editor.commit('label.style', (doc) => {
        doc.label.textKey = key;
    });
}

function enableLabel(): void {
    void editor.commit('label.enable', (doc) => {
        doc.label.enabled = true;
    });
}

// ---- dialog konfirmasi nonaktif ----
const dialogOpen = ref(false);
const consent = ref(false);
const dialogError = ref<string | null>(null);
const busy = ref(false);
const consentBox = ref<HTMLInputElement | null>(null);

function openDisableDialog(): void {
    consent.value = false;
    dialogError.value = null;
    dialogOpen.value = true;
}

async function confirmDisable(): Promise<void> {
    if (!consent.value) {
        dialogError.value = props.strings.dialog_consent_required;
        consentBox.value?.focus();
        return;
    }
    busy.value = true;
    dialogError.value = null;
    const ok = await editor.disableLabel(props.strings.dialog_consent);
    busy.value = false;
    if (ok) {
        dialogOpen.value = false;
    } else {
        dialogError.value = editor.error ?? props.strings.dialog_consent_required;
    }
}
</script>

<template>
    <section
        v-if="label"
        aria-labelledby="panel-label"
        class="mt-5 space-y-3 border-t border-stone-200 pt-4"
        data-testid="label-panel"
    >
        <h2 id="panel-label" class="font-semibold text-stone-900">{{ strings.heading }}</h2>

        <template v-if="label.enabled">
            <p class="text-xs text-stone-600">{{ strings.hint }}</p>

            <div>
                <label :for="ids.text" class="block text-sm font-medium text-stone-800">{{ strings.text }}</label>
                <select
                    :id="ids.text"
                    :value="label.textKey"
                    class="mt-1 h-10 w-full rounded-md border border-stone-300 bg-white px-2 text-sm text-stone-900 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-orange-700"
                    data-testid="label-text-key"
                    @change="setTextKey(($event.target as HTMLSelectElement).value as LabelTextKey)"
                >
                    <option v-for="k in textKeys" :key="k" :value="k">{{ labelTexts[k] }}</option>
                </select>
            </div>

            <div>
                <span class="block text-sm font-medium text-stone-800">{{ strings.corner }}</span>
                <div class="mt-1 grid grid-cols-2 gap-1.5">
                    <button
                        v-for="c in corners"
                        :key="c.key"
                        type="button"
                        class="min-h-9 rounded-md border px-2 py-1 text-xs font-medium focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-orange-700"
                        :class="
                            label.anchor === c.key
                                ? 'border-orange-700 bg-orange-50 text-orange-900'
                                : 'border-stone-300 bg-white text-stone-800 hover:bg-stone-100'
                        "
                        :aria-pressed="label.anchor === c.key"
                        :data-testid="`label-corner-${c.key}`"
                        @click="setCorner(c)"
                    >
                        {{ strings.corners[c.key] }}
                    </button>
                </div>
            </div>

            <div class="grid grid-cols-2 gap-2">
                <div>
                    <label :for="ids.x" class="block text-xs font-medium text-stone-700">{{ strings.pos_x }}</label>
                    <input
                        :id="ids.x"
                        type="number"
                        min="0"
                        max="100"
                        step="1"
                        :value="posXPct"
                        class="mt-1 h-9 w-full rounded-md border border-stone-300 px-2 text-right text-sm tabular-nums"
                        data-testid="label-x"
                        @change="setCoord('x', Number(($event.target as HTMLInputElement).value))"
                    />
                </div>
                <div>
                    <label :for="ids.y" class="block text-xs font-medium text-stone-700">{{ strings.pos_y }}</label>
                    <input
                        :id="ids.y"
                        type="number"
                        min="0"
                        max="100"
                        step="1"
                        :value="posYPct"
                        class="mt-1 h-9 w-full rounded-md border border-stone-300 px-2 text-right text-sm tabular-nums"
                        data-testid="label-y"
                        @change="setCoord('y', Number(($event.target as HTMLInputElement).value))"
                    />
                </div>
            </div>

            <div>
                <div class="flex items-center justify-between">
                    <label :for="ids.size" class="text-sm font-medium text-stone-800">{{ strings.size }}</label>
                    <span class="text-xs text-stone-600 tabular-nums" data-testid="label-size-px">
                        {{ fill(strings.size_px, { px: sizePx }) }}
                    </span>
                </div>
                <div class="mt-1 flex items-center gap-2">
                    <input
                        :id="ids.size"
                        type="range"
                        :min="minSizePct"
                        max="20"
                        step="0.5"
                        :value="sizePct"
                        class="h-10 min-w-0 flex-1 accent-orange-700"
                        data-testid="label-size-slider"
                        @input="setSize(Number(($event.target as HTMLInputElement).value))"
                    />
                    <input
                        type="number"
                        :min="minSizePct"
                        max="20"
                        step="0.5"
                        :aria-label="strings.size"
                        :value="sizePct"
                        class="h-9 w-16 rounded-md border border-stone-300 px-1.5 text-right text-sm tabular-nums"
                        data-testid="label-size-input"
                        @change="setSize(Number(($event.target as HTMLInputElement).value))"
                    />
                </div>
            </div>

            <div>
                <div class="flex items-center justify-between">
                    <label :for="ids.opacity" class="text-sm font-medium text-stone-800">{{ strings.opacity }}</label>
                    <span class="text-xs text-stone-600 tabular-nums">{{ opacityPct }}%</span>
                </div>
                <div class="mt-1 flex items-center gap-2">
                    <input
                        :id="ids.opacity"
                        type="range"
                        min="30"
                        max="100"
                        step="5"
                        :value="opacityPct"
                        class="h-10 min-w-0 flex-1 accent-orange-700"
                        data-testid="label-opacity-slider"
                        @input="setOpacity(Number(($event.target as HTMLInputElement).value))"
                    />
                    <input
                        type="number"
                        min="30"
                        max="100"
                        step="5"
                        :aria-label="strings.opacity"
                        :value="opacityPct"
                        class="h-9 w-16 rounded-md border border-stone-300 px-1.5 text-right text-sm tabular-nums"
                        data-testid="label-opacity-input"
                        @change="setOpacity(Number(($event.target as HTMLInputElement).value))"
                    />
                </div>
            </div>

            <button
                type="button"
                class="w-full rounded-md border border-stone-300 px-3 py-2 text-sm font-medium text-stone-800 hover:bg-stone-100 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-orange-700"
                data-testid="label-disable-open"
                @click="openDisableDialog"
            >
                {{ strings.disable_button }}
            </button>
        </template>

        <div v-else class="space-y-2 rounded-md border border-stone-200 bg-stone-50 p-3 text-sm">
            <p class="text-stone-700" data-testid="label-disabled-notice">{{ strings.disabled_notice }}</p>
            <button
                type="button"
                class="w-full rounded-md border border-stone-300 bg-white px-3 py-2 text-sm font-medium text-stone-900 hover:bg-stone-100 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-orange-700"
                data-testid="label-enable"
                @click="enableLabel"
            >
                {{ strings.enable_button }}
            </button>
        </div>

        <ConfirmDialog
            :open="dialogOpen"
            :title="strings.dialog_title"
            :confirm-label="strings.dialog_confirm"
            :cancel-label="strings.dialog_cancel"
            :busy="busy"
            danger
            @confirm="confirmDisable"
            @cancel="dialogOpen = false"
        >
            <p class="text-stone-700">{{ strings.dialog_body }}</p>
            <div class="flex items-start gap-3">
                <input
                    :id="ids.consent"
                    ref="consentBox"
                    v-model="consent"
                    type="checkbox"
                    class="mt-1 size-5 shrink-0 accent-orange-700"
                    :aria-invalid="dialogError !== null && !consent"
                    data-testid="label-disable-consent"
                />
                <label :for="ids.consent">{{ strings.dialog_consent }}</label>
            </div>
            <p v-if="dialogError" role="alert" class="font-medium text-red-800" data-testid="label-disable-error">
                {{ dialogError }}
            </p>
        </ConfirmDialog>
    </section>
</template>
