import { ApiError, apiRequest } from '@/lib/api';
import { clampDilate, isMaskColor, isMaskStyle, type MaskColor, type MaskResult, type MaskStyle } from '@/lib/mask';
import { cancelRun, PollAbortedError, pollRun, startRun } from '@/lib/polling';
import { isTerminal, type Run } from '@/types/runs';
import { defineStore } from 'pinia';
import { computed, ref, shallowRef } from 'vue';

const COLOR_KEY = 'menimpa.mask.color';
const STYLE_KEY = 'menimpa.mask.style';

function readLocal(key: string): string | null {
    try {
        return window.localStorage.getItem(key);
    } catch {
        return null;
    }
}

function writeLocal(key: string, value: string): void {
    try {
        window.localStorage.setItem(key, value);
    } catch {
        // penyimpanan lokal diblokir: pilihan hanya berlaku di sesi ini
    }
}

/**
 * Pratinjau masker teks (T-15): run `mask` untuk area terpilih, ditampilkan sebagai lapisan di kanvas.
 * Hanya permintaan terbaru yang berlaku; run sebelumnya dibatalkan. Pelebaran disimpan sebagai pengaturan
 * (`PATCH /settings`), warna & gaya lapisan disimpan di browser.
 */
export const useMask = defineStore('mask', () => {
    const projectId = ref('');
    const visible = ref(false);
    const dilate = ref(3);
    const color = ref<MaskColor>('red');
    const style = ref<MaskStyle>('fill');
    const run = shallowRef<Run<MaskResult> | null>(null);
    const result = shallowRef<MaskResult | null>(null);
    const error = ref<string | null>(null);
    const settingsError = ref(false);
    /** Permintaan baru sedang menunggu jeda (debounce) sebelum run dibuat. */
    const pending = ref(false);
    let controller: AbortController | null = null;
    let ticket = 0;

    const building = computed(() => pending.value || (run.value !== null && !isTerminal(run.value.status)));
    const lowConfidence = computed(() => result.value?.regions.filter((r) => r.low_confidence) ?? []);

    function init(id: string, initialDilate: number): void {
        stop();
        projectId.value = id;
        dilate.value = clampDilate(initialDilate);
        visible.value = false;
        run.value = null;
        result.value = null;
        error.value = null;
        settingsError.value = false;
        pending.value = false;
        const savedColor = readLocal(COLOR_KEY);
        const savedStyle = readLocal(STYLE_KEY);
        color.value = isMaskColor(savedColor) ? savedColor : 'red';
        style.value = isMaskStyle(savedStyle) ? savedStyle : 'fill';
    }

    /** Hentikan pemantauan & batalkan run yang masih berjalan (hasilnya tidak lagi dibutuhkan). */
    function stop(): void {
        ticket++;
        controller?.abort();
        controller = null;
        const previous = run.value;
        if (previous && !isTerminal(previous.status)) {
            void cancelRun(previous.id).catch(() => undefined);
        }
    }

    /** Buat masker untuk area terpilih; tanpa area (atau lapisan tersembunyi) pratinjau dikosongkan. */
    async function build(regionIds: readonly number[]): Promise<void> {
        stop();
        pending.value = false;
        const mine = ticket;
        error.value = null;
        if (!visible.value || regionIds.length === 0) {
            run.value = null;
            result.value = null;
            return;
        }
        const own = new AbortController();
        controller = own;
        try {
            const started = await startRun<MaskResult>(projectId.value, 'mask', {
                region_ids: [...regionIds],
                dilate: dilate.value,
            });
            if (mine !== ticket) {
                void cancelRun(started.id).catch(() => undefined);
                return;
            }
            run.value = started;
            const final = await pollRun<MaskResult>(started.id, {
                signal: own.signal,
                onUpdate: (value) => (run.value = value),
            });
            if (mine !== ticket) return;
            run.value = final;
            if (final.status === 'done' && final.result) {
                result.value = final.result;
            } else if (final.status === 'failed') {
                result.value = null;
                error.value = final.error?.message ?? null;
            }
        } catch (e) {
            if (!(e instanceof PollAbortedError) && mine === ticket) {
                error.value = e instanceof ApiError ? e.message : null;
            }
        } finally {
            if (controller === own) controller = null;
        }
    }

    /** Tandai bahwa pratinjau akan dibuat ulang (dipanggil saat jeda debounce dimulai). */
    function schedule(): void {
        pending.value = true;
    }

    function setVisible(on: boolean): void {
        visible.value = on;
    }

    /** Ubah pelebaran (px) dan simpan sebagai pengaturan; gagal simpan tidak menghalangi pratinjau. */
    async function setDilate(value: number): Promise<void> {
        const next = clampDilate(value);
        if (next === dilate.value) return;
        dilate.value = next;
        settingsError.value = false;
        try {
            await apiRequest('PATCH', '/api/v1/settings', { mask_dilate: next });
        } catch {
            settingsError.value = true;
        }
    }

    function setColor(value: MaskColor): void {
        color.value = value;
        writeLocal(COLOR_KEY, value);
    }

    function setStyle(value: MaskStyle): void {
        style.value = value;
        writeLocal(STYLE_KEY, value);
    }

    return {
        projectId,
        visible,
        dilate,
        color,
        style,
        run,
        result,
        error,
        settingsError,
        pending,
        building,
        lowConfidence,
        init,
        stop,
        build,
        schedule,
        setVisible,
        setDilate,
        setColor,
        setStyle,
    };
});
