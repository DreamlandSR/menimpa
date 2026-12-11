<script setup lang="ts">
import AppFooter from '@/components/AppFooter.vue';
import { Head, Link } from '@inertiajs/vue3';
import { computed } from 'vue';

const props = defineProps<{
    project: {
        id: string;
        width: number;
        height: number;
        expiresAt: string | null;
        savedAt: string | null;
        originalUrl: string | null;
    };
}>();

const expiresText = computed(() =>
    props.project.expiresAt
        ? new Intl.DateTimeFormat('id-ID', { dateStyle: 'medium', timeStyle: 'short' }).format(
              new Date(props.project.expiresAt),
          )
        : null,
);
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

        <p role="status" class="mt-3 rounded-md border border-stone-300 bg-white p-3 text-stone-700">
            Gambar sudah siap ({{ project.width }} × {{ project.height }} px, metadata dibuang). Alat edit sedang
            disiapkan.
            <template v-if="expiresText && !project.savedAt">
                Proyek ini dihapus otomatis pada {{ expiresText }}.
            </template>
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

        <AppFooter />
    </main>
</template>
