<script setup lang="ts">
import { runMessage } from '@/lib/runs';
import { isTerminal, type Run, type RunStrings } from '@/types/runs';
import { computed, onBeforeUnmount, ref, useId, watch } from 'vue';

/**
 * Progres satu run. Teks status diumumkan lewat aria-live (polite; galat lewat role="alert").
 * Bila run masih menunggu antrean lebih dari `queuedHintAfterMs`, tampilkan petunjuk worker antrean.
 */
const props = withDefaults(
    defineProps<{
        run: Run | null;
        strings: RunStrings;
        cancellable?: boolean;
        queuedHintAfterMs?: number;
    }>(),
    { cancellable: false, queuedHintAfterMs: 10_000 },
);

const emit = defineEmits<{ cancel: [] }>();

const labelId = useId();
const message = computed(() => (props.run ? runMessage(props.run, props.strings) : ''));
const failed = computed(() => props.run?.status === 'failed');
const active = computed(() => props.run !== null && !isTerminal(props.run.status));

const showQueuedHint = ref(false);
let hintTimer: ReturnType<typeof setTimeout> | undefined;

watch(
    () => [props.run?.id, props.run?.status] as const,
    ([, status]) => {
        clearTimeout(hintTimer);
        showQueuedHint.value = false;
        if (status === 'queued') {
            hintTimer = setTimeout(() => (showQueuedHint.value = true), props.queuedHintAfterMs);
        }
    },
    { immediate: true },
);
onBeforeUnmount(() => clearTimeout(hintTimer));
</script>

<template>
    <div class="space-y-2" data-testid="run-progress">
        <p :id="labelId" role="status" aria-live="polite" class="min-h-6 text-stone-800" data-testid="run-message">
            <template v-if="!failed">{{ message }}</template>
        </p>
        <p v-if="failed" role="alert" class="font-medium text-red-800" data-testid="run-error">{{ message }}</p>
        <progress
            v-if="active && run"
            class="h-2 w-full accent-orange-700"
            max="100"
            :value="run.status === 'running' ? run.progress : undefined"
            :aria-labelledby="labelId"
            data-testid="run-bar"
        />
        <p
            v-if="showQueuedHint && run?.status === 'queued'"
            class="text-sm text-stone-700"
            data-testid="run-queued-hint"
        >
            {{ strings.queued_hint }}
        </p>
        <button
            v-if="cancellable && active"
            type="button"
            class="rounded-md border border-stone-500 px-3 py-1.5 text-sm font-medium hover:bg-stone-100 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-orange-700"
            data-testid="run-cancel"
            @click="emit('cancel')"
        >
            {{ strings.cancel }}
        </button>
    </div>
</template>
