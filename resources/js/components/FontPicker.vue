<script setup lang="ts">
/**
 * Pemilih font pustaka (T-19): cari nama/padanan, saring kategori, daftar dengan pratinjau FontFace.
 * Daftar = listbox ARIA (panah atas/bawah, Home, End; pilihan mengikuti fokus). Dipakai ulang oleh
 * kandidat font (T-21) & panel lapisan teks (T-22).
 */
import FontPreview from '@/components/FontPreview.vue';
import { fill } from '@/lib/format';
import { filterFonts } from '@/lib/fonts';
import { FONT_CATEGORIES, type FontCategory, type FontInfo, type FontsStrings } from '@/types/fonts';
import { computed, nextTick, ref } from 'vue';

const props = defineProps<{
    fonts: FontInfo[];
    strings: FontsStrings;
    previewText: string;
    idPrefix?: string;
}>();

const selected = defineModel<string | null>({ default: null });
const query = defineModel<string>('query', { default: '' });
const category = defineModel<FontCategory | null>('category', { default: null });

const prefix = computed(() => props.idPrefix ?? 'font-picker');
const filtered = computed(() => filterFonts(props.fonts, query.value, category.value));
const list = ref<HTMLElement | null>(null);

const activeId = computed(() =>
    filtered.value.some((f) => f.id === selected.value) ? `${prefix.value}-option-${selected.value}` : undefined,
);

async function choose(font: FontInfo, focus = false): Promise<void> {
    selected.value = font.id;
    await nextTick();
    const option = document.getElementById(`${prefix.value}-option-${font.id}`);
    option?.scrollIntoView?.({ block: 'nearest' });
    if (focus) list.value?.focus();
}

function onKeydown(event: KeyboardEvent): void {
    const items = filtered.value;
    if (items.length === 0) return;
    const index = items.findIndex((f) => f.id === selected.value);
    let next: number | null = null;
    if (event.key === 'ArrowDown') next = index < 0 ? 0 : Math.min(items.length - 1, index + 1);
    else if (event.key === 'ArrowUp') next = index < 0 ? 0 : Math.max(0, index - 1);
    else if (event.key === 'Home') next = 0;
    else if (event.key === 'End') next = items.length - 1;
    const target = next === null ? undefined : items[next];
    if (!target) return;
    event.preventDefault();
    void choose(target);
}

function setCategory(value: 'all' | FontCategory): void {
    category.value = value === 'all' ? null : value;
}
</script>

<template>
    <div class="flex min-w-0 flex-col gap-3" data-testid="font-picker">
        <div>
            <label :for="`${prefix}-search`" class="mb-1 block font-medium text-stone-800">{{ strings.search }}</label>
            <input
                :id="`${prefix}-search`"
                v-model="query"
                type="search"
                :placeholder="strings.search_placeholder"
                autocomplete="off"
                class="w-full rounded-md border border-stone-400 bg-white px-3 py-2 text-stone-900 focus-visible:outline-2 focus-visible:outline-offset-1 focus-visible:outline-orange-700"
                data-testid="font-search"
            />
        </div>

        <fieldset>
            <legend class="mb-1 font-medium text-stone-800">{{ strings.category }}</legend>
            <div class="flex flex-wrap gap-2">
                <label
                    v-for="value in ['all', ...FONT_CATEGORIES] as const"
                    :key="value"
                    class="inline-flex min-h-11 cursor-pointer items-center rounded-full border px-3 text-sm has-[:checked]:border-orange-800 has-[:checked]:bg-orange-50 has-[:checked]:font-semibold has-[:focus-visible]:outline-2 has-[:focus-visible]:outline-offset-1 has-[:focus-visible]:outline-orange-700"
                    :class="'border-stone-400 text-stone-800'"
                >
                    <input
                        type="radio"
                        class="sr-only"
                        :name="`${prefix}-category`"
                        :value="value"
                        :checked="(category ?? 'all') === value"
                        :data-testid="`font-category-${value}`"
                        @change="setCategory(value)"
                    />
                    {{ strings.categories[value] }}
                </label>
            </div>
        </fieldset>

        <p role="status" aria-live="polite" class="text-sm text-stone-700" data-testid="font-count">
            {{ filtered.length ? fill(strings.results, { count: filtered.length }) : strings.empty }}
        </p>

        <ul
            v-show="filtered.length"
            ref="list"
            role="listbox"
            tabindex="0"
            :aria-label="strings.list_label"
            :aria-activedescendant="activeId"
            class="max-h-[28rem] min-h-40 overflow-y-auto rounded-md border border-stone-300 bg-white focus-visible:outline-2 focus-visible:outline-offset-1 focus-visible:outline-orange-700"
            data-testid="font-list"
            @keydown="onKeydown"
        >
            <li
                v-for="font in filtered"
                :id="`${prefix}-option-${font.id}`"
                :key="font.id"
                role="option"
                :aria-selected="font.id === selected"
                class="cursor-pointer border-b border-stone-200 px-3 py-2 last:border-b-0 hover:bg-stone-50 aria-selected:bg-orange-50 aria-selected:outline-2 aria-selected:-outline-offset-2 aria-selected:outline-orange-700"
                :data-testid="`font-option-${font.id}`"
                @click="choose(font, true)"
            >
                <span class="flex items-baseline justify-between gap-2 text-sm text-stone-700">
                    <span class="truncate font-medium text-stone-900">{{ font.family }}</span>
                    <span class="shrink-0">{{ font.style }}</span>
                </span>
                <FontPreview :font="font" :text="previewText" class="text-2xl text-stone-900" />
            </li>
        </ul>
    </div>
</template>
