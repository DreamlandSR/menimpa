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
 * Area yang tampil untuk sakelar Baris/Kata.
 * - Baris: blok gabungan + baris/area manual yang tidak tergabung dalam blok.
 * - Kata: kata; baris tanpa kata (OCR tak bisa memecahnya, area manual, baris yang titiknya diubah) tampil
 *   utuh, termasuk yang berada di dalam blok. Blok tidak tampil.
 */
export function visibleRegions(regions: readonly TextRegion[], granularity: Granularity): TextRegion[] {
    const hasWords = new Set(
        regions.filter((r) => r.granularity === 'word' && r.parent_id !== null).map((r) => r.parent_id),
    );
    return regions.filter((r) => {
        if (granularity === 'line') {
            return r.granularity === 'block' || (r.granularity === 'line' && r.parent_id === null);
        }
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
 * Pertahankan pilihan saat sakelar Baris/Kata diganti: blok/baris → kata-katanya (atau baris utuhnya),
 * kata/baris anggota blok → baris atau blok yang tampil. Id yang tidak tampil pada mode baru dibuang.
 */
export function mapSelection(regions: readonly TextRegion[], selected: readonly number[], to: Granularity): number[] {
    const byId = new Map(regions.map((r) => [r.id, r]));
    const visible = new Set(visibleRegions(regions, to).map((r) => r.id));
    const out = new Set<number>();
    const descend = (id: number): void => {
        if (visible.has(id)) {
            out.add(id);
            return;
        }
        regions.filter((r) => r.parent_id === id).forEach((r) => descend(r.id));
    };
    for (const id of selected) {
        if (!byId.has(id)) continue;
        if (to === 'word') {
            descend(id);
            continue;
        }
        // naik ke leluhur pertama yang tampil (kata → baris → blok)
        let current = byId.get(id);
        while (current && !visible.has(current.id)) {
            current = current.parent_id === null ? undefined : byId.get(current.parent_id);
        }
        if (current) out.add(current.id);
    }
    return [...out];
}

/** Area yang dapat diubah titik/teksnya dan digabung: bukan kata. */
export function isEditable(region: TextRegion | undefined): region is TextRegion {
    return region !== undefined && region.granularity !== 'word';
}

/** Persegi panjang dari dua titik seret (urutan tl, tr, br, bl), dijepit ke batas gambar. */
export function rectFromDrag(a: Point, b: Point, image: { width: number; height: number }): Point[] {
    const clamp = (v: number, max: number) => Math.round(Math.min(Math.max(v, 0), max) * 10) / 10;
    const x1 = clamp(Math.min(a[0], b[0]), image.width);
    const x2 = clamp(Math.max(a[0], b[0]), image.width);
    const y1 = clamp(Math.min(a[1], b[1]), image.height);
    const y2 = clamp(Math.max(a[1], b[1]), image.height);
    return [
        [x1, y1],
        [x2, y1],
        [x2, y2],
        [x1, y2],
    ];
}

/** Kotak bawaan "Tambah di tengah": 30 % × 10 % gambar (min. 40 × 16 px) di tengah tampilan. */
export function defaultRect(center: Point, image: { width: number; height: number }): Point[] {
    const w = Math.min(image.width, Math.max(40, Math.round(image.width * 0.3)));
    const h = Math.min(image.height, Math.max(16, Math.round(image.height * 0.1)));
    const x = Math.min(Math.max(center[0] - w / 2, 0), image.width - w);
    const y = Math.min(Math.max(center[1] - h / 2, 0), image.height - h);
    return rectFromDrag([x, y], [x + w, y + h], image);
}

/** Luas poligon (rumus shoelace, nilai mutlak). */
export function polygonArea(polygon: readonly Point[]): number {
    let sum = 0;
    polygon.forEach((p, i) => {
        const q = polygon[(i + 1) % polygon.length]!;
        sum += p[0] * q[1] - q[0] * p[1];
    });
    return Math.abs(sum) / 2;
}

/** Titik pusat poligon (untuk urutan & pengumuman). */
export function polygonCenter(polygon: readonly Point[]): Point {
    const n = polygon.length || 1;
    return [polygon.reduce((s, p) => s + p[0], 0) / n, polygon.reduce((s, p) => s + p[1], 0) / n];
}
