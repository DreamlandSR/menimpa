<script setup lang="ts">
import AppFooter from '@/components/AppFooter.vue';
import { ApiError, apiRequest } from '@/lib/api';
import { fill, formatBytes, formatTime } from '@/lib/format';
import type { StatusReport, StatusStrings } from '@/types/status';
import { Head, Link } from '@inertiajs/vue3';
import { computed, ref } from 'vue';

const props = defineProps<{ report: StatusReport; strings: StatusStrings }>();

type Level = 'ok' | 'warning' | 'error';

const report = ref<StatusReport>(props.report);
const refreshing = ref(false);
const announcement = ref('');
const error = ref<string | null>(null);

async function refresh(): Promise<void> {
    refreshing.value = true;
    error.value = null;
    announcement.value = '';
    try {
        const result = await apiRequest<StatusReport>('GET', '/api/v1/status');
        if (result) {
            report.value = result;
            announcement.value = fill(props.strings.refreshed, { time: formatTime(result.checked_at) });
        }
    } catch (e) {
        error.value = e instanceof ApiError && e.status !== 0 ? e.message : props.strings.refresh_failed;
    } finally {
        refreshing.value = false;
    }
}

const vision = computed(() => report.value.vision);
const visionOnline = computed(() => (vision.value.reachable ? vision.value : null));

const visionLevel = computed<Level>(() => {
    if (!visionOnline.value) return 'error';
    return visionOnline.value.token_ok ? 'ok' : 'error';
});
const visionText = computed(() => {
    const v = vision.value;
    if (!v.reachable) {
        return props.strings.vision.unreachable[v.error] ?? props.strings.vision.unreachable.default;
    }
    return fill(props.strings.vision.reachable, { ms: v.latency_ms });
});

const modelsLevel = computed<Level>(() => {
    const v = visionOnline.value;
    if (!v) return 'error';
    return v.models_ready ? 'ok' : 'warning';
});

const providerLevel = computed<Level>(() => {
    const v = visionOnline.value;
    if (!v) return 'error';
    if (v.provider.available.length === 0) return 'error';
    const wanted = v.provider.configured === 'directml' ? 'DmlExecutionProvider' : 'CPUExecutionProvider';
    return v.provider.active.includes(wanted) ? 'ok' : 'warning';
});

const queue = computed(() => report.value.queue);
const queueLevel = computed<Level>(() => {
    if (queue.value.jobs?.stalled) return 'error';
    return queue.value.runs.failed_24h > 0 || (queue.value.failed_jobs ?? 0) > 0 ? 'warning' : 'ok';
});

interface Row {
    label: string;
    value: string | number;
    testid?: string;
}

const queueRows = computed<Row[]>(() => {
    const q = queue.value;
    const t = props.strings.queue;
    const none = props.strings.none;
    const rows: Row[] = [{ label: t.driver, value: q.connection }];
    if (q.jobs) {
        rows.push(
            { label: t.pending, value: q.jobs.pending, testid: 'queue-pending' },
            { label: t.reserved, value: q.jobs.reserved },
            {
                label: t.oldest,
                value:
                    q.jobs.oldest_pending_seconds === null
                        ? none
                        : fill(t.seconds, { n: q.jobs.oldest_pending_seconds }),
            },
        );
    }
    const last = q.last_run;
    rows.push(
        { label: t.failed_jobs, value: q.failed_jobs ?? none, testid: 'queue-failed' },
        { label: t.runs_active, value: `${q.runs.running} / ${q.runs.queued}` },
        { label: t.runs_failed, value: q.runs.failed_24h },
        { label: t.runs_done, value: q.runs.done_24h },
        {
            label: t.last_run,
            testid: 'queue-last-run',
            value:
                last && last.finished_at
                    ? fill(t.last_run_value, {
                          type: props.strings.run_types[last.type] ?? last.type,
                          ms: last.total_ms ?? none,
                          time: formatTime(last.finished_at),
                      })
                    : none,
        },
    );
    return rows;
});

const php = computed(() => report.value.php);
const phpLevel = computed<Level>(() => (!php.value.upload_ok ? 'error' : php.value.opcache ? 'ok' : 'warning'));

function levelText(level: Level): string {
    return props.strings[level];
}

const badgeClass: Record<Level, string> = {
    ok: 'border-green-700 bg-green-50 text-green-900',
    warning: 'border-amber-700 bg-amber-50 text-amber-900',
    error: 'border-red-700 bg-red-50 text-red-900',
};
const badgeIcon: Record<Level, string> = { ok: '✓', warning: '!', error: '✕' };

function yesNo(value: boolean): string {
    return value ? props.strings.yes : props.strings.no;
}
function list(values: string[]): string {
    return values.length > 0 ? values.join(', ') : props.strings.none;
}
</script>

<template>
    <Head :title="strings.title" />
    <main class="mx-auto max-w-3xl px-4 py-8">
        <header class="flex flex-wrap items-center justify-between gap-3">
            <h1 class="text-2xl font-bold text-stone-900">{{ strings.title }}</h1>
            <Link
                href="/"
                class="rounded font-medium text-orange-800 underline underline-offset-2 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-orange-700"
            >
                {{ strings.back_home }}
            </Link>
        </header>
        <p class="mt-2 text-stone-700">{{ strings.intro }}</p>

        <div class="mt-4 flex flex-wrap items-center gap-3">
            <button
                type="button"
                class="w-full rounded-md border border-stone-500 px-4 py-2.5 font-medium hover:bg-stone-100 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-orange-700 disabled:cursor-wait disabled:opacity-70 sm:w-auto"
                :disabled="refreshing"
                :aria-busy="refreshing"
                data-testid="status-refresh"
                @click="refresh"
            >
                {{ refreshing ? strings.refreshing : strings.refresh }}
            </button>
            <span class="text-sm text-stone-700" data-testid="status-checked-at">
                {{ fill(strings.checked_at, { time: formatTime(report.checked_at) }) }}
            </span>
        </div>
        <p role="status" aria-live="polite" class="mt-2 min-h-6 text-stone-700" data-testid="status-announcement">
            {{ announcement }}
        </p>
        <p v-if="error" role="alert" class="font-medium text-red-800">{{ error }}</p>

        <!-- Vision -->
        <section
            aria-labelledby="st-vision"
            class="mt-4 rounded-lg border border-stone-300 bg-white p-4 sm:p-6"
            data-testid="status-vision"
        >
            <div class="flex flex-wrap items-center justify-between gap-2">
                <h2 id="st-vision" class="text-lg font-semibold text-stone-900">{{ strings.vision.heading }}</h2>
                <span
                    class="rounded border px-2 py-0.5 text-sm font-medium"
                    :class="badgeClass[visionLevel]"
                    data-testid="badge"
                >
                    <span aria-hidden="true">{{ badgeIcon[visionLevel] }}</span> {{ levelText(visionLevel) }}
                </span>
            </div>
            <p class="mt-2 text-stone-700">{{ visionText }}</p>
            <p v-if="visionOnline && !visionOnline.token_ok" class="mt-2 font-medium text-red-800">
                {{ strings.vision.token_bad }}
            </p>
            <dl v-if="visionOnline" class="mt-3 grid grid-cols-[auto_1fr] gap-x-4 gap-y-1 text-sm">
                <dt class="text-stone-600">{{ strings.vision.version }}</dt>
                <dd class="text-stone-900">{{ visionOnline.version }}</dd>
                <dt class="text-stone-600">{{ strings.vision.python }}</dt>
                <dd class="text-stone-900">{{ visionOnline.python }}</dd>
            </dl>
        </section>

        <!-- Model -->
        <section
            aria-labelledby="st-models"
            class="mt-4 rounded-lg border border-stone-300 bg-white p-4 sm:p-6"
            data-testid="status-models"
        >
            <div class="flex flex-wrap items-center justify-between gap-2">
                <h2 id="st-models" class="text-lg font-semibold text-stone-900">{{ strings.models.heading }}</h2>
                <span
                    class="rounded border px-2 py-0.5 text-sm font-medium"
                    :class="badgeClass[modelsLevel]"
                    data-testid="badge"
                >
                    <span aria-hidden="true">{{ badgeIcon[modelsLevel] }}</span> {{ levelText(modelsLevel) }}
                </span>
            </div>
            <template v-if="visionOnline">
                <p class="mt-2 text-stone-700">
                    {{
                        visionOnline.models.length === 0
                            ? strings.models.empty
                            : visionOnline.models_ready
                              ? strings.models.ready
                              : strings.models.not_ready
                    }}
                </p>
                <ul v-if="visionOnline.models.length > 0" class="mt-3 divide-y divide-stone-200 text-sm">
                    <li
                        v-for="model in visionOnline.models"
                        :key="model.name"
                        class="flex flex-wrap justify-between gap-x-4 py-2"
                    >
                        <span class="font-medium break-all text-stone-900">
                            {{ model.name }}
                            <span v-if="model.optional" class="font-normal text-stone-600">{{
                                strings.models.optional
                            }}</span>
                        </span>
                        <span class="text-stone-700">
                            {{ strings.models.states[model.state] ?? strings.models.states.unknown }}
                            · {{ strings.models.loaded }}: {{ yesNo(model.loaded) }}
                        </span>
                    </li>
                </ul>
            </template>
            <p v-else class="mt-2 text-stone-700">{{ strings.none }}</p>
        </section>

        <!-- Provider ONNX -->
        <section
            aria-labelledby="st-provider"
            class="mt-4 rounded-lg border border-stone-300 bg-white p-4 sm:p-6"
            data-testid="status-provider"
        >
            <div class="flex flex-wrap items-center justify-between gap-2">
                <h2 id="st-provider" class="text-lg font-semibold text-stone-900">{{ strings.provider.heading }}</h2>
                <span
                    class="rounded border px-2 py-0.5 text-sm font-medium"
                    :class="badgeClass[providerLevel]"
                    data-testid="badge"
                >
                    <span aria-hidden="true">{{ badgeIcon[providerLevel] }}</span> {{ levelText(providerLevel) }}
                </span>
            </div>
            <template v-if="visionOnline">
                <p v-if="visionOnline.provider.available.length === 0" class="mt-2 text-stone-700">
                    {{ strings.provider.missing }}
                </p>
                <p v-else-if="providerLevel === 'warning'" class="mt-2 text-stone-700">
                    {{ strings.provider.fallback }}
                </p>
                <dl class="mt-3 grid grid-cols-1 gap-y-1 text-sm sm:grid-cols-[auto_1fr] sm:gap-x-4">
                    <dt class="text-stone-600">{{ strings.provider.configured }}</dt>
                    <dd class="text-stone-900">{{ visionOnline.provider.configured }}</dd>
                    <dt class="text-stone-600">{{ strings.provider.active }}</dt>
                    <dd class="break-all text-stone-900">{{ list(visionOnline.provider.active) }}</dd>
                    <dt class="text-stone-600">{{ strings.provider.available }}</dt>
                    <dd class="break-all text-stone-900">{{ list(visionOnline.provider.available) }}</dd>
                </dl>
            </template>
            <p v-else class="mt-2 text-stone-700">{{ strings.none }}</p>
        </section>

        <!-- Antrean -->
        <section
            aria-labelledby="st-queue"
            class="mt-4 rounded-lg border border-stone-300 bg-white p-4 sm:p-6"
            data-testid="status-queue"
        >
            <div class="flex flex-wrap items-center justify-between gap-2">
                <h2 id="st-queue" class="text-lg font-semibold text-stone-900">{{ strings.queue.heading }}</h2>
                <span
                    class="rounded border px-2 py-0.5 text-sm font-medium"
                    :class="badgeClass[queueLevel]"
                    data-testid="badge"
                >
                    <span aria-hidden="true">{{ badgeIcon[queueLevel] }}</span> {{ levelText(queueLevel) }}
                </span>
            </div>
            <p v-if="queue.jobs?.stalled" class="mt-2 font-medium text-red-800" data-testid="queue-stalled">
                {{ fill(strings.queue.stalled, { n: queue.jobs.stalled_after_seconds }) }}
            </p>
            <p v-if="!queue.jobs" class="mt-2 text-stone-700">{{ strings.queue.not_database }}</p>
            <dl class="mt-3 divide-y divide-stone-100 text-sm">
                <div v-for="row in queueRows" :key="row.label" class="flex flex-wrap justify-between gap-x-4 py-1">
                    <dt class="text-stone-600">{{ row.label }}</dt>
                    <dd class="text-stone-900" :data-testid="row.testid">{{ row.value }}</dd>
                </div>
            </dl>
        </section>

        <!-- PHP -->
        <section
            aria-labelledby="st-php"
            class="mt-4 rounded-lg border border-stone-300 bg-white p-4 sm:p-6"
            data-testid="status-php"
        >
            <div class="flex flex-wrap items-center justify-between gap-2">
                <h2 id="st-php" class="text-lg font-semibold text-stone-900">{{ strings.php.heading }}</h2>
                <span
                    class="rounded border px-2 py-0.5 text-sm font-medium"
                    :class="badgeClass[phpLevel]"
                    data-testid="badge"
                >
                    <span aria-hidden="true">{{ badgeIcon[phpLevel] }}</span> {{ levelText(phpLevel) }}
                </span>
            </div>
            <p v-if="!php.upload_ok" class="mt-2 font-medium text-red-800" data-testid="php-upload-low">
                {{ fill(strings.php.upload_low, { mb: formatBytes(php.required_bytes) }) }}
            </p>
            <p v-if="!php.opcache" class="mt-2 text-stone-700">{{ strings.php.opcache_off }}</p>
            <dl class="mt-3 grid grid-cols-1 gap-y-1 text-sm sm:grid-cols-[auto_1fr] sm:gap-x-4">
                <dt class="text-stone-600">{{ strings.php.version }}</dt>
                <dd class="text-stone-900">{{ php.version }}</dd>
                <dt class="text-stone-600">{{ strings.php.upload }}</dt>
                <dd class="text-stone-900" data-testid="php-upload">
                    {{ php.upload_max_filesize }} / {{ php.post_max_size }}
                </dd>
                <dt class="text-stone-600">{{ strings.php.opcache }}</dt>
                <dd class="text-stone-900">{{ yesNo(php.opcache) }}</dd>
            </dl>
        </section>

        <!-- 9router -->
        <section
            aria-labelledby="st-ai"
            class="mt-4 rounded-lg border border-stone-300 bg-white p-4 sm:p-6"
            data-testid="status-ai"
        >
            <h2 id="st-ai" class="text-lg font-semibold text-stone-900">{{ strings.ninerouter.heading }}</h2>
            <p class="mt-2 text-stone-700">
                {{ report.ninerouter.enabled ? strings.ninerouter.enabled : strings.ninerouter.disabled }}
            </p>
        </section>

        <AppFooter />
    </main>
</template>
