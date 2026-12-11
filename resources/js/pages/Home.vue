<script setup lang="ts">
import AppFooter from '@/components/AppFooter.vue';
import ImageUpload from '@/components/ImageUpload.vue';
import ProjectList from '@/components/ProjectList.vue';
import type { ProjectStrings, ProjectSummary } from '@/types/projects';
import type { UploadStrings } from '@/types/upload';
import { Head } from '@inertiajs/vue3';

defineProps<{
    appVersion: string;
    upload: UploadStrings;
    projects: { active: ProjectSummary[]; saved: ProjectSummary[] };
    strings: ProjectStrings;
}>();
</script>

<template>
    <Head title="Beranda" />
    <main class="mx-auto flex min-h-screen max-w-3xl flex-col justify-center gap-6 px-4 py-10">
        <header class="space-y-2">
            <h1 class="text-3xl font-bold tracking-tight text-stone-900 sm:text-4xl">Menimpa</h1>
            <p class="text-base text-stone-700">
                Editor meme untuk bersenang-senang: timpa teks atau sebagian gambar agar tampak menyatu dengan aslinya.
            </p>
        </header>

        <ImageUpload :strings="upload" />

        <ProjectList :projects="projects" :strings="strings" />

        <p class="text-sm text-stone-600">Setiap hasil ekspor akan diberi tanda “Editan / Parodi”.</p>

        <AppFooter :version="appVersion" />
    </main>
</template>
