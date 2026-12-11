<script setup lang="ts">
import AppFooter from '@/components/AppFooter.vue';
import { Head } from '@inertiajs/vue3';

defineProps<{
    appVersion: string;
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

        <section
            aria-labelledby="status-heading"
            class="rounded-lg border border-dashed border-stone-400 bg-white p-6 text-stone-700"
        >
            <h2 id="status-heading" class="text-lg font-semibold text-stone-900">Sedang disiapkan</h2>
            <p class="mt-2">
                Fitur unggah dan editor belum tersedia. Halaman ini hanya penanda bahwa kerangka aplikasi sudah
                berjalan.
            </p>
        </section>

        <p class="text-sm text-stone-600">Setiap hasil ekspor akan diberi tanda “Editan / Parodi”.</p>

        <AppFooter :version="appVersion" />
    </main>
</template>
