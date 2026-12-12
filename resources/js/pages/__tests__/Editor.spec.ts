import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { editorStrings, makeDocument, makeHistory } from '@/components/__tests__/editorFixtures';
import { makeProject, projectStrings } from '@/components/__tests__/fixtures';
import { makeRun, runStrings } from '@/components/__tests__/runFixtures';
import type { TextRegion } from '@/lib/regions';
import type { DetectionState } from '@/stores/regions';
import type { CanvasRegion, HistoryState } from '@/types/editor';
import { createPinia } from 'pinia';
import { defineComponent, h } from 'vue';
import Editor from '../Editor.vue';

vi.mock('@inertiajs/vue3', () => ({
    Head: { name: 'Head', render: () => null },
    Link: {
        name: 'Link',
        props: { href: { type: String, default: '' } },
        template: '<a :href="href"><slot /></a>',
    },
}));

// jsdom tidak punya canvas: kanvas Konva diganti tiruan yang mencatat props terakhir.
const canvasProps: { value: Record<string, unknown> } = { value: {} };
const canvasEmit: { value: ((event: 'region-click', id: number | null, additive: boolean) => void) | null } = {
    value: null,
};
vi.mock('@/components/editor/EditorCanvas.vue', () => ({
    default: defineComponent({
        name: 'EditorCanvasStub',
        inheritAttrs: false,
        props: {
            imageUrl: { type: String, default: '' },
            imageWidth: { type: Number, default: 0 },
            imageHeight: { type: Number, default: 0 },
            document: { type: Object, default: null },
            labelText: { type: String, default: '' },
            view: { type: Object, default: null },
            compareMode: { type: String, default: 'off' },
            split: { type: Number, default: 50 },
            showOriginal: { type: Boolean, default: false },
            canvasLabel: { type: String, default: '' },
            regions: { type: Array, default: () => [] },
        },
        emits: ['update:view', 'resize', 'image-state', 'region-click'],
        setup(props, { emit }) {
            canvasProps.value = props;
            canvasEmit.value = (event, id, additive) => emit(event, id, additive);
            emit('resize', { width: 800, height: 600 });
            emit('image-state', 'ready');
            return () => h('div', { 'data-testid': 'editor-canvas', 'aria-label': props.canvasLabel });
        },
    }),
}));

enableAutoUnmount(afterEach);
let fetchMock: ReturnType<typeof vi.fn>;

beforeEach(() => {
    fetchMock = vi.fn().mockResolvedValue({
        ok: true,
        status: 200,
        json: () => Promise.resolve({ saved_at: '2026-12-12T10:00:00+07:00', expires_at: null }),
    });
    vi.stubGlobal('fetch', fetchMock);
});
afterEach(() => vi.unstubAllGlobals());

function mountEditor(
    overrides = {},
    history: HistoryState = makeHistory(),
    detection: DetectionState = { regions: [], detect_run: null },
    autoDetect = true,
) {
    return mount(Editor, {
        props: {
            project: makeProject(overrides),
            history,
            strings: projectStrings,
            editorStrings,
            detection,
            autoDetect,
            runStrings,
        },
        attachTo: document.body,
        global: { plugins: [createPinia()] },
    });
}

describe('Editor', () => {
    it('memuat kanvas dengan gambar asli, dokumen aktif, dan sisa waktu', async () => {
        const wrapper = mountEditor();
        await flushPromises();

        expect(canvasProps.value.imageUrl).toBe('/api/v1/assets/a1');
        expect(canvasProps.value.document).toEqual(makeDocument());
        expect(canvasProps.value.labelText).toBe('Editan / Parodi');
        expect(wrapper.get('[data-testid="editor-canvas"]').attributes('aria-label')).toBe('Kanvas 1920 × 1080');
        expect(wrapper.get('[data-testid="image-info"]').text()).toBe('1920 × 1080 px');
        expect(wrapper.find('[data-testid="remaining-time"]').text()).toMatch(/^Dihapus otomatis dalam 5 jam/);
        // Gambar 1920 px di wadah 800 px: disesuaikan layar (zoom < 100%).
        expect(Number((wrapper.get('[data-testid="zoom-value"]').element as HTMLInputElement).value)).toBe(40);
    });

    it('tombol & pintasan undo/redo memanggil server; nama aksi ada di label tombol', async () => {
        const history = makeHistory({
            seq: 2,
            document: makeDocument(0.5),
            action: 'label.move',
            undo: { available: true, action: 'label.move', steps: 1 },
        });
        const undone = makeHistory({ redo: { available: true, action: 'label.move', steps: 1 } });
        fetchMock.mockResolvedValue({ ok: true, status: 200, json: () => Promise.resolve({ history: undone }) });
        const wrapper = mountEditor({}, history);

        const undo = wrapper.get('[data-testid="undo"]');
        expect(undo.attributes('aria-label')).toBe('Urungkan: Pindah label');
        expect(wrapper.get('[data-testid="redo"]').attributes('disabled')).toBeDefined();

        window.dispatchEvent(new KeyboardEvent('keydown', { key: 'z', ctrlKey: true }));
        await flushPromises();

        expect(fetchMock.mock.calls[0]?.[0]).toBe('/api/v1/projects/p1/history/undo');
        expect(canvasProps.value.document).toEqual(makeDocument(0.7));
        expect(wrapper.get('[data-testid="editor-announcement"]').text()).toBe('Diurungkan: Pindah label');
        expect(wrapper.get('[data-testid="redo"]').attributes('disabled')).toBeUndefined();
        expect(wrapper.get('[data-testid="history-steps"]').text()).toBe('0 dapat diurungkan, 1 dapat diulangi.');
    });

    it('bandingkan: slider & input angka menggerakkan pembatas', async () => {
        const wrapper = mountEditor();

        await wrapper.get('[data-testid="compare-toggle"]').trigger('click');
        expect(wrapper.get('[data-testid="compare-toggle"]').attributes('aria-pressed')).toBe('true');
        expect(canvasProps.value.compareMode).toBe('slider');
        expect(canvasProps.value.split).toBe(50);

        await wrapper.get('[data-testid="compare-slider"]').setValue('30');
        expect(canvasProps.value.split).toBe(30);
        await wrapper.get('[data-testid="compare-value"]').setValue('75');
        expect(canvasProps.value.split).toBe(75);
    });

    it('tahan untuk lihat asli: tombol (pointer/sentuh) dan Spasi', async () => {
        const wrapper = mountEditor();
        const hold = wrapper.get('[data-testid="hold-original"]');

        await hold.trigger('pointerdown');
        expect(canvasProps.value.showOriginal).toBe(true);
        expect(wrapper.get('[data-testid="showing-original"]').text()).toBe('Menampilkan gambar asli');
        await hold.trigger('pointerup');
        expect(canvasProps.value.showOriginal).toBe(false);

        window.dispatchEvent(new KeyboardEvent('keydown', { key: ' ' }));
        await flushPromises();
        expect(canvasProps.value.showOriginal).toBe(true);
        window.dispatchEvent(new KeyboardEvent('keyup', { key: ' ' }));
        await flushPromises();
        expect(canvasProps.value.showOriginal).toBe(false);
    });

    it('zoom lewat tombol & angka, dan pusat tampilan lewat input angka', async () => {
        const wrapper = mountEditor();
        const zoom = () => Number((wrapper.get('[data-testid="zoom-value"]').element as HTMLInputElement).value);

        await wrapper.get('[data-testid="zoom-in"]').trigger('click');
        expect(zoom()).toBe(50);
        await wrapper.get('[data-testid="zoom-value"]').setValue('200');
        expect(zoom()).toBe(200);
        await wrapper.get('[data-testid="zoom-fit"]').trigger('click');
        expect(zoom()).toBe(40);

        await wrapper.get('[data-testid="center-x"]').setValue('100');
        expect(Number((wrapper.get('[data-testid="center-x"]').element as HTMLInputElement).value)).toBe(100);
        expect(Number((wrapper.get('[data-testid="center-y"]').element as HTMLInputElement).value)).toBe(540);
    });

    it('panel menjadi lembar bawah yang dapat dibuka/ditutup (aria-expanded)', async () => {
        const wrapper = mountEditor();
        const toggle = wrapper.get('[data-testid="panel-toggle"]');

        expect(toggle.attributes('aria-expanded')).toBe('false');
        expect(wrapper.get('[data-testid="panel-content"]').classes()).toContain('hidden');
        await toggle.trigger('click');
        expect(toggle.attributes('aria-expanded')).toBe('true');
        expect(wrapper.get('[data-testid="panel-content"]').classes()).not.toContain('hidden');
    });

    it('menyimpan hanya setelah persetujuan dicentang', async () => {
        const wrapper = mountEditor();

        await wrapper.find('[data-testid="save-project"]').trigger('click');
        await wrapper.find('dialog form').trigger('submit');
        expect(wrapper.find('[data-testid="dialog-error"]').text()).toBe('Centang persetujuan.');
        expect(fetchMock).not.toHaveBeenCalled();

        await wrapper.find('[data-testid="save-consent"]').setValue(true);
        await wrapper.find('dialog form').trigger('submit');
        await flushPromises();

        const [url, init] = fetchMock.mock.calls[0] as [string, RequestInit];
        expect(url).toBe('/api/v1/projects/p1/save');
        expect(JSON.parse(init.body as string)).toEqual({ consent: true });
        expect(wrapper.find('[data-testid="save-status"]').text()).toBe('Proyek disimpan.');
        expect(wrapper.find('[data-testid="remaining-time"]').exists()).toBe(false);
        expect(wrapper.find('[data-testid="unsave-project"]').exists()).toBe(true);
    });

    it('membatalkan simpan dan menampilkan sisa waktu lagi', async () => {
        const expires = new Date(Date.now() + 24 * 3600_000).toISOString();
        fetchMock.mockResolvedValue({
            ok: true,
            status: 200,
            json: () => Promise.resolve({ saved_at: null, expires_at: expires }),
        });
        const wrapper = mountEditor({ savedAt: '2026-12-01T10:00:00Z', expiresAt: null });

        await wrapper.find('[data-testid="unsave-project"]').trigger('click');
        await flushPromises();

        expect((fetchMock.mock.calls[0] as [string, RequestInit])[1].method).toBe('DELETE');
        expect(wrapper.find('[data-testid="remaining-time"]').text()).toMatch(/dalam (23 jam 59 menit|24 jam)/);
    });

    describe('area teks (T-13)', () => {
        const region = (
            id: number,
            granularity: 'line' | 'word',
            text: string,
            parent: number | null = null,
        ): TextRegion => ({
            id,
            source: 'ocr',
            granularity,
            parent_id: parent,
            polygon: [
                [id, 0],
                [id + 10, 0],
                [id + 10, 5],
                [id, 5],
            ],
            text,
            score: 0.95,
        });
        const detected: DetectionState = {
            regions: [
                region(1, 'line', 'HALO DUNIA'),
                region(2, 'word', 'HALO', 1),
                region(3, 'word', 'DUNIA', 1),
                region(4, 'line', 'BAWAH'),
            ],
            detect_run: makeRun({ type: 'detect', status: 'done', progress: 100, result: { lines: 2, words: 2 } }),
        };
        const selectedIds = () =>
            (canvasProps.value.regions as CanvasRegion[]).filter((r) => r.selected).map((r) => r.id);

        it('menampilkan baris di kanvas & daftar; pilih lewat klik kanvas, Shift+klik, dan kotak centang', async () => {
            const wrapper = mountEditor({}, makeHistory(), detected);
            await flushPromises();

            expect((canvasProps.value.regions as CanvasRegion[]).map((r) => r.id)).toEqual([1, 4]);
            expect(wrapper.get('[data-testid="regions-found"]').text()).toBe('2 baris teks ditemukan.');
            const labels = wrapper.findAll('[data-testid="regions-list"] li').map((li) => li.text());
            expect(labels).toEqual(['HALO DUNIA (keyakinan 95%)', 'BAWAH (keyakinan 95%)']);

            canvasEmit.value?.('region-click', 1, false);
            await flushPromises();
            expect(selectedIds()).toEqual([1]);
            expect((wrapper.get('[data-testid="region-1"]').element as HTMLInputElement).checked).toBe(true);

            canvasEmit.value?.('region-click', 4, true);
            await flushPromises();
            expect(selectedIds()).toEqual([1, 4]);
            expect(wrapper.get('[data-testid="regions-summary"]').text()).toBe('2 dari 2 area dipilih');

            await wrapper.get('[data-testid="region-1"]').setValue(false);
            expect(selectedIds()).toEqual([4]);

            canvasEmit.value?.('region-click', null, false); // klik di luar area / Esc
            await flushPromises();
            expect(selectedIds()).toEqual([]);
            expect(wrapper.get('[data-testid="regions-summary"]').text()).toBe('Belum ada area dipilih.');
        });

        it('sakelar Kata menampilkan kata dan memetakan pilihan baris ke kata-katanya', async () => {
            const wrapper = mountEditor({}, makeHistory(), detected);
            await flushPromises();
            await wrapper.get('[data-testid="region-1"]').setValue(true);

            await wrapper.get('[data-testid="granularity-word"]').setValue(true);

            expect((canvasProps.value.regions as CanvasRegion[]).map((r) => r.id)).toEqual([2, 3, 4]);
            expect(selectedIds()).toEqual([2, 3]);

            await wrapper.get('[data-testid="regions-select-all"]').trigger('click');
            expect(selectedIds()).toEqual([2, 3, 4]);
            await wrapper.get('[data-testid="regions-clear"]').trigger('click');
            expect(selectedIds()).toEqual([]);
        });

        it('tanpa teks: pesan + ajakan "Tambah area teks"', async () => {
            const wrapper = mountEditor({}, makeHistory(), {
                regions: [],
                detect_run: makeRun({ type: 'detect', status: 'done', progress: 100, result: { lines: 0, words: 0 } }),
            });
            await flushPromises();

            expect(wrapper.get('[data-testid="regions-empty"]').text()).toBe('Tidak ada teks.');
            const add = wrapper.get('[data-testid="regions-add-manual"]');
            expect(add.text()).toBe('Tambah area teks');
            expect(add.attributes('disabled')).toBeDefined();
            expect(wrapper.find('[data-testid="regions-redetect"]').exists()).toBe(true);
        });

        it('deteksi otomatis mati: tombol "Deteksi teks" memulai run, mem-polling, lalu memuat area', async () => {
            const queued = makeRun({ id: 'r1', type: 'detect', status: 'queued', progress: 0 });
            const done = { ...queued, status: 'done', progress: 100, result: { lines: 2, words: 2 } };
            const reply = (body: unknown, status = 200) => ({ ok: true, status, json: () => Promise.resolve(body) });
            fetchMock.mockImplementation((url: string, init?: RequestInit) => {
                if (url.endsWith('/detect') && init?.method === 'POST')
                    return Promise.resolve(reply({ run: queued }, 202));
                if (url.endsWith('/runs/r1')) return Promise.resolve(reply({ run: done }));
                if (url.endsWith('/regions'))
                    return Promise.resolve(reply({ regions: detected.regions, detect_run: done }));
                return Promise.resolve(reply({}));
            });
            const wrapper = mountEditor({}, makeHistory(), { regions: [], detect_run: null }, false);
            await flushPromises();
            expect(wrapper.get('[data-testid="regions-not-detected"]').text()).toContain('Otomatis mati.');

            await wrapper.get('[data-testid="regions-detect"]').trigger('click');
            await vi.waitFor(() => expect(wrapper.find('[data-testid="regions-list"]').exists()).toBe(true));

            const urls = fetchMock.mock.calls.map(([url]) => url as string);
            expect(urls.some((u) => u.endsWith('/api/v1/projects/p1/detect'))).toBe(true);
            expect(urls.some((u) => u.endsWith('/api/v1/runs/r1'))).toBe(true);
            expect((canvasProps.value.regions as CanvasRegion[]).map((r) => r.id)).toEqual([1, 4]);
        });

        it('run deteksi yang masih berjalan saat editor dibuka langsung dipantau', async () => {
            const running = makeRun({ id: 'r2', type: 'detect', status: 'running', progress: 40 });
            const reply = (body: unknown) => ({ ok: true, status: 200, json: () => Promise.resolve(body) });
            fetchMock.mockImplementation((url: string) => {
                if (url.endsWith('/runs/r2'))
                    return Promise.resolve(reply({ run: { ...running, status: 'done', progress: 100 } }));
                if (url.endsWith('/regions'))
                    return Promise.resolve(reply({ regions: detected.regions, detect_run: null }));
                return Promise.resolve(reply({}));
            });
            const wrapper = mountEditor({}, makeHistory(), { regions: [], detect_run: running });
            expect(wrapper.get('[data-testid="run-message"]').text()).toBe('Mendeteksi teks… 25%');

            await vi.waitFor(() => expect(wrapper.find('[data-testid="regions-list"]').exists()).toBe(true));
        });
    });
});
