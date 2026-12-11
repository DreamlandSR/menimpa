<script setup lang="ts">
import AppFooter from '@/components/AppFooter.vue';
import { ApiError, apiRequest } from '@/lib/api';
import type { TermsContent } from '@/types/terms';
import { Head, Link, router } from '@inertiajs/vue3';
import { computed, ref } from 'vue';

const props = defineProps<{
    terms: TermsContent;
    currentVersion: number;
    accepted: boolean;
    acceptedAt: string | null;
    needsReaccept: boolean;
    redirectTo: string;
}>();

const agreed = ref(false);
const submitting = ref(false);
const error = ref<string | null>(null);
const checkbox = ref<HTMLInputElement | null>(null);

const acceptedText = computed(() => {
    if (!props.acceptedAt) {
        return '';
    }
    const date = new Intl.DateTimeFormat('id-ID', { dateStyle: 'long', timeStyle: 'short' }).format(
        new Date(props.acceptedAt),
    );
    return props.terms.accepted.replace(':version', String(props.currentVersion)).replace(':date', date);
});

async function submit(): Promise<void> {
    error.value = null;
    if (!agreed.value) {
        error.value = props.terms.form.must_check;
        checkbox.value?.focus();
        return;
    }

    submitting.value = true;
    try {
        await apiRequest('POST', '/api/v1/terms/accept', { version: props.currentVersion, agree: true });
        router.visit(props.redirectTo);
    } catch (e) {
        error.value = e instanceof ApiError ? e.message : props.terms.form.failed;
        submitting.value = false;
    }
}
</script>

<template>
    <Head :title="terms.title" />
    <main class="mx-auto max-w-3xl px-4 py-8 sm:py-12">
        <header class="space-y-1">
            <h1 class="text-2xl font-bold tracking-tight text-stone-900 sm:text-3xl">{{ terms.title }}</h1>
            <p class="text-sm text-stone-600">Versi {{ currentVersion }} · diperbarui {{ terms.updated }}</p>
        </header>

        <p
            v-if="needsReaccept"
            role="status"
            class="mt-4 rounded-md border border-amber-400 bg-amber-50 p-3 text-amber-900"
            data-testid="reaccept"
        >
            {{ terms.form.reaccept }}
        </p>

        <section
            aria-labelledby="ringkasan"
            class="mt-6 rounded-lg border border-stone-300 bg-white p-4 shadow-sm sm:p-6"
        >
            <h2 id="ringkasan" class="text-lg font-semibold text-stone-900">{{ terms.summary.heading }}</h2>
            <p class="mt-2 text-stone-800">{{ terms.summary.intro }}</p>
            <ul class="mt-3 list-disc space-y-2 pl-5 text-stone-800">
                <li v-for="point in terms.summary.points" :key="point">{{ point }}</li>
            </ul>
            <a
                href="#lengkap"
                class="mt-4 inline-block rounded font-medium text-orange-800 underline underline-offset-2 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-orange-700"
            >
                {{ terms.summary.read_more }}
            </a>
        </section>

        <form
            v-if="!accepted"
            class="mt-6 rounded-lg border-2 border-orange-700 bg-orange-50 p-4 sm:p-6"
            aria-labelledby="persetujuan"
            novalidate
            data-testid="accept-form"
            @submit.prevent="submit"
        >
            <h2 id="persetujuan" class="text-lg font-semibold text-stone-900">{{ terms.form.heading }}</h2>
            <div class="mt-3 flex items-start gap-3">
                <input
                    id="setuju"
                    ref="checkbox"
                    v-model="agreed"
                    type="checkbox"
                    class="mt-1 size-5 shrink-0 accent-orange-700 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-orange-700"
                    :aria-invalid="error !== null && !agreed"
                    :aria-describedby="error ? 'galat-setuju' : undefined"
                />
                <label for="setuju" class="text-stone-900">{{ terms.form.checkbox }}</label>
            </div>
            <p v-if="error" id="galat-setuju" role="alert" class="mt-3 font-medium text-red-800">{{ error }}</p>
            <button
                type="submit"
                class="mt-4 w-full rounded-md bg-orange-700 px-4 py-3 font-semibold text-white hover:bg-orange-800 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-orange-700 disabled:cursor-wait disabled:opacity-70 sm:w-auto"
                :disabled="submitting"
                :aria-busy="submitting"
            >
                {{ submitting ? terms.form.submitting : terms.form.submit }}
            </button>
        </form>

        <div
            v-else
            role="status"
            class="mt-6 rounded-md border border-emerald-600 bg-emerald-50 p-4 text-emerald-900"
            data-testid="accepted"
        >
            <p>{{ acceptedText }}</p>
            <Link
                href="/"
                class="mt-2 inline-block rounded font-medium underline underline-offset-2 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-emerald-700"
            >
                {{ terms.back_home }}
            </Link>
        </div>

        <div id="lengkap" class="mt-10 space-y-8">
            <section v-for="section in terms.sections" :key="section.id" :aria-labelledby="`bagian-${section.id}`">
                <h2 :id="`bagian-${section.id}`" class="text-xl font-semibold text-stone-900">
                    {{ section.heading }}
                </h2>
                <p v-for="paragraph in section.paragraphs ?? []" :key="paragraph" class="mt-2 text-stone-800">
                    {{ paragraph }}
                </p>
                <ul v-if="section.items" class="mt-2 list-disc space-y-2 pl-5 text-stone-800">
                    <li v-for="item in section.items" :key="item">{{ item }}</li>
                </ul>
            </section>
        </div>

        <AppFooter />
    </main>
</template>
