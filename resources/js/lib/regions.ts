/**
 * Area teks (T-13): penyaringan Baris/Kata dan aturan pilihan. Fungsi murni agar mudah diuji.
 */

export type Point = [number, number];
export type Granularity = 'line' | 'word';

/** App\Services\Projects\TextRegions::list() */
export interface TextRegion {
    id: number;
    source: 'ocr' | 'manual';
    granularity: 'line' | 'word' | 'block';
    parent_id: number | null;
    polygon: Point[];
    text: string | null;
    score: number | null;
}

/**
 * Area yang tampil untuk sakelar Baris/Kata. Mode Kata memakai kata bila baris punya kata; baris tanpa
 * kata (OCR tak bisa memecahnya) tetap tampil utuh. Area manual & blok selalu tampil.
 */
export function visibleRegions(regions: readonly TextRegion[], granularity: Granularity): TextRegion[] {
    const hasWords = new Set(
        regions.filter((r) => r.granularity === 'word' && r.parent_id !== null).map((r) => r.parent_id),
    );
    return regions.filter((r) => {
        if (r.source === 'manual' || r.granularity === 'block') return true;
        if (granularity === 'line') return r.granularity === 'line';
        return r.granularity === 'word' || (r.granularity === 'line' && !hasWords.has(r.id));
    });
}

/** Klik biasa = pilih satu (klik lagi pada satu-satunya pilihan = lepas); Shift/Ctrl/⌘ = tambah/lepas. */
export function clickSelection(selected: readonly number[], id: number, additive: boolean): number[] {
    if (additive) {
        return selected.includes(id) ? selected.filter((s) => s !== id) : [...selected, id];
    }
    return selected.length === 1 && selected[0] === id ? [] : [id];
}

/**
 * Pertahankan pilihan saat sakelar Baris/Kata diganti: baris → kata-katanya, kata → barisnya.
 * Id yang tidak tampil pada mode baru dibuang.
 */
export function mapSelection(regions: readonly TextRegion[], selected: readonly number[], to: Granularity): number[] {
    const byId = new Map(regions.map((r) => [r.id, r]));
    const visible = new Set(visibleRegions(regions, to).map((r) => r.id));
    const out = new Set<number>();
    for (const id of selected) {
        const region = byId.get(id);
        if (!region) continue;
        if (visible.has(id)) {
            out.add(id);
        } else if (to === 'word' && region.granularity === 'line') {
            regions.filter((r) => r.parent_id === id && visible.has(r.id)).forEach((r) => out.add(r.id));
        } else if (to === 'line' && region.parent_id !== null && visible.has(region.parent_id)) {
            out.add(region.parent_id);
        }
    }
    return [...out];
}

/** Titik pusat poligon (untuk urutan & pengumuman). */
export function polygonCenter(polygon: readonly Point[]): Point {
    const n = polygon.length || 1;
    return [polygon.reduce((s, p) => s + p[0], 0) / n, polygon.reduce((s, p) => s + p[1], 0) / n];
}
