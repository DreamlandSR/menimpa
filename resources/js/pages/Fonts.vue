<script setup lang="ts">
import AppFooter from '@/components/AppFooter.vue';
import FontPicker from '@/components/FontPicker.vue';
import FontPreview from '@/components/FontPreview.vue';
import { fill } from '@/lib/format';
import type { FontAliases, FontCategory, FontInfo, FontsStrings } from '@/types/fonts';
import { Head, Link } from '@inertiajs/vue3';
import { computed, ref } from 'vue';

const props = defineProps<{
    fonts: FontInfo[];
    aliases: FontAliases;
    categories: FontCategory[];
    strings: FontsStrings;
}>();

const byId = computed(() => new Map(props.fonts.map((f) => [f.id, f])));
const selectedId = ref<string | null>(props.aliases.Impact?.[0] ?? props.fonts[0]?.id ?? null);
const selected = computed(() => (selectedId.value ? (byId.value.get(selectedId.value) ?? null) : null));
const query = ref('');
const category = ref<FontCategory | null>(null);
const previewText = ref(props.strings.preview_default);
const shownText = computed(() => previewText.value.trim() || props.strings.preview_default);
const loadState = ref<'loading' | 'ready' | 'failed' | null>(null);

const variable = computed(() => {
    const range = selected.value?.axes?.wght;
    return range ? fill(props.strings.variable, { min: Math.round(range[0]), max: Math.round(range[1]) }) : null;
});

/** Pilih dari tabel padanan: kosongkan saringan agar font terpilih terlihat di daftar. */
function pick(id: string): void {
    query.value = '';
    category.value = null;
    selectedId.value = id;
    document.getElementById('detail-font')?.scrollIntoView?.({ block: 'nearest', behavior: 'smooth' });
}
</script>

<template>
    <Head :title="strings.title" />
    <main class="mx-auto max-w-5xl px-4 py-8">
        <header class="flex flex-wrap items-center justify-between gap-3">
            <h1 class="text-2xl font-bold text-stone-900">{{ strings.title }}</h1>
            <Link
                href="/"
                class="rounded font-medium text-orange-800 underline underline-offset-2 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-orange-700"
            >
                {{ strings.back_home }}
            </Link>
        </header>
        <p class="mt-2 max-w-3xl text-stone-700">{{ strings.intro }}</p>

        <p
            v-if="fonts.length === 0"
            role="alert"
            class="mt-6 rounded-lg border border-amber-400 bg-amber-50 p-4 font-medium text-amber-950"
            data-testid="fonts-not-synced"
        >
            {{ strings.not_synced }}
        </p>

        <template v-else>
            <div class="mt-6">
                <label for="preview-text" class="mb-1 block font-medium text-stone-800">{{ strings.preview }}</label>
                <input
                    id="preview-text"
                    v-model="previewText"
                    type="text"
                    maxlength="80"
                    class="w-full rounded-md border border-stone-400 bg-white px-3 py-2 text-stone-900 focus-visible:outline-2 focus-visible:outline-offset-1 focus-visible:outline-orange-700"
                    data-testid="font-preview-text"
                />
            </div>

            <div class="mt-6 grid gap-6 md:grid-cols-[minmax(0,1fr)_minmax(0,1fr)]">
                <FontPicker
                    v-model="selectedId"
                    v-model:query="query"
                    v-model:category="category"
                    :fonts="fonts"
                    :strings="strings"
                    :preview-text="shownText"
                />

                <section
                    v-if="selected"
                    id="detail-font"
                    aria-labelledby="detail-font-heading"
                    class="min-w-0 self-start rounded-lg border border-stone-300 bg-white p-4 md:sticky md:top-4"
                    data-testid="font-detail"
                >
                    <h2 id="detail-font-heading" class="text-sm font-semibold text-stone-600">
                        {{ strings.selected }}
                    </h2>
                    <p class="mt-1 text-xl font-bold text-stone-900" data-testid="font-detail-name">
                        {{ selected.family }} {{ selected.style }}
                    </p>
                    <div class="mt-3 overflow-hidden rounded-md bg-stone-100 px-3 py-4">
                        <FontPreview
                            :font="selected"
                            :text="shownText"
                            eager
                            class="text-4xl leading-tight whitespace-normal text-stone-900"
                            @state="loadState = $event"
                        />
                    </div>
                    <p role="status" class="mt-1 min-h-6 text-sm text-stone-700" data-testid="font-load-status">
                        {{
                            loadState === 'loading'
                                ? strings.loading
                                : loadState === 'failed'
                                  ? strings.load_failed
                                  : ''
                        }}
                    </p>
                    <p
                        v-if="!selected.latin_ext"
                        class="text-sm font-medium text-amber-900"
                        data-testid="font-no-latin-ext"
                    >
                        {{ strings.no_latin_ext }}
                    </p>
                    <dl class="mt-3 grid grid-cols-[auto_minmax(0,1fr)] gap-x-4 gap-y-1 text-sm">
                        <dt class="text-stone-600">{{ strings.details.weight }}</dt>
                        <dd class="text-stone-900">{{ variable ?? selected.weight }}</dd>
                        <dt class="text-stone-600">{{ strings.details.category }}</dt>
                        <dd class="text-stone-900">{{ strings.categories[selected.category] }}</dd>
                        <dt class="text-stone-600">{{ strings.details.license }}</dt>
                        <dd class="text-stone-900" data-testid="font-detail-license">{{ selected.license }}</dd>
                        <template v-if="selected.version">
                            <dt class="text-stone-600">{{ strings.details.version }}</dt>
                            <dd class="text-stone-900">{{ selected.version }}</dd>
                        </template>
                        <template v-if="selected.designer">
                            <dt class="text-stone-600">{{ strings.details.designer }}</dt>
                            <dd class="break-words text-stone-900">{{ selected.designer }}</dd>
                        </template>
                        <template v-if="selected.alias_of.length">
                            <dt class="text-stone-600">{{ strings.details.alias_of }}</dt>
                            <dd class="text-stone-900">{{ selected.alias_of.join(', ') }}</dd>
                        </template>
                        <dt class="text-stone-600">{{ strings.details.source }}</dt>
                        <dd class="min-w-0">
                            <a
                                :href="selected.source_url"
                                target="_blank"
                                rel="noopener noreferrer"
                                class="break-all text-orange-800 underline underline-offset-2 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-orange-700"
                                >google/fonts</a
                            >
                        </dd>
                    </dl>
                    <p class="mt-3 text-xs text-stone-600">{{ strings.licenses_note }}</p>
                </section>
            </div>

            <section aria-labelledby="padanan" class="mt-8 rounded-lg border border-stone-300 bg-white p-4 sm:p-6">
                <h2 id="padanan" class="text-lg font-semibold text-stone-900">{{ strings.aliases.heading }}</h2>
                <p class="mt-1 text-stone-700">{{ strings.aliases.body }}</p>
                <table class="mt-3 w-full text-left text-sm" data-testid="font-aliases">
                    <thead>
                        <tr class="border-b border-stone-300">
                            <th scope="col" class="py-2 pr-4 font-semibold text-stone-800">
                                {{ strings.aliases.popular }}
                            </th>
                            <th scope="col" class="py-2 font-semibold text-stone-800">
                                {{ strings.aliases.equivalent }}
                            </th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr
                            v-for="(ids, name) in aliases"
                            :key="name"
                            class="border-b border-stone-200 last:border-b-0"
                        >
                            <th scope="row" class="py-2 pr-4 align-top font-medium text-stone-900">{{ name }}</th>
                            <td class="py-1">
                                <span class="flex flex-wrap gap-2">
                                    <button
                                        v-for="id in ids.filter((x) => byId.has(x))"
                                        :key="id"
                                        type="button"
                                        class="min-h-11 rounded-md border border-stone-400 px-3 text-stone-900 hover:bg-stone-50 focus-visible:outline-2 focus-visible:outline-offset-1 focus-visible:outline-orange-700 aria-pressed:border-orange-800 aria-pressed:bg-orange-50"
                                        :aria-pressed="selectedId === id"
                                        :data-testid="`font-alias-${id}`"
                                        @click="pick(id)"
                                    >
                                        {{ byId.get(id)?.family }}
                                    </button>
                                </span>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </section>
        </template>

        <AppFooter />
    </main>
</template>
