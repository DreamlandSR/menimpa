<script setup lang="ts">
import { Link } from '@inertiajs/vue3';

defineProps<{
    version?: string;
}>();
</script>

<template>
    <footer class="mt-10 border-t border-stone-300 pt-4 text-sm text-stone-600">
        <nav aria-label="Tautan kaki halaman" class="flex flex-wrap gap-x-4 gap-y-2">
            <Link
                href="/ketentuan"
                class="rounded underline underline-offset-2 hover:text-stone-900 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-orange-700"
            >
                Ketentuan & privasi
            </Link>
            <Link
                href="/font"
                class="rounded underline underline-offset-2 hover:text-stone-900 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-orange-700"
            >
                Pustaka font
            </Link>
            <Link
                href="/pengaturan"
                class="rounded underline underline-offset-2 hover:text-stone-900 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-orange-700"
            >
                Pengaturan
            </Link>
            <Link
                href="/status"
                class="rounded underline underline-offset-2 hover:text-stone-900 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-orange-700"
            >
                Status
            </Link>
            <span v-if="version"
                >Versi <span data-testid="app-version">{{ version }}</span></span
            >
        </nav>
    </footer>
</template>
