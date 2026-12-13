import { assetUrl, primeImage } from '@/composables/useImageCache';
import type { EditorDocument } from '@/types/document';
import type { Run } from '@/types/runs';

/** Metode hapus per area (T-16): Otomatis = cepat dulu lalu LaMa; Cepat saja = OpenCV; Warna rata = satu warna. */
export const ERASE_METHODS = ['auto', 'cv', 'flat'] as const;
export type EraseMethod = (typeof ERASE_METHODS)[number];

export function isEraseMethod(value: unknown): value is EraseMethod {
    return typeof value === 'string' && (ERASE_METHODS as readonly string[]).includes(value);
}

/** Hasil run `erase` (App\Runs\Handlers\EraseRegions). */
export type EraseResult = {
    revision: number | null;
    patches: number;
    regions: { id: number; method: EraseMethod }[];
    detected_lines: number | null;
    refine_run_ids: string[];
};

/** Hasil run `erase_mask` / Hapus ulang (App\Runs\Handlers\EraseMask, T-17). */
export type EraseMaskResult = {
    revision: number | null;
    patches: number;
    restores: number;
    changed: { added: number; removed: number } | null;
    refine_run_ids: string[];
};

/** Hasil run `refine` (App\Runs\Handlers\RefineInpaint); superseded → `{reason}`. */
export type RefineResult = {
    revision?: number;
    patches?: number;
    replaced?: number;
    reason?: string;
};

/** Props `erasing` editor (EditorController::erasing). */
export interface ErasingState {
    erase_run: Run<EraseResult> | null;
    erase_mask_run?: Run<EraseMaskResult> | null;
    refine_runs: Run<RefineResult>[];
}

const HEX = /^#[0-9a-f]{6}$/i;

/** Params run `erase` untuk area terpilih; warna hanya dikirim untuk Warna rata dengan warna pilihan. */
export function eraseParams(
    ids: readonly number[],
    methodOf: (id: number) => EraseMethod,
    flatColor: string | null,
): { regions: { id: number; method: EraseMethod; color?: string }[] } {
    const color = flatColor !== null && HEX.test(flatColor) ? flatColor.toLowerCase() : null;
    return {
        regions: ids.map((id) => {
            const method = methodOf(id);
            return method === 'flat' && color !== null ? { id, method, color } : { id, method };
        }),
    };
}

/** Params Hapus ulang (run `erase_mask`). */
export function eraseMaskParams(method: EraseMethod, flatColor: string | null): Record<string, unknown> {
    const color = flatColor !== null && HEX.test(flatColor) ? flatColor.toLowerCase() : null;
    return method === 'flat' && color !== null ? { method, color } : { method };
}

/** Params "Hapus semua teks". */
export function eraseAllParams(method: EraseMethod, flatColor: string | null): Record<string, unknown> {
    const color = flatColor !== null && HEX.test(flatColor) ? flatColor.toLowerCase() : null;
    return method === 'flat' && color !== null ? { all: true, method, color } : { all: true, method };
}

/**
 * Muat gambar patch dokumen ke cache browser (aset imutabel) sebelum dokumen dipakai kanvas, agar penggantian
 * patch cepat → LaMa tidak sempat memperlihatkan teks asli. Tidak pernah gagal; berhenti menunggu setelah
 * `timeoutMs`.
 */
export function preloadPatches(document: EditorDocument, timeoutMs = 5000): Promise<void> {
    const loads = document.patches.map(
        (patch) =>
            new Promise<void>((resolve) => {
                const url = assetUrl(patch.assetId);
                const image = new Image();
                image.onload = () => {
                    primeImage(url, image);
                    resolve();
                };
                image.onerror = () => resolve();
                image.src = url;
            }),
    );
    return Promise.race([
        Promise.all(loads).then(() => undefined),
        new Promise<void>((resolve) => setTimeout(resolve, timeoutMs)),
    ]);
}
