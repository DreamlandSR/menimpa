<script setup lang="ts">
/**
 * Panel "Ekspor hasil" (T-25): pilih format (PNG/JPG), kualitas JPG (60–100), skala hasil,
 * lalu jalankan ekspor di server dan unduh berkas ber-metadata + label tercetak.
 */
import RunProgress from '@/components/RunProgress.vue';
import { fill } from '@/lib/format';
import { useExport, type ExportFormat } from '@/stores/export';
import type { EditorStrings } from '@/types/editor';
import type { RunStrings } from '@/types/runs';
import { computed, useId } from 'vue';

const props = defineProps<{
    strings: EditorStrings['export'];
    runStrings: RunStrings;
    image: { width: number; height: number };
}>();

const exp = useExport();
const ids = {
    format: useId(),
    quality: useId(),
    scale: useId(),
};

const scales = [1, 0.75, 0.5, 0.25] as const;

const targetDimensions = computed(() =>
    fill(props.strings.dimensions, {
        width: Math.max(1, Math.round(props.image.width * exp.scale)),
        height: Math.max(1, Math.round(props.image.height * exp.scale)),
    }),
);

function formatBytes(bytes: number): string {
    if (bytes < 1024) return `${bytes} B`;
    if (bytes < 1024 * 1024) return `${(bytes / 1024).toFixed(1)} KB`;
    return `${(bytes / (1024 * 1024)).toFixed(2)} MB`;
}
</script>

<template>
    <section
        aria-labelledby="panel-export"
        class="mt-5 space-y-3 border-t border-stone-200 pt-4"
        data-testid="export-panel"
    >
        <h2 id="panel-export" class="font-semibold text-stone-900">{{ strings.heading }}</h2>

        <div>
            <label :for="ids.format" class="block text-sm font-medium text-stone-800">{{ strings.format }}</label>
            <select
                :id="ids.format"
                :value="exp.format"
                class="mt-1 h-10 w-full rounded-md border border-stone-300 bg-white px-2 text-sm text-stone-900 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-orange-700"
                data-testid="export-format"
                @change="exp.format = ($event.target as HTMLSelectElement).value as ExportFormat"
            >
                <option value="png">{{ strings.formats.png }}</option>
                <option value="jpg">{{ strings.formats.jpg }}</option>
            </select>
        </div>

        <div v-if="exp.format === 'jpg'">
            <div class="flex items-center justify-between">
                <label :for="ids.quality" class="text-sm font-medium text-stone-800">{{ strings.quality }}</label>
                <span class="text-sm text-stone-700 tabular-nums">{{ exp.quality }}</span>
            </div>
            <div class="mt-1 flex items-center gap-2">
                <input
                    :id="ids.quality"
                    type="range"
                    min="60"
                    max="100"
                    step="1"
                    :value="exp.quality"
                    class="h-10 min-w-0 flex-1 accent-orange-700"
                    data-testid="export-quality-slider"
                    @input="exp.setQuality(Number(($event.target as HTMLInputElement).value))"
                />
                <input
                    type="number"
                    min="60"
                    max="100"
                    step="1"
                    :aria-label="strings.quality"
                    :value="exp.quality"
                    class="h-10 w-16 rounded-md border border-stone-300 px-1.5 text-right text-sm tabular-nums"
                    data-testid="export-quality-input"
                    @change="exp.setQuality(Number(($event.target as HTMLInputElement).value))"
                />
            </div>
        </div>

        <div>
            <div class="flex items-center justify-between">
                <label :for="ids.scale" class="text-sm font-medium text-stone-800">{{ strings.scale }}</label>
                <span class="text-xs text-stone-600 tabular-nums" data-testid="export-dimensions">
                    {{ targetDimensions }}
                </span>
            </div>
            <select
                :id="ids.scale"
                :value="exp.scale"
                class="mt-1 h-10 w-full rounded-md border border-stone-300 bg-white px-2 text-sm text-stone-900 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-orange-700"
                data-testid="export-scale"
                @change="exp.scale = Number(($event.target as HTMLSelectElement).value)"
            >
                <option v-for="s in scales" :key="s" :value="s">{{ Math.round(s * 100) }}%</option>
            </select>
        </div>

        <button
            type="button"
            class="w-full rounded-md bg-orange-700 px-4 py-2.5 text-sm font-semibold text-white hover:bg-orange-800 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-orange-700 disabled:cursor-not-allowed disabled:opacity-60"
            :disabled="exp.exporting"
            data-testid="export-submit"
            @click="exp.startExport()"
        >
            {{ exp.exporting ? strings.exporting : strings.submit }}
        </button>

        <RunProgress v-if="exp.run && exp.exporting" :run="exp.run" :strings="runStrings" @cancel="exp.cancel()" />

        <p v-if="exp.error" role="alert" class="text-sm font-medium text-red-800" data-testid="export-error">
            {{ exp.error }}
        </p>

        <div
            v-if="exp.result"
            role="status"
            class="rounded-md border border-stone-200 bg-stone-50 p-3 text-sm"
            data-testid="export-ready"
        >
            <p class="text-stone-800">
                {{ fill(strings.ready, { size: formatBytes(exp.result.bytes) }) }}
            </p>
            <a
                :href="exp.result.download_url"
                :download="exp.result.filename"
                class="mt-1.5 inline-block font-semibold text-orange-800 underline hover:text-orange-900 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-orange-700"
                data-testid="export-download"
            >
                {{ fill(strings.download, { filename: exp.result.filename }) }}
            </a>
        </div>
    </section>
</template>
