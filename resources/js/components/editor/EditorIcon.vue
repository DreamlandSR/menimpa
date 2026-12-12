<script setup lang="ts">
/** Ikon garis 24×24 sederhana (digambar sendiri). Selalu dekoratif: teks/aria-label ada di tombol. */
defineProps<{
    name: 'undo' | 'redo' | 'zoom-in' | 'zoom-out' | 'fit' | 'compare' | 'eye' | 'panel';
}>();
</script>

<template>
    <svg
        viewBox="0 0 24 24"
        class="size-5 shrink-0"
        fill="none"
        stroke="currentColor"
        stroke-width="2"
        stroke-linecap="round"
        stroke-linejoin="round"
        aria-hidden="true"
        focusable="false"
    >
        <template v-if="name === 'undo'">
            <path d="M9 14 4 9l5-5" />
            <path d="M4 9h10a6 6 0 0 1 0 12h-3" />
        </template>
        <template v-else-if="name === 'redo'">
            <path d="m15 14 5-5-5-5" />
            <path d="M20 9H10a6 6 0 0 0 0 12h3" />
        </template>
        <template v-else-if="name === 'zoom-in'">
            <circle cx="11" cy="11" r="7" />
            <path d="m20 20-3.5-3.5M8 11h6M11 8v6" />
        </template>
        <template v-else-if="name === 'zoom-out'">
            <circle cx="11" cy="11" r="7" />
            <path d="m20 20-3.5-3.5M8 11h6" />
        </template>
        <template v-else-if="name === 'fit'"><path d="M4 9V4h5M20 9V4h-5M4 15v5h5M20 15v5h-5" /></template>
        <template v-else-if="name === 'compare'">
            <rect x="3" y="4" width="18" height="16" rx="2" />
            <path d="M12 2v20" />
        </template>
        <template v-else-if="name === 'eye'">
            <path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12Z" />
            <circle cx="12" cy="12" r="3" />
        </template>
        <template v-else-if="name === 'panel'">
            <rect x="3" y="4" width="18" height="16" rx="2" />
            <path d="M3 14h18" />
        </template>
    </svg>
</template>
