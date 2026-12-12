<script setup lang="ts">
import EditorIcon from '@/components/editor/EditorIcon.vue';
import type { EditorStrings } from '@/types/editor';
import { useId } from 'vue';

/**
 * Panel alat: kolom kanan di layar lebar (≥ md), lembar bawah (bottom sheet) yang dapat dibuka/ditutup
 * di layar sempit (PRD: tata letak 360 px).
 */
defineProps<{ strings: EditorStrings }>();
const open = defineModel<boolean>('open', { default: false });
const contentId = useId();
</script>

<template>
    <aside
        :aria-label="strings.panel.label"
        class="fixed inset-x-0 bottom-0 z-20 flex max-h-[65dvh] flex-col rounded-t-xl border-t border-stone-300 bg-white shadow-[0_-4px_16px_rgba(0,0,0,0.12)] md:static md:z-auto md:max-h-none md:w-80 md:shrink-0 md:rounded-none md:border-t-0 md:border-l md:shadow-none"
        data-testid="editor-panel"
    >
        <button
            type="button"
            class="flex min-h-11 items-center justify-center gap-2 border-b border-stone-200 px-4 text-sm font-semibold text-stone-900 focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-orange-700 md:hidden"
            :aria-expanded="open"
            :aria-controls="contentId"
            data-testid="panel-toggle"
            @click="open = !open"
        >
            <span class="h-1 w-10 rounded-full bg-stone-300" aria-hidden="true" />
            <EditorIcon name="panel" />
            {{ open ? strings.panel.close : strings.panel.open }}
        </button>
        <div
            :id="contentId"
            class="min-h-0 flex-1 overflow-y-auto overscroll-contain p-4 md:block"
            :class="open ? 'block' : 'hidden'"
            data-testid="panel-content"
        >
            <slot />
        </div>
    </aside>
</template>
