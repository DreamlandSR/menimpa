export const FONT_CATEGORIES = ['sans', 'serif', 'display', 'handwriting', 'mono'] as const;
export type FontCategory = (typeof FONT_CATEGORIES)[number];

/** Font dari pustaka bundel (GET /api/v1/fonts, props halaman Pustaka font). */
export interface FontInfo {
    id: string;
    family: string;
    style: string;
    weight: number;
    italic: boolean;
    axes: Record<string, [number, number]> | null;
    category: FontCategory;
    latin_ext: boolean;
    license: string;
    version: string | null;
    designer: string | null;
    source_url: string;
    alias_of: string[];
    url: string;
}

export type FontAliases = Record<string, string[]>;

export interface FontsStrings {
    title: string;
    intro: string;
    search: string;
    search_placeholder: string;
    category: string;
    categories: Record<'all' | FontCategory, string>;
    preview: string;
    preview_default: string;
    results: string;
    empty: string;
    not_synced: string;
    list_label: string;
    selected: string;
    loading: string;
    load_failed: string;
    no_latin_ext: string;
    variable: string;
    aliases: { heading: string; body: string; popular: string; equivalent: string };
    details: Record<
        'family' | 'style' | 'weight' | 'category' | 'license' | 'version' | 'designer' | 'source' | 'alias_of',
        string
    >;
    licenses_note: string;
    back_home: string;
}
