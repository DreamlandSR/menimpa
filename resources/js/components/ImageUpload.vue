<script setup lang="ts">
import { ApiError, apiRequest } from '@/lib/api';
import { checkFile, isEditableTarget, pickFile, pickFromClipboard, type PickResult } from '@/lib/upload';
import type { CreatedProject, UploadStrings } from '@/types/upload';
import { router } from '@inertiajs/vue3';
import { nextTick, onBeforeUnmount, onMounted, ref } from 'vue';

const props = defineProps<{ strings: UploadStrings }>();

const input = ref<HTMLInputElement | null>(null);
const chooseButton = ref<HTMLButtonElement | null>(null);
const dragging = ref(false);
const uploading = ref(false);
const error = ref<string | null>(null);
let dragDepth = 0;

async function handle(result: PickResult): Promise<void> {
    if (uploading.value) {
        return;
    }
    error.value = null;
    if ('error' in result) {
        error.value = props.strings.errors[result.error];
        return;
    }

    const clientError = checkFile(result.file, props.strings.maxBytes, props.strings.mimes);
    if (clientError) {
        error.value = props.strings.errors[clientError];
        return;
    }

    const form = new FormData();
    form.append('image', result.file, result.file.name || 'tempelan');

    uploading.value = true;
    try {
        const created = await apiRequest<CreatedProject>('POST', '/api/v1/projects', form);
        if (created) {
            router.visit(created.project.editor_url);
            return;
        }
    } catch (e) {
        error.value = e instanceof ApiError ? e.message : props.strings.errors.upload_failed;
    }
    uploading.value = false;
    await nextTick(); // tombol harus aktif kembali sebelum bisa difokuskan
    chooseButton.value?.focus();
}

function onInputChange(event: Event): void {
    const target = event.target as HTMLInputElement;
    void handle(pickFile(target.files));
    target.value = ''; // agar memilih berkas yang sama lagi tetap memicu change
}

function onDragEnter(event: DragEvent): void {
    if (!event.dataTransfer?.types.includes('Files')) {
        return;
    }
    dragDepth++;
    dragging.value = true;
}

function onDragLeave(): void {
    dragDepth = Math.max(0, dragDepth - 1);
    dragging.value = dragDepth > 0;
}

function onDrop(event: DragEvent): void {
    dragDepth = 0;
    dragging.value = false;
    void handle(pickFile(event.dataTransfer?.files));
}

function onPaste(event: ClipboardEvent): void {
    if (isEditableTarget(event.target)) {
        return;
    }
    event.preventDefault();
    void handle(pickFromClipboard(event.clipboardData));
}

// Seret-lepas di luar area jangan membuat browser membuka berkas dan meninggalkan aplikasi.
function preventNavigation(event: DragEvent): void {
    event.preventDefault();
}

onMounted(() => {
    window.addEventListener('paste', onPaste);
    window.addEventListener('dragover', preventNavigation);
    window.addEventListener('drop', preventNavigation);
});

onBeforeUnmount(() => {
    window.removeEventListener('paste', onPaste);
    window.removeEventListener('dragover', preventNavigation);
    window.removeEventListener('drop', preventNavigation);
});
</script>

<template>
    <section
        aria-labelledby="unggah-judul"
        data-testid="dropzone"
        :class="[
            'rounded-lg border-2 border-dashed p-6 text-center transition-colors sm:p-10',
            dragging ? 'border-orange-700 bg-orange-50' : 'border-stone-400 bg-white',
        ]"
        @dragenter.prevent="onDragEnter"
        @dragover.prevent
        @dragleave.prevent="onDragLeave"
        @drop.prevent="onDrop"
    >
        <h2 id="unggah-judul" class="text-lg font-semibold text-stone-900">{{ strings.heading }}</h2>
        <p id="unggah-petunjuk" class="mx-auto mt-2 max-w-prose text-stone-700">
            {{ dragging ? strings.drop_here : strings.hint }}
        </p>

        <input
            ref="input"
            type="file"
            class="sr-only"
            tabindex="-1"
            aria-hidden="true"
            :accept="strings.mimes.join(',')"
            data-testid="file-input"
            @change="onInputChange"
        />
        <button
            ref="chooseButton"
            type="button"
            class="mt-5 w-full rounded-md bg-orange-700 px-5 py-3 font-semibold text-white hover:bg-orange-800 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-orange-700 disabled:cursor-wait disabled:opacity-70 sm:w-auto"
            aria-describedby="unggah-petunjuk"
            :disabled="uploading"
            :aria-busy="uploading"
            @click="input?.click()"
        >
            {{ uploading ? strings.uploading : strings.choose }}
        </button>

        <p role="status" class="mt-3 min-h-6 text-stone-700" data-testid="upload-status">
            {{ uploading ? strings.uploading : '' }}
        </p>
        <p v-if="error" role="alert" class="mt-1 font-medium text-red-800" data-testid="upload-error">
            {{ error }}
        </p>

        <p class="mt-4 text-sm text-stone-600">{{ strings.privacy }}</p>
    </section>
</template>
