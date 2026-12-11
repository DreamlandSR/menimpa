/**
 * Dokumen editor (schemaVersion 1) — cermin `app/Domain/Document` (DocumentSchema + DocumentValidator).
 * Kesamaan nilai tetap & batas dijaga test kontrak terhadap `tests/fixtures/document/contract.json`.
 */

export const SCHEMA_VERSION = 1 as const;

export const PATCH_SOURCES = ['lama', 'cv', 'flat', 'ai'] as const;
export const RANK_SOURCES = ['local', 'ai'] as const;
export const ALIGNS = ['left', 'center', 'right'] as const;
export const FIT_MODES = ['auto', 'fixed'] as const;
export const LABEL_ANCHORS = ['tl', 'tr', 'bl', 'br'] as const;
/** Teks label dari daftar tetap (PRD Q6). */
export const LABEL_TEXT_KEYS = ['editan_parodi', 'parodi', 'edited'] as const;

export const DOCUMENT_LIMITS = {
    maxBytes: 512 * 1024,
    maxPatches: 500,
    maxTextLayers: 50,
    maxOverlays: 20,
    maxTextLength: 500,
    maxRegionsPerLayer: 50,
    maxFontCandidates: 10,
    maxCoordinate: 16384,
    label: {
        /** Tinggi label sebagai pecahan tinggi gambar. */
        minSize: 0.015,
        maxSize: 0.2,
        minPx: 10,
        minOpacity: 0.3,
        defaultSize: 0.02,
        defaultOpacity: 0.7,
    },
} as const;

export type PatchSource = (typeof PATCH_SOURCES)[number];
export type RankSource = (typeof RANK_SOURCES)[number];
export type TextAlign = (typeof ALIGNS)[number];
export type FitMode = (typeof FIT_MODES)[number];
export type LabelAnchor = (typeof LABEL_ANCHORS)[number];
export type LabelTextKey = (typeof LABEL_TEXT_KEYS)[number];

/** ULID 26 karakter, huruf kecil (Crockford base32), seperti yang disimpan Laravel. */
export type AssetId = string;
/** Warna `#RRGGBB` atau `#RRGGBBAA`. */
export type HexColor = string;
export type Point = [number, number];
export type Quad = [Point, Point, Point, Point];

export interface Patch {
    assetId: AssetId;
    x: number;
    y: number;
    source: PatchSource;
    maskAssetId: AssetId | null;
}

export interface Texture {
    enabled: boolean;
    /** 0–1 */
    strength: number;
}

export interface TextLayer {
    /** `tl_` + 1–32 huruf/angka */
    id: string;
    regionIds: number[];
    /** ≤ 500 karakter */
    text: string;
    quad: Quad;
    font: { id: string; candidates: string[]; rankSource: RankSource };
    fill: HexColor;
    stroke: { color: HexColor; width: number } | null;
    shadow: { color: HexColor; dx: number; dy: number; blur: number } | null;
    align: TextAlign;
    uppercase: boolean;
    /** em, −1 s.d. 2 */
    tracking: number;
    lineHeight: number;
    fit: { mode: FitMode; minSize: number; size: number };
    texture: Texture;
    renderAssetId: AssetId | null;
}

export interface Overlay {
    /** `ov_` + 1–32 huruf/angka */
    id: string;
    assetId: AssetId;
    maskAssetId: AssetId | null;
    x: number;
    y: number;
    scale: number;
    rotation: number;
    flipX: boolean;
    feather: number;
    /** 0–1 */
    opacity: number;
    colorMatch: boolean;
    texture: Texture;
}

export interface Label {
    /** `false` hanya lewat endpoint konfirmasi, bukan lewat simpan dokumen. */
    enabled: boolean;
    /** 0–1, relatif terhadap lebar/tinggi gambar */
    x: number;
    y: number;
    anchor: LabelAnchor;
    /** Tinggi label / tinggi gambar; ≥ minSize dan ≥ minPx piksel */
    size: number;
    /** ≥ minOpacity */
    opacity: number;
    textKey: LabelTextKey;
}

export interface EditorDocument {
    schemaVersion: typeof SCHEMA_VERSION;
    patches: Patch[];
    textLayers: TextLayer[];
    overlays: Overlay[];
    label: Label;
}
