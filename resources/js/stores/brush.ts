import { assetUrl } from '@/composables/useImageCache';
import { ApiError, apiRequest } from '@/lib/api';
import {
    binarize,
    brushAction,
    canvasBlob,
    clampBrush,
    DEFAULT_BRUSH,
    loadImage,
    maskKey,
    maskSources,
    newCanvas,
    paintShape,
    shapeBounds,
    type BrushShape,
    type BrushTool,
    type ImageSize,
} from '@/lib/brush';
import { tintMask, type MaskColor, type MaskStyle } from '@/lib/mask';
import { useEditorDocument } from '@/stores/editorDocument';
import type { EditorDocument } from '@/types/document';
import type { EditorStrings } from '@/types/editor';
import { defineStore } from 'pinia';
import { ref, shallowRef } from 'vue';

const SIZE_KEY = 'menimpa.brush.size';

type MaskUpload = { asset: { id: string; width: number; height: number; url: string } };

function readSize(): number {
    try {
        return clampBrush(Number(window.localStorage.getItem(SIZE_KEY) ?? DEFAULT_BRUSH));
    } catch {
        return DEFAULT_BRUSH;
    }
}

/**
 * Kuas masker (T-17). Masker hapus disunting di kanvas kerja seukuran gambar (hitam-putih); setiap sapuan
 * diunggah (`POST /masks`) lalu disimpan sebagai revisi (satu sapuan = satu langkah undo). Sapuan diproses
 * berurutan agar urutan revisi sama dengan urutan sapuan. Undo/redo/hasil run memuat ulang kanvas kerja.
 */
export const useBrush = defineStore('brush', () => {
    const projectId = ref('');
    const image = ref<ImageSize>({ width: 0, height: 0 });
    const strings = shallowRef<EditorStrings['brush'] | null>(null);
    const tool = ref<BrushTool | null>(null);
    const size = ref(DEFAULT_BRUSH);
    /** Lapisan masker berwarna untuk kanvas editor (null = belum dimuat). */
    const overlay = shallowRef<HTMLCanvasElement | null>(null);
    const loading = ref(false);
    const saving = ref(0);
    const notice = ref<'saved' | null>(null);
    const error = ref<string | null>(null);

    let working: HTMLCanvasElement | null = null;
    let loadedKey: string | null = null;
    let loadTicket = 0;
    let chain: Promise<unknown> = Promise.resolve();
    let tint: { color: MaskColor; style: MaskStyle } = { color: 'red', style: 'fill' };

    function init(id: string, size_: ImageSize, brushStrings: EditorStrings['brush']): void {
        projectId.value = id;
        image.value = size_;
        strings.value = brushStrings;
        tool.value = null;
        size.value = readSize();
        overlay.value = null;
        working = null;
        loadedKey = null;
        loadTicket++;
        loading.value = false;
        saving.value = 0;
        notice.value = null;
        error.value = null;
        chain = Promise.resolve();
    }

    function setTool(value: BrushTool | null): void {
        tool.value = value;
    }

    function setSize(value: number): void {
        size.value = clampBrush(value);
        try {
            window.localStorage.setItem(SIZE_KEY, String(size.value));
        } catch {
            // penyimpanan lokal diblokir: ukuran hanya berlaku di sesi ini
        }
    }

    function retint(): void {
        if (!working) {
            overlay.value = null;
            return;
        }
        const { width, height } = working;
        const ctx = working.getContext('2d', { willReadFrequently: true });
        const canvas = newCanvas(width, height);
        const out = canvas.getContext('2d');
        if (!ctx || !out) return;
        const tinted = tintMask(ctx.getImageData(0, 0, width, height).data, width, height, tint.color, tint.style);
        out.putImageData(new ImageData(tinted, width, height), 0, 0);
        overlay.value = canvas;
    }

    function setTint(color: MaskColor, style: MaskStyle): void {
        if (color === tint.color && style === tint.style) return;
        tint = { color, style };
        retint();
    }

    /** Muat masker hapus dokumen ke kanvas kerja bila berbeda dari yang sudah dimuat. */
    async function sync(document: EditorDocument | null): Promise<void> {
        if (!document) return;
        const key = maskKey(document);
        if (key === loadedKey && working) return;
        const mine = ++loadTicket;
        loadedKey = key;
        loading.value = true;
        try {
            const canvas = newCanvas(image.value.width, image.value.height);
            const ctx = canvas.getContext('2d', { willReadFrequently: true });
            if (!ctx) return;
            ctx.fillStyle = '#000000';
            ctx.fillRect(0, 0, canvas.width, canvas.height);
            const images = await Promise.all(maskSources(document).map((id) => loadImage(assetUrl(id))));
            if (mine !== loadTicket) return;
            // Gabungan masker patch (dokumen tanpa masker kuas): nilai terbesar per piksel.
            ctx.globalCompositeOperation = 'lighten';
            for (const img of images) ctx.drawImage(img, 0, 0);
            ctx.globalCompositeOperation = 'source-over';
            working = canvas;
            retint();
        } catch {
            if (mine === loadTicket) {
                loadedKey = null;
                error.value = strings.value?.errors.load_failed ?? null;
            }
        } finally {
            if (mine === loadTicket) loading.value = false;
        }
    }

    async function upload(blob: Blob, purpose: 'erase' | 'restore', at?: { x: number; y: number }): Promise<string> {
        const form = new FormData();
        form.append('image', blob, 'mask.png');
        form.append('purpose', purpose);
        if (at) {
            form.append('x', String(at.x));
            form.append('y', String(at.y));
        }
        const body = await apiRequest<MaskUpload>('POST', `/api/v1/projects/${projectId.value}/masks`, form);
        if (!body) throw new Error('upload');
        return body.asset.id;
    }

    /** Terapkan satu sapuan dengan alat aktif. Mengembalikan janji yang selesai setelah revisi tersimpan. */
    function apply(shape: BrushShape): Promise<boolean> {
        const current = tool.value;
        if (!current) return Promise.resolve(false);
        const bounds = shapeBounds(shape, image.value);
        if (!bounds) return Promise.resolve(false);
        error.value = null;
        notice.value = null;
        return current === 'restore' ? restore(shape, bounds) : edit(current, shape, bounds);
    }

    function edit(
        kind: 'add' | 'subtract',
        shape: BrushShape,
        bounds: NonNullable<ReturnType<typeof shapeBounds>>,
    ): Promise<boolean> {
        if (!working) return Promise.resolve(false);
        const ctx = working.getContext('2d', { willReadFrequently: true });
        if (!ctx) return Promise.resolve(false);
        paintShape(ctx, shape, kind === 'add' ? '#ffffff' : '#000000');
        const region = ctx.getImageData(bounds.x, bounds.y, bounds.width, bounds.height);
        binarize(region.data);
        ctx.putImageData(region, bounds.x, bounds.y);
        retint();
        // Salin sekarang: sapuan berikutnya tidak boleh ikut masuk berkas sapuan ini.
        const snapshot = newCanvas(working.width, working.height);
        snapshot.getContext('2d')?.drawImage(working, 0, 0);
        return enqueue(async () => {
            const id = await upload(await canvasBlob(snapshot), 'erase');
            const editor = useEditorDocument();
            // Kanvas kerja sudah memuat sapuan ini: jangan dimuat ulang saat dokumen berubah.
            loadedKey = id;
            return editor.commit(brushAction(kind), (draft) => {
                draft.mask = { assetId: id, appliedAssetId: draft.mask ? draft.mask.appliedAssetId : null };
            });
        });
    }

    function restore(shape: BrushShape, bounds: NonNullable<ReturnType<typeof shapeBounds>>): Promise<boolean> {
        const piece = newCanvas(bounds.width, bounds.height);
        const ctx = piece.getContext('2d');
        if (!ctx) return Promise.resolve(false);
        ctx.fillStyle = '#000000';
        ctx.fillRect(0, 0, bounds.width, bounds.height);
        paintShape(ctx, shape, '#ffffff', [bounds.x, bounds.y]);
        return enqueue(async () => {
            const id = await upload(await canvasBlob(piece), 'restore', bounds);
            return useEditorDocument().commit(brushAction('restore'), (draft) => {
                draft.patches.push({ assetId: id, x: bounds.x, y: bounds.y, source: 'restore', maskAssetId: null });
            });
        });
    }

    function enqueue(task: () => Promise<boolean>): Promise<boolean> {
        saving.value++;
        const run = chain
            .then(task)
            .then((ok) => {
                if (ok) {
                    notice.value = 'saved';
                } else {
                    reload();
                }
                return ok;
            })
            .catch((e: unknown) => {
                error.value = e instanceof ApiError ? e.message : (strings.value?.errors.save_failed ?? null);
                reload();
                return false;
            })
            .finally(() => {
                saving.value--;
            });
        chain = run;
        return run;
    }

    /** Gabungkan masker eksternal (mis. hasil MobileSAM T-27) ke masker hapus dokumen. */
    async function applyExternalMask(maskUrl: string): Promise<boolean> {
        const doc = useEditorDocument().document;
        if (!doc) return false;
        if (!working) {
            await sync(doc);
        }
        if (!working) return false;
        const ctx = working.getContext('2d', { willReadFrequently: true });
        if (!ctx) return false;

        error.value = null;
        notice.value = null;
        const img = await loadImage(maskUrl);
        ctx.save();
        ctx.globalCompositeOperation = 'lighter';
        ctx.drawImage(img, 0, 0, working.width, working.height);
        ctx.restore();
        const region = ctx.getImageData(0, 0, working.width, working.height);
        binarize(region.data);
        ctx.putImageData(region, 0, 0);
        retint();

        const snapshot = newCanvas(working.width, working.height);
        snapshot.getContext('2d')?.drawImage(working, 0, 0);
        return enqueue(async () => {
            const id = await upload(await canvasBlob(snapshot), 'erase');
            loadedKey = id;
            return useEditorDocument().commit(brushAction('add'), (draft) => {
                draft.mask = { assetId: id, appliedAssetId: draft.mask ? draft.mask.appliedAssetId : null };
            });
        });
    }

    /** Sapuan gagal: kembalikan kanvas kerja ke masker dokumen tersimpan. */
    function reload(): void {
        loadedKey = null;
        void sync(useEditorDocument().document);
    }

    return {
        projectId,
        tool,
        size,
        overlay,
        loading,
        saving,
        notice,
        error,
        init,
        setTool,
        setSize,
        setTint,
        sync,
        apply,
        applyExternalMask,
    };
});
