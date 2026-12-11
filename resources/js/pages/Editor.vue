<script setup lang="ts">
import AppFooter from '@/components/AppFooter.vue';
import ConfirmDialog from '@/components/ConfirmDialog.vue';
import RemainingTime from '@/components/RemainingTime.vue';
import { ApiError, apiRequest } from '@/lib/api';
import { fill, formatDate } from '@/lib/format';
import type { ProjectStrings, ProjectSummary } from '@/types/projects';
import { Head, Link } from '@inertiajs/vue3';
import { ref, useId } from 'vue';

const props = defineProps<{
    project: ProjectSummary;
    strings: ProjectStrings;
}>();

const savedAt = ref(props.project.savedAt);
const expiresAt = ref(props.project.expiresAt);
const dialogOpen = ref(false);
const consent = ref(false);
const busy = ref(false);
const message = ref<string | null>(null);
const error = ref<string | null>(null);
const consentId = useId();

type SaveResponse = { saved_at: string | null; expires_at: string | null };

function openSave(): void {
    consent.value = false;
    error.value = null;
    dialogOpen.value = true;
}

async function request(method: 'POST' | 'DELETE', body?: unknown): Promise<SaveResponse | null> {
    busy.value = true;
    error.value = null;
    try {
        return await apiRequest<SaveResponse>(method, `/api/v1/projects/${props.project.id}/save`, body);
    } catch (e) {
        error.value = e instanceof ApiError ? e.message : props.strings.failed;
        return null;
    } finally {
        busy.value = false;
    }
}

async function confirmSave(): Promise<void> {
    if (!consent.value) {
        error.value = props.strings.save.consent_required;
        return;
    }
    const result = await request('POST', { consent: true });
    if (result) {
        savedAt.value = result.saved_at;
        expiresAt.value = null;
        message.value = props.strings.save.saved;
        dialogOpen.value = false;
    }
}

async function unsave(): Promise<void> {
    const result = await request('DELETE');
    if (result) {
        savedAt.value = null;
        expiresAt.value = result.expires_at;
        message.value = props.strings.save.unsaved;
    }
}
</script>

<template>
    <Head title="Editor" />
    <main class="mx-auto max-w-5xl px-4 py-6">
        <header class="flex flex-wrap items-center justify-between gap-3">
            <h1 class="text-xl font-bold text-stone-900">Editor</h1>
            <Link
                href="/"
                class="rounded font-medium text-orange-800 underline underline-offset-2 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-orange-700"
            >
                Unggah gambar lain
            </Link>
        </header>

        <section
            class="mt-3 flex flex-wrap items-center justify-between gap-3 rounded-md border border-stone-300 bg-white p-3"
            aria-label="Penyimpanan proyek"
        >
            <p class="text-stone-700">
                <template v-if="savedAt">{{ fill(strings.list.saved_on, { date: formatDate(savedAt) }) }}</template>
                <RemainingTime v-else :expires-at="expiresAt" :strings="strings.remaining" />
            </p>
            <button
                v-if="!savedAt"
                type="button"
                class="w-full rounded-md bg-orange-700 px-4 py-2.5 font-semibold text-white hover:bg-orange-800 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-orange-700 sm:w-auto"
                data-testid="save-project"
                @click="openSave"
            >
                {{ strings.save.button }}
            </button>
            <button
                v-else
                type="button"
                class="w-full rounded-md border border-stone-400 px-4 py-2.5 font-medium hover:bg-stone-100 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-orange-700 disabled:opacity-70 sm:w-auto"
                :disabled="busy"
                data-testid="unsave-project"
                @click="unsave"
            >
                {{ strings.save.unsave }}
            </button>
        </section>
        <p role="status" class="mt-2 min-h-6 text-sm text-stone-700" data-testid="save-status">{{ message ?? '' }}</p>
        <p v-if="error && !dialogOpen" role="alert" class="text-sm font-medium text-red-800">{{ error }}</p>

        <p class="mt-2 text-stone-700">
            Gambar sudah siap ({{ project.width }} × {{ project.height }} px, metadata dibuang). Alat edit sedang
            disiapkan.
        </p>

        <figure v-if="project.originalUrl" class="mt-4">
            <img
                :src="project.originalUrl"
                :width="project.width"
                :height="project.height"
                alt="Gambar yang diunggah"
                class="h-auto max-h-[75vh] w-auto max-w-full rounded border border-stone-300 bg-[repeating-conic-gradient(#e7e5e4_0_25%,#fff_0_50%)] bg-[length:16px_16px] object-contain"
                data-testid="original-image"
            />
        </figure>

        <ConfirmDialog
            :open="dialogOpen"
            :title="strings.save.dialog_title"
            :confirm-label="strings.save.confirm"
            :cancel-label="strings.save.cancel"
            :busy="busy"
            @confirm="confirmSave"
            @cancel="dialogOpen = false"
        >
            <p class="text-stone-700">{{ strings.save.dialog_body }}</p>
            <div class="flex items-start gap-3">
                <input
                    :id="consentId"
                    v-model="consent"
                    type="checkbox"
                    class="mt-1 size-5 shrink-0 accent-orange-700"
                    :aria-invalid="error !== null && !consent"
                    data-testid="save-consent"
                />
                <label :for="consentId">{{ strings.save.consent }}</label>
            </div>
            <p v-if="error" role="alert" class="font-medium text-red-800" data-testid="dialog-error">{{ error }}</p>
        </ConfirmDialog>

        <AppFooter />
    </main>
</template>
