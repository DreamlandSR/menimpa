import { describe, expect, it } from 'vitest';
import contract from '../../../../tests/fixtures/document/contract.json';
import validFull from '../../../../tests/fixtures/document/valid-full.json';
import validMinimal from '../../../../tests/fixtures/document/valid-minimal.json';
import {
    ALIGNS,
    DOCUMENT_LIMITS,
    FIT_MODES,
    LABEL_ANCHORS,
    LABEL_TEXT_KEYS,
    PATCH_SOURCES,
    RANK_SOURCES,
    SCHEMA_VERSION,
    type DocumentMask,
    type EditorDocument,
    type Label,
    type Overlay,
    type Patch,
    type TextLayer,
    type Texture,
} from '../document';

/**
 * Bentuk "longgar" dari tipe: literal string/angka dilebarkan, tuple jadi array. JSON yang diimpor bertipe
 * longgar, jadi fixture dicek strukturnya (kunci wajib & tipe dasar) saat type-check (vue-tsc).
 */
type Loose<T> = T extends string
    ? string
    : T extends number
      ? number
      : T extends boolean
        ? boolean
        : T extends null
          ? null
          : T extends readonly (infer U)[]
            ? Loose<U>[]
            : T extends object
              ? { [K in keyof T]: Loose<T[K]> }
              : T;

// Gagal type-check bila fixture kehilangan kunci wajib atau bertipe salah.
const fullTyped: Loose<EditorDocument> = validFull;
const minimalTyped: Loose<EditorDocument> = validMinimal;

// Literal objek dengan `satisfies Record<keyof X, true>`: kunci kurang ATAU berlebih = galat type-check.
const KEYS = {
    document: {
        schemaVersion: true,
        patches: true,
        textLayers: true,
        overlays: true,
        label: true,
        mask: true,
    } satisfies Record<keyof EditorDocument, true>,
    patch: { assetId: true, x: true, y: true, source: true, maskAssetId: true } satisfies Record<keyof Patch, true>,
    textLayer: {
        id: true,
        regionIds: true,
        text: true,
        quad: true,
        font: true,
        fill: true,
        stroke: true,
        shadow: true,
        align: true,
        uppercase: true,
        tracking: true,
        lineHeight: true,
        fit: true,
        texture: true,
        renderAssetId: true,
    } satisfies Record<keyof TextLayer, true>,
    font: { id: true, candidates: true, rankSource: true } satisfies Record<keyof TextLayer['font'], true>,
    stroke: { color: true, width: true } satisfies Record<keyof NonNullable<TextLayer['stroke']>, true>,
    shadow: { color: true, dx: true, dy: true, blur: true } satisfies Record<
        keyof NonNullable<TextLayer['shadow']>,
        true
    >,
    fit: { mode: true, minSize: true, size: true } satisfies Record<keyof TextLayer['fit'], true>,
    texture: { enabled: true, strength: true } satisfies Record<keyof Texture, true>,
    overlay: {
        id: true,
        assetId: true,
        maskAssetId: true,
        x: true,
        y: true,
        scale: true,
        rotation: true,
        flipX: true,
        feather: true,
        opacity: true,
        colorMatch: true,
        texture: true,
    } satisfies Record<keyof Overlay, true>,
    label: { enabled: true, x: true, y: true, anchor: true, size: true, opacity: true, textKey: true } satisfies Record<
        keyof Label,
        true
    >,
    mask: { assetId: true, appliedAssetId: true } satisfies Record<keyof DocumentMask, true>,
};

describe('kontrak dokumen editor (TS ↔ PHP)', () => {
    it('nilai tetap sama dengan contract.json', () => {
        expect(SCHEMA_VERSION).toBe(contract.schemaVersion);
        expect([...PATCH_SOURCES]).toEqual(contract.patchSources);
        expect([...RANK_SOURCES]).toEqual(contract.rankSources);
        expect([...ALIGNS]).toEqual(contract.aligns);
        expect([...FIT_MODES]).toEqual(contract.fitModes);
        expect([...LABEL_ANCHORS]).toEqual(contract.labelAnchors);
        expect([...LABEL_TEXT_KEYS]).toEqual(contract.labelTextKeys);
        expect(DOCUMENT_LIMITS).toEqual(contract.limits);
    });

    it('kunci tiap objek sama dengan contract.json', () => {
        for (const [name, keys] of Object.entries(KEYS)) {
            expect(Object.keys(keys), name).toEqual(contract.keys[name as keyof typeof contract.keys]);
        }
    });

    it('fixture valid hanya memakai kunci yang dikenal dan nilai dari daftar tetap', () => {
        for (const doc of [fullTyped, minimalTyped]) {
            // `mask` opsional (dokumen lama tidak memilikinya); urutan kunci lain tetap.
            expect(Object.keys(doc)).toEqual(contract.keys.document.filter((key) => key !== 'mask' || 'mask' in doc));
            if (doc.mask) expect(Object.keys(doc.mask)).toEqual(contract.keys.mask);
            expect(Object.keys(doc.label)).toEqual(contract.keys.label);
            expect(contract.labelTextKeys).toContain(doc.label.textKey);
            for (const patch of doc.patches) {
                expect(Object.keys(patch)).toEqual(contract.keys.patch);
                expect(contract.patchSources).toContain(patch.source);
            }
            for (const layer of doc.textLayers) {
                expect(Object.keys(layer)).toEqual(contract.keys.textLayer);
                expect(Object.keys(layer.font)).toEqual(contract.keys.font);
                expect(contract.aligns).toContain(layer.align);
                expect(contract.fitModes).toContain(layer.fit.mode);
                expect(layer.quad).toHaveLength(4);
            }
            for (const overlay of doc.overlays) {
                expect(Object.keys(overlay)).toEqual(contract.keys.overlay);
            }
        }
    });
});
