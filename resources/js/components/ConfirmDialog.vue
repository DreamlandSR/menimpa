<script setup lang="ts">
import { nextTick, ref, useId, watch } from 'vue';

/**
 * Dialog konfirmasi modal di atas elemen <dialog> bawaan: fokus terkunci di dalam, Esc menutup,
 * dan fokus kembali ke pemicu saat ditutup.
 */
const props = defineProps<{
    open: boolean;
    title: string;
    confirmLabel: string;
    cancelLabel: string;
    busy?: boolean;
    danger?: boolean;
}>();

const emit = defineEmits<{ confirm: []; cancel: [] }>();

const dialog = ref<HTMLDialogElement | null>(null);
const cancelButton = ref<HTMLButtonElement | null>(null);
const titleId = useId();
let opener: HTMLElement | null = null;

watch(
    () => props.open,
    async (open) => {
        const el = dialog.value;
        if (!el) {
            return;
        }
        if (open) {
            opener = document.activeElement instanceof HTMLElement ? document.activeElement : null;
            if (typeof el.showModal === 'function') {
                el.showModal();
            } else {
                el.setAttribute('open', ''); // lingkungan tanpa showModal (mis. jsdom)
            }
            await nextTick();
            cancelButton.value?.focus(); // aksi aman lebih dulu
        } else {
            if (typeof el.close === 'function' && el.open) {
                el.close();
            } else {
                el.removeAttribute('open');
            }
            opener?.focus();
        }
    },
);

function onCancel(event: Event): void {
    event.preventDefault(); // Esc: biarkan induk yang menutup lewat prop `open`
    if (!props.busy) {
        emit('cancel');
    }
}
</script>

<template>
    <dialog
        ref="dialog"
        :aria-labelledby="titleId"
        class="m-auto w-[min(32rem,calc(100vw-2rem))] rounded-lg border border-stone-300 bg-white p-0 text-stone-900 shadow-xl backdrop:bg-stone-900/50"
        @cancel="onCancel"
    >
        <form class="space-y-4 p-5" @submit.prevent="emit('confirm')">
            <h2 :id="titleId" class="text-lg font-semibold">{{ title }}</h2>
            <slot />
            <div class="flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
                <button
                    ref="cancelButton"
                    type="button"
                    class="rounded-md border border-stone-400 px-4 py-2.5 font-medium hover:bg-stone-100 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-orange-700"
                    :disabled="busy"
                    @click="emit('cancel')"
                >
                    {{ cancelLabel }}
                </button>
                <button
                    type="submit"
                    :class="[
                        'rounded-md px-4 py-2.5 font-semibold text-white focus-visible:outline-2 focus-visible:outline-offset-2 disabled:cursor-wait disabled:opacity-70',
                        danger
                            ? 'bg-red-700 hover:bg-red-800 focus-visible:outline-red-700'
                            : 'bg-orange-700 hover:bg-orange-800 focus-visible:outline-orange-700',
                    ]"
                    :disabled="busy"
                    :aria-busy="busy"
                    data-testid="dialog-confirm"
                >
                    {{ confirmLabel }}
                </button>
            </div>
        </form>
    </dialog>
</template>
