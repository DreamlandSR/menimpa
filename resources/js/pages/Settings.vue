<script setup lang="ts">
import AppFooter from '@/components/AppFooter.vue';
import ConfirmDialog from '@/components/ConfirmDialog.vue';
import { ApiError, apiRequest } from '@/lib/api';
import { fill, formatBytes } from '@/lib/format';
import type { PruneSummary, SettingsStrings } from '@/types/projects';
import { Head, Link } from '@inertiajs/vue3';
import { ref } from 'vue';

const props = defineProps<{
    retentionHours: number;
    preferences: { auto_detect: boolean };
    strings: SettingsStrings;
}>();

const autoDetect = ref(props.preferences.auto_detect);
const savingPreference = ref(false);
const preferenceStatus = ref<string | null>(null);
const preferenceError = ref<string | null>(null);

async function setAutoDetect(event: Event): Promise<void> {
    const enabled = (event.target as HTMLInputElement).checked;
    const previous = autoDetect.value;
    autoDetect.value = enabled;
    savingPreference.value = true;
    preferenceStatus.value = null;
    preferenceError.value = null;
    try {
        const body = await apiRequest<{ settings: { auto_detect: boolean } }>('PATCH', '/api/v1/settings', {
            auto_detect: enabled,
        });
        autoDetect.value = body?.settings.auto_detect ?? enabled;
        preferenceStatus.value = props.strings.detection.saved;
    } catch {
        autoDetect.value = previous;
        preferenceError.value = props.strings.detection.failed;
    } finally {
        savingPreference.value = false;
    }
}

const preview = ref<PruneSummary | null>(null);
const checking = ref(false);
const busy = ref(false);
const status = ref<string | null>(null);
const error = ref<string | null>(null);

async function check(): Promise<void> {
    checking.value = true;
    error.value = null;
    status.value = null;
    try {
        const result = await apiRequest<PruneSummary>('GET', '/api/v1/maintenance/prune-preview');
        if (!result || (result.projects === 0 && result.orphan_directories === 0)) {
            status.value = props.strings.prune.nothing;
        } else {
            preview.value = result;
        }
    } catch (e) {
        error.value = e instanceof ApiError ? e.message : props.strings.prune.failed;
    } finally {
        checking.value = false;
    }
}

async function prune(): Promise<void> {
    busy.value = true;
    try {
        const result = await apiRequest<PruneSummary>('POST', '/api/v1/maintenance/prune', { confirm: true });
        if (result) {
            status.value = fill(props.strings.prune.done, { files: result.files, size: formatBytes(result.bytes) });
        }
    } catch (e) {
        error.value = e instanceof ApiError ? e.message : props.strings.prune.failed;
    } finally {
        busy.value = false;
        preview.value = null;
    }
}
</script>

<template>
    <Head :title="strings.title" />
    <main class="mx-auto max-w-3xl px-4 py-8">
        <header class="flex flex-wrap items-center justify-between gap-3">
            <h1 class="text-2xl font-bold text-stone-900">{{ strings.title }}</h1>
            <Link
                href="/"
                class="rounded font-medium text-orange-800 underline underline-offset-2 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-orange-700"
            >
                {{ strings.back_home }}
            </Link>
        </header>

        <section aria-labelledby="penyimpanan" class="mt-6 rounded-lg border border-stone-300 bg-white p-4 sm:p-6">
            <h2 id="penyimpanan" class="text-lg font-semibold text-stone-900">{{ strings.retention.heading }}</h2>
            <p class="mt-2 text-stone-700">{{ strings.retention.body }}</p>
        </section>

        <section aria-labelledby="deteksi" class="mt-6 rounded-lg border border-stone-300 bg-white p-4 sm:p-6">
            <h2 id="deteksi" class="text-lg font-semibold text-stone-900">{{ strings.detection.heading }}</h2>
            <label class="mt-3 flex min-h-11 cursor-pointer items-start gap-3">
                <input
                    type="checkbox"
                    class="mt-1 size-5 shrink-0 accent-orange-700"
                    :checked="autoDetect"
                    :disabled="savingPreference"
                    aria-describedby="deteksi-hint"
                    data-testid="auto-detect"
                    @change="setAutoDetect"
                />
                <span class="font-medium text-stone-900">{{ strings.detection.auto }}</span>
            </label>
            <p id="deteksi-hint" class="mt-1 text-stone-700">{{ strings.detection.hint }}</p>
            <p role="status" class="mt-2 min-h-6 text-stone-700" data-testid="auto-detect-status">
                {{ preferenceStatus ?? '' }}
            </p>
            <p v-if="preferenceError" role="alert" class="font-medium text-red-800">{{ preferenceError }}</p>
        </section>

        <section aria-labelledby="bersihkan" class="mt-6 rounded-lg border border-stone-300 bg-white p-4 sm:p-6">
            <h2 id="bersihkan" class="text-lg font-semibold text-stone-900">{{ strings.prune.heading }}</h2>
            <p class="mt-2 text-stone-700">{{ strings.prune.body }}</p>
            <button
                type="button"
                class="mt-4 w-full rounded-md border border-stone-500 px-4 py-2.5 font-medium hover:bg-stone-100 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-orange-700 disabled:cursor-wait disabled:opacity-70 sm:w-auto"
                :disabled="checking"
                :aria-busy="checking"
                data-testid="prune-check"
                @click="check"
            >
                {{ checking ? strings.prune.checking : strings.prune.check }}
            </button>
            <p role="status" class="mt-3 min-h-6 text-stone-700" data-testid="prune-status">{{ status ?? '' }}</p>
            <p v-if="error" role="alert" class="font-medium text-red-800">{{ error }}</p>
        </section>

        <ConfirmDialog
            :open="preview !== null"
            :title="strings.prune.dialog_title"
            :confirm-label="strings.prune.confirm"
            :cancel-label="strings.prune.cancel"
            :busy="busy"
            danger
            @confirm="prune"
            @cancel="preview = null"
        >
            <p v-if="preview" class="text-stone-700" data-testid="prune-summary">
                {{
                    fill(strings.prune.dialog_body, {
                        projects: preview.projects,
                        orphans: preview.orphan_directories,
                        files: preview.files,
                        size: formatBytes(preview.bytes),
                    })
                }}
            </p>
        </ConfirmDialog>

        <AppFooter />
    </main>
</template>
