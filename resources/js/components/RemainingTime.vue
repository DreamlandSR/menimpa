<script setup lang="ts">
import { formatRemaining, type RemainingStrings } from '@/lib/format';
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';

const props = defineProps<{ expiresAt: string | null; strings: RemainingStrings }>();

const now = ref(new Date());
let timer: ReturnType<typeof setInterval> | undefined;

onMounted(() => {
    timer = setInterval(() => (now.value = new Date()), 30_000);
});
onBeforeUnmount(() => clearInterval(timer));

const text = computed(() => formatRemaining(props.expiresAt, now.value, props.strings));
</script>

<template>
    <span data-testid="remaining-time">{{ text }}</span>
</template>
