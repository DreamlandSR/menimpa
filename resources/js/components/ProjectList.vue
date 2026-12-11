<script setup lang="ts">
import ConfirmDialog from '@/components/ConfirmDialog.vue';
import RemainingTime from '@/components/RemainingTime.vue';
import { ApiError, apiRequest } from '@/lib/api';
import { fill, formatDate } from '@/lib/format';
import type { ProjectStrings, ProjectSummary } from '@/types/projects';
import { Link, router } from '@inertiajs/vue3';
import { computed, ref } from 'vue';

const props = defineProps<{
    projects: { active: ProjectSummary[]; saved: ProjectSummary[] };
    strings: ProjectStrings;
}>();

const pending = ref<ProjectSummary | null>(null);
const busy = ref(false);
const message = ref<string | null>(null);
const error = ref<string | null>(null);

const groups = computed(() =>
    [
        {
            key: 'active',
            heading: props.strings.list.active_heading,
            hint: props.strings.list.active_hint,
            items: props.projects.active,
        },
        { key: 'saved', heading: props.strings.list.saved_heading, hint: null, items: props.projects.saved },
    ].filter((g) => g.items.length > 0),
);

async function confirmDelete(): Promise<void> {
    if (!pending.value) {
        return;
    }
    busy.value = true;
    error.value = null;
    try {
        await apiRequest('DELETE', `/api/v1/projects/${pending.value.id}`);
        message.value = props.strings.delete.deleted;
        pending.value = null;
        router.reload({ only: ['projects'] });
    } catch (e) {
        error.value = e instanceof ApiError ? e.message : props.strings.failed;
        pending.value = null;
    } finally {
        busy.value = false;
    }
}
</script>

<template>
    <div class="space-y-6">
        <p role="status" class="sr-only" data-testid="list-status">{{ message ?? '' }}</p>
        <p v-if="error" role="alert" class="font-medium text-red-800">{{ error }}</p>

        <section
            v-for="group in groups"
            :key="group.key"
            :aria-labelledby="`daftar-${group.key}`"
            :data-testid="`list-${group.key}`"
        >
            <h2 :id="`daftar-${group.key}`" class="text-lg font-semibold text-stone-900">{{ group.heading }}</h2>
            <p v-if="group.hint" class="text-sm text-stone-600">{{ group.hint }}</p>
            <ul class="mt-3 space-y-3">
                <li
                    v-for="project in group.items"
                    :key="project.id"
                    class="flex items-center gap-3 rounded-lg border border-stone-300 bg-white p-3"
                >
                    <img
                        v-if="project.originalUrl"
                        :src="project.originalUrl"
                        :alt="fill(strings.list.thumbnail_alt, { width: project.width, height: project.height })"
                        loading="lazy"
                        class="size-16 shrink-0 rounded border border-stone-200 bg-stone-100 object-cover"
                    />
                    <div class="min-w-0 flex-1 text-sm">
                        <p class="font-medium text-stone-900">
                            {{ fill(strings.list.size, { width: project.width, height: project.height }) }}
                        </p>
                        <p class="text-stone-600">
                            <template v-if="project.savedAt">
                                {{ fill(strings.list.saved_on, { date: formatDate(project.savedAt) }) }}
                            </template>
                            <RemainingTime v-else :expires-at="project.expiresAt" :strings="strings.remaining" />
                        </p>
                    </div>
                    <div class="flex shrink-0 flex-col gap-2 sm:flex-row">
                        <Link
                            :href="project.editorUrl"
                            class="rounded-md bg-orange-700 px-3 py-2 text-center text-sm font-semibold text-white hover:bg-orange-800 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-orange-700"
                        >
                            {{ strings.list.open }}
                        </Link>
                        <button
                            type="button"
                            class="rounded-md border border-red-700 px-3 py-2 text-sm font-medium text-red-800 hover:bg-red-50 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-red-700"
                            :data-testid="`delete-${project.id}`"
                            @click="pending = project"
                        >
                            {{ strings.list.delete }}
                        </button>
                    </div>
                </li>
            </ul>
        </section>

        <ConfirmDialog
            :open="pending !== null"
            :title="strings.delete.dialog_title"
            :confirm-label="strings.delete.confirm"
            :cancel-label="strings.delete.cancel"
            :busy="busy"
            danger
            @confirm="confirmDelete"
            @cancel="pending = null"
        >
            <p class="text-stone-700">{{ strings.delete.dialog_body }}</p>
        </ConfirmDialog>
    </div>
</template>
