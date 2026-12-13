import type { FontCategory, FontInfo } from '@/types/fonts';

/** Nama keluarga CSS unik per berkas font, agar gaya/varian tidak saling menimpa di `document.fonts`. */
export function fontFaceName(font: Pick<FontInfo, 'id'>): string {
    return `menimpa-${font.id}`;
}

function normalize(text: string): string {
    return text.normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase().trim();
}

/** Saring font menurut kata kunci (nama keluarga, gaya, atau font populer yang dipadani) dan kategori. */
export function filterFonts(fonts: readonly FontInfo[], query: string, category: FontCategory | null): FontInfo[] {
    const terms = normalize(query).split(/\s+/).filter(Boolean);
    return fonts.filter((font) => {
        if (category !== null && font.category !== category) return false;
        if (terms.length === 0) return true;
        const haystack = normalize([font.family, font.style, ...font.alias_of].join(' '));
        return terms.every((term) => haystack.includes(term));
    });
}

/** Deskriptor `font-weight` FontFace: rentang untuk font variabel, angka tunggal untuk font statis. */
export function weightDescriptor(font: Pick<FontInfo, 'weight' | 'axes'>): string {
    const range = font.axes?.wght;
    return range ? `${Math.round(range[0])} ${Math.round(range[1])}` : String(font.weight);
}

const loaded = new Map<string, Promise<string>>();

/**
 * Muat font lewat FontFace sekali saja; mengembalikan nama keluarga CSS yang siap dipakai.
 * Gagal (mis. jaringan) → promise ditolak dan cache dibersihkan agar bisa dicoba lagi.
 */
export function loadFont(font: FontInfo): Promise<string> {
    const cached = loaded.get(font.id);
    if (cached) return cached;
    const name = fontFaceName(font);
    const promise = (async () => {
        if (typeof FontFace === 'undefined' || typeof document === 'undefined' || !document.fonts) {
            throw new Error('FontFace tidak didukung');
        }
        const face = new FontFace(name, `url(${JSON.stringify(font.url)})`, {
            weight: weightDescriptor(font),
            style: font.italic ? 'italic' : 'normal',
            display: 'swap',
        });
        await face.load();
        document.fonts.add(face);
        return name;
    })();
    loaded.set(font.id, promise);
    promise.catch(() => loaded.delete(font.id));
    return promise;
}

/** Hanya untuk test. */
export function resetFontCache(): void {
    loaded.clear();
}

/** Gaya CSS untuk menampilkan teks dengan font (setelah dimuat) atau font bawaan. */
export function fontStyle(font: FontInfo, ready: boolean): Record<string, string> {
    return {
        fontFamily: ready ? `"${fontFaceName(font)}", system-ui, sans-serif` : 'system-ui, sans-serif',
        fontStyle: font.italic ? 'italic' : 'normal',
        fontWeight: String(font.weight),
    };
}
