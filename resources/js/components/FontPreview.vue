<script setup lang="ts">
/**
 * Teks pratinjau dengan font pustaka (T-19). Font baru dimuat (FontFace) saat elemen terlihat, supaya
 * daftar ±200 font tidak mengunduh semuanya sekaligus.
 */
import { fontStyle, loadFont } from '@/lib/fonts';
import type { FontInfo } from '@/types/fonts';
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';

const props = withDefaults(defineProps<{ font: FontInfo; text: string; eager?: boolean }>(), { eager: false });
const emit = defineEmits<{ state: ['loading' | 'ready' | 'failed'] }>();

const el = ref<HTMLElement | null>(null);
const state = ref<'idle' | 'loading' | 'ready' | 'failed'>('idle');
let observer: IntersectionObserver | null = null;

async function load(): Promise<void> {
    if (state.value === 'loading' || state.value === 'ready') return;
    state.value = 'loading';
    emit('state', 'loading');
    const id = props.font.id;
    try {
        await loadFont(props.font);
        if (id !== props.font.id) return;
        state.value = 'ready';
        emit('state', 'ready');
    } catch {
        if (id !== props.font.id) return;
        state.value = 'failed';
        emit('state', 'failed');
    }
}

function observe(): void {
    observer?.disconnect();
    observer = null;
    if (props.eager || typeof IntersectionObserver === 'undefined' || !el.value) {
        void load();
        return;
    }
    observer = new IntersectionObserver(
        (entries) => {
            if (entries.some((e) => e.isIntersecting)) {
                observer?.disconnect();
                void load();
            }
        },
        { rootMargin: '200px' },
    );
    observer.observe(el.value);
}

watch(
    () => props.font.id,
    () => {
        state.value = 'idle';
        observe();
    },
);
onMounted(observe);
onBeforeUnmount(() => observer?.disconnect());

const style = computed(() => fontStyle(props.font, state.value === 'ready'));
</script>

<template>
    <span ref="el" :style="style" :data-font-state="state" class="block truncate" lang="id">{{ text }}</span>
</template>
