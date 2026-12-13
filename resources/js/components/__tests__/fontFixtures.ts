import type { FontInfo, FontsStrings } from '@/types/fonts';

export const fontsStrings: FontsStrings = {
    title: 'Pustaka font',
    intro: 'Semua font berlisensi bebas.',
    search: 'Cari font',
    search_placeholder: 'Nama font',
    category: 'Kategori',
    categories: {
        all: 'Semua',
        sans: 'Sans serif',
        serif: 'Serif',
        display: 'Display & meme',
        handwriting: 'Tulisan tangan',
        mono: 'Monospace',
    },
    preview: 'Teks pratinjau',
    preview_default: 'SAAT KAMU SADAR',
    results: ':count font',
    empty: 'Tidak ada font yang cocok.',
    not_synced: 'Jalankan php artisan menimpa:fonts-sync.',
    list_label: 'Daftar font',
    selected: 'Font terpilih',
    loading: 'Memuat font…',
    load_failed: 'Font gagal dimuat.',
    no_latin_ext: 'Tanpa huruf beraksen.',
    variable: 'Font variabel: tebal :min–:max',
    aliases: {
        heading: 'Padanan font populer',
        body: 'Padanan bebas.',
        popular: 'Font populer',
        equivalent: 'Padanan',
    },
    details: {
        family: 'Keluarga',
        style: 'Gaya',
        weight: 'Tebal',
        category: 'Kategori',
        license: 'Lisensi',
        version: 'Versi',
        designer: 'Perancang',
        source: 'Sumber',
        alias_of: 'Padanan untuk',
    },
    licenses_note: 'Lihat fonts/LICENSES.md.',
    back_home: 'Kembali ke beranda',
};

export function makeFont(over: Partial<FontInfo> & Pick<FontInfo, 'id' | 'family'>): FontInfo {
    return {
        style: 'Regular',
        weight: 400,
        italic: false,
        axes: null,
        category: 'sans',
        latin_ext: true,
        license: 'OFL-1.1',
        version: '1.000',
        designer: 'Perancang',
        source_url: 'https://github.com/google/fonts',
        alias_of: [],
        url: `/api/v1/fonts/${over.id}/file?v=abc`,
        ...over,
    };
}

export const sampleFonts: FontInfo[] = [
    makeFont({ id: 'anton-regular', family: 'Anton', category: 'display', alias_of: ['Impact'] }),
    makeFont({
        id: 'oswald-regular',
        family: 'Oswald',
        category: 'display',
        alias_of: ['Impact'],
        axes: { wght: [200, 700] },
    }),
    makeFont({
        id: 'tinos-regular',
        family: 'Tinos',
        category: 'serif',
        license: 'Apache-2.0',
        alias_of: ['Times New Roman'],
    }),
    makeFont({
        id: 'tinos-bold-italic',
        family: 'Tinos',
        style: 'Bold Italic',
        weight: 700,
        italic: true,
        category: 'serif',
    }),
    makeFont({
        id: 'comic-neue-regular',
        family: 'Comic Neue',
        category: 'handwriting',
        alias_of: ['Comic Sans MS'],
        latin_ext: false,
    }),
];
