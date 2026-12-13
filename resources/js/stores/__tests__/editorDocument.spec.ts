import { createPinia, setActivePinia } from 'pinia';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { editorStrings, makeDocument, makeHistory } from '@/components/__tests__/editorFixtures';
import { useEditorDocument } from '@/stores/editorDocument';
import type { HistoryState } from '@/types/editor';
import { reactive } from 'vue';

type Reply = { status: number; body: unknown } | Promise<{ status: number; body: unknown }>;

function mockFetch(...replies: Reply[]) {
    const fn = vi.fn(async () => {
        const reply = await (replies.shift() ?? { status: 500, body: null });
        return { ok: reply.status < 400, status: reply.status, json: () => Promise.resolve(reply.body) };
    });
    vi.stubGlobal('fetch', fn);
    return fn;
}

function bodyOf(fetchMock: ReturnType<typeof vi.fn>, call: number) {
    const [url, init] = fetchMock.mock.calls[call] as [string, RequestInit];
    return { url, method: init.method, body: init.body ? JSON.parse(init.body as string) : undefined };
}

function after(seq: number, opacity: number, extra: Partial<HistoryState> = {}): HistoryState {
    return makeHistory({
        seq,
        document: makeDocument(opacity),
        action: 'label.move',
        undo: { available: true, action: 'label.move', steps: seq - 1 },
        ...extra,
    });
}

beforeEach(() => setActivePinia(createPinia()));
afterEach(() => vi.unstubAllGlobals());

function setup(state: HistoryState = makeHistory()) {
    const store = useEditorDocument();
    store.init('p1', state, editorStrings);
    return store;
}

describe('editorDocument', () => {
    it('commit menampilkan perubahan segera lalu menyimpan revisi dengan base_seq terkonfirmasi', async () => {
        const fetchMock = mockFetch({ status: 201, body: { history: after(2, 0.5) } });
        const store = setup();

        const saving = store.commit('label.move', (draft) => {
            draft.label.opacity = 0.5;
        });
        expect(store.document?.label.opacity).toBe(0.5); // optimistis
        expect(store.busy).toBe(true);
        expect(store.announcement).toBe('Menyimpan…');

        await expect(saving).resolves.toBe(true);
        expect(bodyOf(fetchMock, 0)).toEqual({
            url: '/api/v1/projects/p1/revisions',
            method: 'POST',
            body: { base_seq: 1, action: 'label.move', document: makeDocument(0.5) },
        });
        expect(store.seq).toBe(2);
        expect(store.canUndo).toBe(true);
        expect(store.busy).toBe(false);
    });

    it('commit juga berjalan bila keadaan awal reaktif (props Inertia = Proxy)', async () => {
        const fetchMock = mockFetch({ status: 201, body: { history: after(2, 0.5) } });
        const store = setup(reactive(makeHistory()) as HistoryState);

        await expect(
            store.commit('label.move', (draft) => {
                draft.label.opacity = 0.5;
            }),
        ).resolves.toBe(true);
        expect(bodyOf(fetchMock, 0).body.document).toEqual(makeDocument(0.5));
    });

    it('aksi beruntun diantrekan: base_seq aksi kedua = seq hasil aksi pertama', async () => {
        const fetchMock = mockFetch(
            { status: 201, body: { history: after(2, 0.5) } },
            { status: 201, body: { history: after(3, 0.6) } },
        );
        const store = setup();

        const first = store.commit('label.move', (d) => void (d.label.opacity = 0.5));
        const second = store.commit('label.move', (d) => void (d.label.opacity = 0.6));
        expect(store.document?.label.opacity).toBe(0.6);
        await Promise.all([first, second]);

        expect(bodyOf(fetchMock, 0).body.base_seq).toBe(1);
        expect(bodyOf(fetchMock, 1).body.base_seq).toBe(2);
        expect(store.seq).toBe(3);
        expect(store.document?.label.opacity).toBe(0.6);
    });

    it('galat simpan mengembalikan dokumen ke versi tersimpan terakhir', async () => {
        mockFetch({
            status: 422,
            body: { error: { code: 'validation_failed', message: 'Opasitas label minimal 0.3.' } },
        });
        const store = setup();

        await expect(store.commit('label.move', (d) => void (d.label.opacity = 0.1))).resolves.toBe(false);

        expect(store.document?.label.opacity).toBe(0.7);
        expect(store.seq).toBe(1);
        expect(store.error).toBe('Gagal disimpan.');
    });

    it('409 konflik: memakai keadaan terbaru dari server dan memberi tahu pengguna', async () => {
        mockFetch({
            status: 409,
            body: { error: { code: 'revision_conflict', message: 'x' }, history: after(5, 0.9) },
        });
        const store = setup();

        await store.commit('label.move', (d) => void (d.label.opacity = 0.4));

        expect(store.seq).toBe(5);
        expect(store.document?.label.opacity).toBe(0.9);
        expect(store.error).toBe('Diubah di tab lain.');
    });

    it('undo/redo memakai server, mengumumkan aksi, dan tidak memanggil server bila tidak tersedia', async () => {
        const undone = makeHistory({ redo: { available: true, action: 'label.move', steps: 1 } });
        const fetchMock = mockFetch(
            { status: 200, body: { history: undone } },
            { status: 200, body: { history: after(2, 0.5) } },
        );
        const store = setup(after(2, 0.5));

        await expect(store.undo()).resolves.toBe(true);
        expect(bodyOf(fetchMock, 0)).toEqual({
            url: '/api/v1/projects/p1/history/undo',
            method: 'POST',
            body: { base_seq: 2 },
        });
        expect(store.seq).toBe(1);
        expect(store.document?.label.opacity).toBe(0.7);
        expect(store.announcement).toBe('Diurungkan: Pindah label');
        expect(store.canUndo).toBe(false);
        expect(store.canRedo).toBe(true);

        await expect(store.undo()).resolves.toBe(false); // tidak ada langkah: tanpa permintaan
        expect(fetchMock).toHaveBeenCalledTimes(1);

        await store.redo();
        expect(bodyOf(fetchMock, 1).url).toBe('/api/v1/projects/p1/history/redo');
        expect(store.seq).toBe(2);
        expect(store.announcement).toBe('Diulangi: Pindah label');
    });

    it('undo menunggu simpan yang sedang berjalan', async () => {
        let release!: (reply: { status: number; body: unknown }) => void;
        const slow = new Promise<{ status: number; body: unknown }>((resolve) => (release = resolve));
        const undone = makeHistory({ redo: { available: true, action: 'label.move', steps: 1 } });
        const fetchMock = mockFetch(slow, { status: 200, body: { history: undone } });
        const store = setup();

        const saving = store.commit('label.move', (d) => void (d.label.opacity = 0.5));
        const undoing = store.undo();
        await Promise.resolve();
        expect(fetchMock).toHaveBeenCalledTimes(1);

        release({ status: 201, body: { history: after(2, 0.5) } });
        await Promise.all([saving, undoing]);

        expect(bodyOf(fetchMock, 1).body).toEqual({ base_seq: 2 });
        expect(store.seq).toBe(1);
    });

    it('actionLabel menerjemahkan kunci aksi dengan cadangan "Perubahan"', () => {
        const store = setup();
        expect(store.actionLabel('create')).toBe('Gambar diunggah');
        expect(store.actionLabel('aksi.baru')).toBe('Perubahan');
    });
});
