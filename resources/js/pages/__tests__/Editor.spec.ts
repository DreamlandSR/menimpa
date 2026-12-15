import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { editorStrings, makeDocument, makeHistory } from '@/components/__tests__/editorFixtures';
import { makeProject, projectStrings } from '@/components/__tests__/fixtures';
import { makeRun, runStrings } from '@/components/__tests__/runFixtures';
import type { ErasingState } from '@/lib/erase';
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
const canvasEmit: { value: ((event: string, ...args: unknown[]) => void) | null } = { value: null };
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
            drawing: { type: Boolean, default: false },
            activeId: { type: Number, default: null },
            regionsVersion: { type: Number, default: 0 },
            mask: { type: Object, default: null },
            brush: { type: Object, default: null },
        },
        emits: [
            'update:view',
            'resize',
            'image-state',
            'region-click',
            'region-draw',
            'region-reshape',
            'draw-cancel',
            'brush-stroke',
            'brush-cancel',
        ],
        setup(props, { emit }) {
            canvasProps.value = props;
            canvasEmit.value = (event, ...args) => (emit as (e: string, ...a: unknown[]) => void)(event, ...args);
            emit('resize', { width: 800, height: 600 });
            emit('image-state', 'ready');
            return () => h('div', { 'data-testid': 'editor-canvas', 'aria-label': props.canvasLabel });
        },
    }),
}));

// jsdom tidak bisa mendekode PNG: pewarnaan masker diganti penanda yang mencatat argumennya.
const renderMaskMock = vi.hoisted(() =>
    vi.fn(async (url: string, color: string, style: string) => ({ url, color, style }) as unknown as HTMLCanvasElement),
);
vi.mock('@/lib/mask', async (importOriginal) => ({
    ...(await importOriginal<typeof import('@/lib/mask')>()),
    renderMask: renderMaskMock,
}));

// jsdom tidak memuat gambar: pramuat patch (T-16) langsung selesai.
vi.mock('@/lib/erase', async (importOriginal) => ({
    ...(await importOriginal<typeof import('@/lib/erase')>()),
    preloadPatches: vi.fn(() => Promise.resolve()),
}));

// jsdom tidak punya kanvas 2D: kanvas kerja kuas (T-17) diganti tiruan yang mencatat gambar & isi PNG.
const brushCanvas = vi.hoisted(() => {
    const painted: string[] = [];
    function make(width: number, height: number) {
        const ctx = {
            fillStyle: '',
            strokeStyle: '',
            lineWidth: 1,
            lineCap: '',
            lineJoin: '',
            globalCompositeOperation: 'source-over',
            fillRect: () => undefined,
            drawImage: () => undefined,
            save: () => undefined,
            restore: () => undefined,
            translate: () => undefined,
            beginPath: () => undefined,
            arc: () => painted.push('arc'),
            fill: () => undefined,
            moveTo: () => undefined,
            lineTo: () => undefined,
            stroke: () => painted.push('stroke'),
            getImageData: (_x: number, _y: number, w: number, h: number) => ({
                data: new Uint8ClampedArray(w * h * 4),
                width: w,
                height: h,
            }),
            putImageData: () => undefined,
        };
        return { width, height, getContext: () => ctx } as unknown as HTMLCanvasElement;
    }
    return { painted, make };
});
vi.mock('@/lib/brush', async (importOriginal) => ({
    ...(await importOriginal<typeof import('@/lib/brush')>()),
    newCanvas: (w: number, h: number) => brushCanvas.make(w, h),
    canvasBlob: (canvas: HTMLCanvasElement) =>
        Promise.resolve(new Blob([`png ${canvas.width}x${canvas.height}`], { type: 'image/png' })),
    loadImage: () => Promise.resolve({} as HTMLImageElement),
}));
if (typeof globalThis.ImageData === 'undefined') {
    // @ts-expect-error -- cukup untuk lapisan masker tiruan di jsdom
    globalThis.ImageData = class {
        constructor(
            public data: Uint8ClampedArray,
            public width: number,
            public height: number,
        ) {}
    };
}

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
    erasing: ErasingState = { erase_run: null, refine_runs: [] },
) {
    return mount(Editor, {
        props: {
            project: makeProject(overrides),
            history,
            strings: projectStrings,
            editorStrings,
            detection,
            autoDetect,
            maskDilate: 3,
            erasing,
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
        await wrapper.findAll('dialog form').at(-1)!.trigger('submit');
        expect(wrapper.find('[data-testid="dialog-error"]').text()).toBe('Centang persetujuan.');
        expect(fetchMock).not.toHaveBeenCalled();

        await wrapper.find('[data-testid="save-consent"]').setValue(true);
        await wrapper.findAll('dialog form').at(-1)!.trigger('submit');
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

        it('tanpa teks: pesan + ajakan "Tambah area teks" yang menyalakan mode gambar', async () => {
            const wrapper = mountEditor({}, makeHistory(), {
                regions: [],
                detect_run: makeRun({ type: 'detect', status: 'done', progress: 100, result: { lines: 0, words: 0 } }),
            });
            await flushPromises();

            expect(wrapper.get('[data-testid="regions-empty"]').text()).toBe('Tidak ada teks.');
            const add = wrapper.get('[data-testid="regions-add-manual"]');
            expect(add.text()).toBe('Tambah area teks');
            await add.trigger('click');

            expect(canvasProps.value.drawing).toBe(true);
            expect(wrapper.get('[data-testid="regions-draw"]').attributes('aria-pressed')).toBe('true');
            expect(wrapper.get('[data-testid="regions-draw-hint"]').text()).toBe('Seret di kanvas.');
            expect(wrapper.find('[data-testid="regions-redetect"]').exists()).toBe(true);

            window.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape' }));
            await flushPromises();
            expect(canvasProps.value.drawing).toBe(false);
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

    describe('area manual, gabung & pisah (T-14)', () => {
        const poly = (x: number, y: number, w = 100, h = 20): [number, number][] => [
            [x, y],
            [x + w, y],
            [x + w, y + h],
            [x, y + h],
        ];
        const line = (id: number, y: number, text: string, extra: Partial<TextRegion> = {}): TextRegion => ({
            id,
            source: 'ocr',
            granularity: 'line',
            parent_id: null,
            polygon: poly(100, y),
            text,
            score: 0.9,
            ...extra,
        });
        const base: DetectionState = {
            regions: [line(1, 100, 'ATAS'), line(2, 140, 'BAWAH')],
            detect_run: makeRun({ type: 'detect', status: 'done', progress: 100 }),
        };
        const reply = (body: unknown, status = 200) => ({
            ok: status < 400,
            status,
            json: () => Promise.resolve(body),
        });
        const calls = () =>
            fetchMock.mock.calls.map(([url, init]) => ({
                url: url as string,
                method: (init as RequestInit | undefined)?.method ?? 'GET',
                body: (init as RequestInit | undefined)?.body ? JSON.parse((init as RequestInit).body as string) : null,
            }));

        it('menggambar kotak di kanvas membuat area manual yang langsung terpilih dengan pegangan', async () => {
            const manual = {
                ...line(3, 300, ''),
                source: 'manual' as const,
                score: null,
                text: null,
                polygon: poly(10, 300, 50, 30),
            };
            fetchMock.mockResolvedValue(reply({ region_id: 3, regions: [...base.regions, manual] }, 201));
            const wrapper = mountEditor({}, makeHistory(), base);
            await flushPromises();

            await wrapper.get('[data-testid="regions-draw"]').trigger('click');
            canvasEmit.value?.('region-draw', manual.polygon);
            await flushPromises();

            expect(calls().at(-1)).toMatchObject({
                url: '/api/v1/projects/p1/regions',
                method: 'POST',
                body: { polygon: manual.polygon },
            });
            expect(canvasProps.value.drawing).toBe(false);
            expect(canvasProps.value.activeId).toBe(3);
            expect(wrapper.get('[data-testid="regions-notice"]').text()).toBe('Area ditambahkan.');
            expect(wrapper.get('[data-testid="regions-list"]').text()).toContain('Area tanpa teks');
            expect(wrapper.get('[data-testid="regions-list"]').text()).toContain('manual');
            expect((wrapper.get('[data-testid="corner-br-x"]').element as HTMLInputElement).value).toBe('60');
        });

        it('"Tambah di tengah" menambah kotak bawaan di tengah tampilan (padanan non-seret)', async () => {
            fetchMock.mockResolvedValue(reply({ region_id: 9, regions: base.regions }, 201));
            const wrapper = mountEditor({}, makeHistory(), base);
            await flushPromises();

            await wrapper.get('[data-testid="regions-add-center"]').trigger('click');
            await flushPromises();

            const body = calls().at(-1)!.body as { polygon: number[][] };
            // gambar 1920×1080: 30 % × 10 % = 576 × 108, berpusat di tengah gambar
            expect(body.polygon).toEqual([
                [672, 486],
                [1248, 486],
                [1248, 594],
                [672, 594],
            ]);
        });

        it('input angka titik sudut & teks lama mengirim PATCH; seret pegangan juga', async () => {
            fetchMock.mockImplementation((_url: string, init?: RequestInit) => {
                const body = init?.body ? JSON.parse(init.body as string) : {};
                const updated = {
                    ...base.regions[0]!,
                    ...(body.polygon ? { polygon: body.polygon } : {}),
                    ...('text' in body ? { text: body.text } : {}),
                };
                return Promise.resolve(reply({ region_id: 1, regions: [updated, base.regions[1]] }));
            });
            const wrapper = mountEditor({}, makeHistory(), base);
            await flushPromises();
            await wrapper.get('[data-testid="region-1"]').setValue(true);
            expect(canvasProps.value.activeId).toBe(1);

            await wrapper.get('[data-testid="corner-tr-y"]').setValue('95');
            await flushPromises();
            expect(calls().at(-1)).toMatchObject({
                url: '/api/v1/projects/p1/regions/1',
                method: 'PATCH',
                body: {
                    polygon: [
                        [100, 100],
                        [200, 95],
                        [200, 120],
                        [100, 120],
                    ],
                },
            });

            await wrapper.get('[data-testid="corner-bl-x"]').setValue('5000'); // dijepit ke lebar gambar
            await flushPromises();
            expect((calls().at(-1)!.body as { polygon: number[][] }).polygon[3]).toEqual([1920, 120]);

            await wrapper.get('[data-testid="region-text"]').setValue('ATAS SEKALI');
            await wrapper.get('[data-testid="region-text-save"]').trigger('click');
            await flushPromises();
            expect(calls().at(-1)!.body).toEqual({ text: 'ATAS SEKALI' });
            expect(wrapper.get('[data-testid="regions-list"]').text()).toContain('ATAS SEKALI');

            canvasEmit.value?.('region-reshape', 1, poly(0, 0));
            await flushPromises();
            expect(calls().at(-1)!.body).toEqual({ polygon: poly(0, 0) });
        });

        it('galat validasi server tampil di panel dan versi naik agar draf kanvas dibuang', async () => {
            fetchMock.mockResolvedValue(
                reply(
                    { error: { code: 'validation_failed', message: 'Sisi area tidak boleh saling bersilangan.' } },
                    422,
                ),
            );
            const wrapper = mountEditor({}, makeHistory(), base);
            await flushPromises();
            await wrapper.get('[data-testid="region-1"]').setValue(true);
            const version = canvasProps.value.regionsVersion as number;

            canvasEmit.value?.('region-reshape', 1, poly(0, 0));
            await flushPromises();

            expect(wrapper.get('[data-testid="regions-error"]').text()).toBe(
                'Sisi area tidak boleh saling bersilangan.',
            );
            expect(canvasProps.value.regionsVersion).toBe(version + 1);
        });

        it('gabung dua baris jadi blok, lalu pisah kembali; hapus area', async () => {
            const block: TextRegion = {
                ...line(10, 100, 'ATAS\nBAWAH'),
                granularity: 'block',
                score: null,
                polygon: poly(100, 100, 100, 60),
            };
            const inBlock = base.regions.map((r) => ({ ...r, parent_id: 10 }));
            fetchMock
                .mockResolvedValueOnce(reply({ region_id: 10, regions: [block, ...inBlock] }, 201))
                .mockResolvedValueOnce(reply({ region_ids: [1, 2], regions: base.regions }))
                .mockResolvedValueOnce(reply({ regions: [base.regions[1]] }));
            const wrapper = mountEditor({}, makeHistory(), base);
            await flushPromises();
            expect(wrapper.find('[data-testid="regions-merge"]').exists()).toBe(false);

            await wrapper.get('[data-testid="regions-select-all"]').trigger('click');
            await wrapper.get('[data-testid="regions-merge"]').trigger('click');
            await flushPromises();
            expect(calls().at(-1)).toMatchObject({
                url: '/api/v1/projects/p1/regions/merge',
                body: { region_ids: [1, 2] },
            });
            expect((canvasProps.value.regions as CanvasRegion[]).map((r) => [r.id, r.kind])).toEqual([[10, 'block']]);
            expect(wrapper.get('[data-testid="regions-list"]').text()).toContain('Blok: ATAS');
            expect(wrapper.get('[data-testid="region-editor"] h3').text()).toBe('Blok gabungan');

            await wrapper.get('[data-testid="region-split"]').trigger('click');
            await flushPromises();
            expect(calls().at(-1)).toMatchObject({ url: '/api/v1/projects/p1/regions/10/split', method: 'POST' });
            expect((canvasProps.value.regions as CanvasRegion[]).filter((r) => r.selected).map((r) => r.id)).toEqual([
                1, 2,
            ]);

            await wrapper.get('[data-testid="regions-clear"]').trigger('click');
            await wrapper.get('[data-testid="region-1"]').setValue(true);
            await wrapper.get('[data-testid="region-delete"]').trigger('click');
            await flushPromises();
            expect(calls().at(-1)).toMatchObject({ url: '/api/v1/projects/p1/regions/1', method: 'DELETE' });
            expect((canvasProps.value.regions as CanvasRegion[]).map((r) => r.id)).toEqual([2]);
            expect(wrapper.get('[data-testid="regions-notice"]').text()).toBe('Area dihapus.');
        });

        it('kata terpilih: tanpa editor & gabung, dengan petunjuk beralih ke mode Baris', async () => {
            const words: DetectionState = {
                regions: [
                    base.regions[0]!,
                    { ...line(5, 100, 'AT'), granularity: 'word', parent_id: 1 },
                    { ...line(6, 100, 'AS'), granularity: 'word', parent_id: 1 },
                ],
                detect_run: base.detect_run,
            };
            const wrapper = mountEditor({}, makeHistory(), words);
            await flushPromises();
            await wrapper.get('[data-testid="granularity-word"]').setValue(true);
            await wrapper.get('[data-testid="regions-select-all"]').trigger('click');

            expect(wrapper.find('[data-testid="region-editor"]').exists()).toBe(false);
            expect(wrapper.find('[data-testid="regions-merge"]').exists()).toBe(false);
            expect(wrapper.get('[data-testid="regions-words-readonly"]').text()).toBe('Kata tidak dapat diubah.');
        });
    });

    describe('masker teks (T-15)', () => {
        const poly = (y: number): [number, number][] => [
            [100, y],
            [300, y],
            [300, y + 40],
            [100, y + 40],
        ];
        const line = (id: number, y: number, text: string): TextRegion => ({
            id,
            source: 'ocr',
            granularity: 'line',
            parent_id: null,
            polygon: poly(y),
            text,
            score: 0.9,
        });
        const base: DetectionState = {
            regions: [line(1, 100, 'ATAS'), line(2, 300, 'BAWAH')],
            detect_run: makeRun({ type: 'detect', status: 'done', progress: 100 }),
        };
        const reply = (body: unknown, status = 200) => ({
            ok: status < 400,
            status,
            json: () => Promise.resolve(body),
        });
        const maskResult = (ids: number[], dilate: number, low: number[] = []) => ({
            asset_id: `m${dilate}`,
            url: `/api/v1/assets/m${dilate}`,
            width: 1920,
            height: 1080,
            dilate,
            regions: ids.map((id) => ({
                id,
                low_confidence: low.includes(id),
                parts: low.includes(id) ? [] : ['fill', 'outline'],
                background: '#336699',
            })),
        });
        const calls = () =>
            fetchMock.mock.calls.map(([url, init]) => ({
                url: url as string,
                method: (init as RequestInit | undefined)?.method ?? 'GET',
                body: (init as RequestInit | undefined)?.body ? JSON.parse((init as RequestInit).body as string) : null,
            }));
        /** Server tiruan: POST /runs → run antre; GET /runs/{id} → selesai dengan masker untuk params terakhir. */
        function serve(options: { low?: number[]; fail?: boolean } = {}) {
            let n = 0;
            let last: { region_ids: number[]; dilate: number } = { region_ids: [], dilate: 0 };
            fetchMock.mockImplementation((url: string, init?: RequestInit) => {
                if (url.endsWith('/projects/p1/runs')) {
                    last = JSON.parse(init?.body as string).params;
                    n++;
                    return Promise.resolve(
                        reply({ run: makeRun({ id: `k${n}`, type: 'mask', status: 'queued' }) }, 202),
                    );
                }
                if (url.includes('/runs/k')) {
                    const id = url.split('/').at(-1);
                    const run = options.fail
                        ? makeRun({
                              id,
                              type: 'mask',
                              status: 'failed',
                              error: { code: 'vision_busy', message: 'Sibuk.' },
                          })
                        : makeRun({
                              id,
                              type: 'mask',
                              status: 'done',
                              progress: 100,
                              result: maskResult(last.region_ids, last.dilate, options.low),
                          });
                    return Promise.resolve(reply({ run }));
                }
                if (url.endsWith('/settings')) return Promise.resolve(reply({ settings: { mask_dilate: 6 } }));
                return Promise.resolve(reply({}));
            });
        }
        const runPosts = () => calls().filter((c) => c.url === '/api/v1/projects/p1/runs');

        beforeEach(() => renderMaskMock.mockClear());

        it('menampilkan masker area terpilih di kanvas beserta ringkasan dan area yang memakai kotak', async () => {
            serve({ low: [2] });
            const wrapper = mountEditor({}, makeHistory(), base);
            await flushPromises();
            await wrapper.get('[data-testid="regions-select-all"]').trigger('click');
            await wrapper.get('[data-testid="mask-visible"]').setValue(true);

            await vi.waitFor(() => expect(canvasProps.value.mask).not.toBeNull());
            expect(runPosts()).toHaveLength(1);
            expect(runPosts()[0]?.body).toEqual({ type: 'mask', params: { region_ids: [1, 2], dilate: 3 } });
            expect(renderMaskMock).toHaveBeenLastCalledWith('/api/v1/assets/m3', 'red', 'fill');
            expect(wrapper.get('[data-testid="mask-status"]').text()).toBe(
                'Masker siap untuk 2 area (pelebaran 3 px).',
            );
            expect(wrapper.get('[data-testid="mask-low"]').text()).toContain('1 area memakai kotak penuh');
            expect(
                wrapper
                    .get('[data-testid="mask-low"]')
                    .findAll('li')
                    .map((li) => li.text()),
            ).toEqual(['BAWAH']);

            // Warna & gaya hanya mewarnai ulang, tanpa run baru.
            await wrapper.get('[data-testid="mask-color"]').setValue('blue');
            await wrapper.get('[data-testid="mask-style"]').setValue('hatch');
            await vi.waitFor(() =>
                expect(renderMaskMock).toHaveBeenLastCalledWith('/api/v1/assets/m3', 'blue', 'hatch'),
            );
            expect(runPosts()).toHaveLength(1);
            expect(window.localStorage.getItem('menimpa.mask.color')).toBe('blue');

            await wrapper.get('[data-testid="mask-visible"]').setValue(false);
            await vi.waitFor(() => expect(canvasProps.value.mask).toBeNull());
            expect(wrapper.get('[data-testid="mask-status"]').text()).toBe('');
        });

        it('tanpa area terpilih tidak membuat run dan meminta memilih area', async () => {
            serve();
            const wrapper = mountEditor({}, makeHistory(), base);
            await flushPromises();
            await wrapper.get('[data-testid="mask-visible"]').setValue(true);
            await new Promise((r) => setTimeout(r, 350));
            await flushPromises();

            expect(runPosts()).toHaveLength(0);
            expect(wrapper.get('[data-testid="mask-status"]').text()).toBe(
                'Pilih area teks dulu untuk melihat maskernya.',
            );
            expect(canvasProps.value.mask).toBeNull();
        });

        it('mengubah pelebaran menyimpan pengaturan dan membuat masker ulang', async () => {
            serve();
            const wrapper = mountEditor({}, makeHistory(), base);
            await flushPromises();
            canvasEmit.value?.('region-click', 1, false);
            await wrapper.get('[data-testid="mask-visible"]').setValue(true);
            await vi.waitFor(() => expect(runPosts()).toHaveLength(1));

            const input = wrapper.get('[data-testid="mask-dilate"]');
            await input.setValue('40');
            await input.trigger('change');
            expect((input.element as HTMLInputElement).value).toBe('32'); // dijepit ke batas

            await vi.waitFor(() => expect(runPosts()).toHaveLength(2));
            expect(runPosts()[1]?.body.params).toEqual({ region_ids: [1], dilate: 32 });
            expect(calls().find((c) => c.url === '/api/v1/settings')).toMatchObject({
                method: 'PATCH',
                body: { mask_dilate: 32 },
            });
            await vi.waitFor(() =>
                expect(wrapper.get('[data-testid="mask-status"]').text()).toBe(
                    'Masker siap untuk 1 area (pelebaran 32 px).',
                ),
            );
        });

        it('run gagal menampilkan galat dan tombol buat ulang', async () => {
            serve({ fail: true });
            const wrapper = mountEditor({}, makeHistory(), base);
            await flushPromises();
            canvasEmit.value?.('region-click', 2, false);
            await wrapper.get('[data-testid="mask-visible"]').setValue(true);

            await vi.waitFor(() => expect(wrapper.find('[data-testid="mask-error"]').exists()).toBe(true));
            expect(wrapper.get('[data-testid="mask-error"]').text()).toBe('Sibuk.');
            expect(canvasProps.value.mask).toBeNull();

            serve();
            await wrapper.get('[data-testid="mask-retry"]').trigger('click');
            await vi.waitFor(() => expect(canvasProps.value.mask).not.toBeNull());
            expect(wrapper.find('[data-testid="mask-error"]').exists()).toBe(false);
        });
    });
    describe('hapus teks (T-16)', () => {
        const line = (id: number, y: number, text: string): TextRegion => ({
            id,
            source: 'ocr',
            granularity: 'line',
            parent_id: null,
            polygon: [
                [100, y],
                [300, y],
                [300, y + 40],
                [100, y + 40],
            ],
            text,
            score: 0.9,
        });
        const base: DetectionState = {
            regions: [line(1, 100, 'ATAS'), line(2, 300, 'BAWAH')],
            detect_run: makeRun({ type: 'detect', status: 'done', progress: 100 }),
        };
        const reply = (body: unknown, status = 200) => ({
            ok: status < 400,
            status,
            json: () => Promise.resolve(body),
        });
        const erased = makeHistory({
            seq: 2,
            action: 'erase',
            document: {
                ...makeDocument(),
                patches: [{ assetId: 'pa', x: 10, y: 10, source: 'cv', maskAssetId: 'ma' }],
            },
            undo: { available: true, action: 'erase', steps: 1 },
        });
        const refined = makeHistory({
            seq: 3,
            action: 'refine',
            document: {
                ...makeDocument(),
                patches: [{ assetId: 'pl', x: 10, y: 10, source: 'lama', maskAssetId: 'ma' }],
            },
            undo: { available: true, action: 'refine', steps: 2 },
        });
        const posts = () =>
            fetchMock.mock.calls
                .filter(([url, init]) => url === '/api/v1/projects/p1/runs' && (init as RequestInit)?.method === 'POST')
                .map(([, init]) => JSON.parse((init as RequestInit).body as string));

        /**
         * Server tiruan: POST erase → run; GET erase → selesai dengan 1 run refine; GET refine → `refine`
         * (berhenti di `running` sampai `release()` dipanggil); GET proyek → riwayat terbaru.
         */
        function serve(refine: 'done' | 'superseded' | 'failed' = 'done') {
            let history = makeHistory();
            let released = false;
            fetchMock.mockImplementation((url: string, init?: RequestInit) => {
                if (url === '/api/v1/projects/p1/runs' && init?.method === 'POST') {
                    return Promise.resolve(reply({ run: makeRun({ id: 'e1', type: 'erase', status: 'queued' }) }, 202));
                }
                if (url.endsWith('/runs/e1')) {
                    history = erased;
                    const result = {
                        revision: 2,
                        patches: 1,
                        regions: [],
                        detected_lines: null,
                        refine_run_ids: ['r1'],
                    };
                    return Promise.resolve(
                        reply({ run: makeRun({ id: 'e1', type: 'erase', status: 'done', progress: 100, result }) }),
                    );
                }
                if (url.endsWith('/runs/r1')) {
                    if (!released)
                        return Promise.resolve(
                            reply({ run: makeRun({ id: 'r1', type: 'refine', status: 'running' }) }),
                        );
                    if (refine === 'done') history = refined;
                    const error = refine === 'failed' ? { code: 'vision_busy', message: 'Sibuk.' } : null;
                    return Promise.resolve(
                        reply({ run: makeRun({ id: 'r1', type: 'refine', status: refine, error }) }),
                    );
                }
                if (url === '/api/v1/projects/p1') return Promise.resolve(reply({ history }));
                return Promise.resolve(reply({}));
            });
            return { release: () => (released = true) };
        }

        it('metode per area, hasil cepat tampil lalu diganti hasil LaMa dengan indikator "sedang dihaluskan…"', async () => {
            vi.useFakeTimers({ shouldAdvanceTime: true });
            try {
                const server = serve();
                const wrapper = mountEditor({}, makeHistory(), base);
                await flushPromises();
                expect(wrapper.get('[data-testid="erase-pick"]').text()).toBe('Pilih area teks untuk dihapus.');
                expect(wrapper.get('[data-testid="erase-selected"]').attributes('disabled')).toBeDefined();

                await wrapper.get('[data-testid="regions-select-all"]').trigger('click');
                const second = wrapper.get('[data-testid="erase-method-2"]');
                expect(second.attributes('aria-label')).toBeUndefined();
                expect(wrapper.get('label[for="erase-method-2"]').text()).toContain('Metode untuk BAWAH');
                await second.setValue('flat');
                // Warna rata dipilih: pengaturan warna muncul (otomatis bawaan), lalu pilih warna sendiri.
                await wrapper.get('[data-testid="erase-flat-auto"]').setValue(false);
                await wrapper.get('[data-testid="erase-flat-color"]').setValue('#FF0000');
                await wrapper.get('[data-testid="erase-flat-color"]').trigger('change');

                await wrapper.get('[data-testid="erase-selected"]').trigger('click');
                await vi.waitFor(() => expect(canvasProps.value.document).toEqual(erased.document));
                expect(posts()[0]).toEqual({
                    type: 'erase',
                    params: {
                        regions: [
                            { id: 1, method: 'auto' },
                            { id: 2, method: 'flat', color: '#ff0000' },
                        ],
                    },
                });
                expect(wrapper.get('[data-testid="erase-status"]').text()).toBe('Teks dihapus (1 tambalan).');
                expect(wrapper.get('[data-testid="erase-refining"]').text()).toBe('Sedang dihaluskan… (1)');
                expect(wrapper.get('[data-testid="refining-badge"]').attributes('aria-hidden')).toBe('true');

                server.release();
                await vi.advanceTimersByTimeAsync(5000);
                await vi.waitFor(() => expect(canvasProps.value.document).toEqual(refined.document));
                expect(wrapper.find('[data-testid="erase-refining"]').exists()).toBe(false);
                expect(wrapper.find('[data-testid="refining-badge"]').exists()).toBe(false);
                expect(wrapper.get('[data-testid="erase-status"]').text()).toBe('Hasil hapus sudah dihaluskan.');
            } finally {
                vi.useRealTimers();
            }
        });

        it('Hapus semua teks memakai metode pilihannya; refine yang dilewati diberitahukan', async () => {
            vi.useFakeTimers({ shouldAdvanceTime: true });
            try {
                const server = serve('superseded');
                const wrapper = mountEditor({}, makeHistory(), base);
                await flushPromises();
                await wrapper.get('[data-testid="erase-all-method"]').setValue('cv');
                await wrapper.get('[data-testid="erase-all"]').trigger('click');
                await vi.waitFor(() => expect(canvasProps.value.document).toEqual(erased.document));
                expect(posts()[0]).toEqual({ type: 'erase', params: { all: true, method: 'cv' } });

                server.release();
                await vi.advanceTimersByTimeAsync(5000);
                await vi.waitFor(() =>
                    expect(wrapper.get('[data-testid="erase-status"]').text()).toBe(
                        'Penghalusan dilewati karena area sudah diubah.',
                    ),
                );
                expect(canvasProps.value.document).toEqual(erased.document);
            } finally {
                vi.useRealTimers();
            }
        });

        it('melanjutkan indikator penghalusan setelah muat ulang halaman', async () => {
            vi.useFakeTimers({ shouldAdvanceTime: true });
            try {
                const server = serve('failed');
                const wrapper = mountEditor({}, erased, base, true, {
                    erase_run: null,
                    refine_runs: [makeRun({ id: 'r1', type: 'refine', status: 'queued' })],
                });
                await flushPromises();
                expect(wrapper.get('[data-testid="erase-refining"]').text()).toBe('Sedang dihaluskan… (1)');

                server.release();
                await vi.advanceTimersByTimeAsync(5000);
                await vi.waitFor(() =>
                    expect(wrapper.get('[data-testid="erase-status"]').text()).toBe('Penghalusan gagal. Sibuk.'),
                );
                expect(wrapper.find('[data-testid="erase-refining"]').exists()).toBe(false);
            } finally {
                vi.useRealTimers();
            }
        });
    });
    describe('kuas masker (T-17)', () => {
        const reply = (body: unknown, status = 200) => ({
            ok: status < 400,
            status,
            json: () => Promise.resolve(body),
        });
        const erased = makeHistory({
            seq: 2,
            action: 'erase',
            document: {
                ...makeDocument(),
                patches: [{ assetId: 'pa', x: 10, y: 10, source: 'cv', maskAssetId: 'ma' }],
            },
            undo: { available: true, action: 'erase', steps: 1 },
        });

        /** Server tiruan: unggah masker → asset baru; revisi → riwayat dengan dokumen kiriman; run erase_mask. */
        function serve() {
            let history: HistoryState = erased;
            let uploads = 0;
            const sent: { url: string; init?: RequestInit }[] = [];
            fetchMock.mockImplementation((url: string, init?: RequestInit) => {
                sent.push({ url, init });
                if (url === '/api/v1/projects/p1/masks') {
                    uploads++;
                    const id = `m${uploads}`;
                    return Promise.resolve(
                        reply({ asset: { id, width: 1920, height: 1080, url: `/api/v1/assets/${id}` } }, 201),
                    );
                }
                if (url === '/api/v1/projects/p1/revisions') {
                    const body = JSON.parse(init!.body as string);
                    history = makeHistory({
                        seq: history.seq + 1,
                        action: body.action,
                        document: body.document,
                        undo: { available: true, action: body.action, steps: history.seq },
                    });
                    return Promise.resolve(reply({ history }, 201));
                }
                if (url === '/api/v1/projects/p1/runs' && init?.method === 'POST') {
                    return Promise.resolve(
                        reply({ run: makeRun({ id: 'x1', type: 'erase_mask', status: 'queued' }) }, 202),
                    );
                }
                if (url.endsWith('/runs/x1')) {
                    history = makeHistory({
                        seq: history.seq + 1,
                        action: 'erase_mask',
                        document: {
                            ...history.document,
                            mask: {
                                assetId: history.document.mask!.assetId,
                                appliedAssetId: history.document.mask!.assetId,
                            },
                        },
                    });
                    const result = {
                        revision: history.seq,
                        patches: 1,
                        restores: 1,
                        changed: null,
                        refine_run_ids: [],
                    };
                    return Promise.resolve(
                        reply({
                            run: makeRun({ id: 'x1', type: 'erase_mask', status: 'done', progress: 100, result }),
                        }),
                    );
                }
                if (url === '/api/v1/projects/p1') return Promise.resolve(reply({ history }));
                return Promise.resolve(reply({}));
            });
            return { sent, latest: () => history };
        }

        const form = (init?: RequestInit) => init?.body as FormData;
        beforeEach(() => window.localStorage.clear()); // ukuran kuas disimpan di browser

        it('sapuan Tambah diunggah lalu jadi satu langkah riwayat; Hapus ulang memakai metode pilihan', async () => {
            const server = serve();
            const wrapper = mountEditor({}, erased);
            await flushPromises();
            expect(wrapper.get('[data-testid="brush-mask-status"]').text()).toBe('Masker sama.');
            expect(wrapper.get('[data-testid="brush-rerun"]').attributes('disabled')).toBeDefined();

            await wrapper.get('[data-testid="brush-tool-add"]').setValue(true);
            await wrapper.get('[data-testid="brush-size"]').setValue(40);
            await wrapper.get('[data-testid="brush-size"]').trigger('change');
            await flushPromises();
            expect(canvasProps.value.brush).toEqual({ tool: 'add', size: 40 });
            await vi.waitFor(() => expect(canvasProps.value.mask).not.toBeNull()); // masker hapus dimuat

            canvasEmit.value!('brush-stroke', [
                [10, 10],
                [60, 12],
            ]);
            await vi.waitFor(() =>
                expect(wrapper.get('[data-testid="brush-status"]').text()).toBe('Sapuan tersimpan.'),
            );
            const upload = server.sent.find((r) => r.url === '/api/v1/projects/p1/masks')!;
            expect(form(upload.init).get('purpose')).toBe('erase');
            expect(form(upload.init).get('x')).toBeNull();
            const revision = JSON.parse(server.sent.find((r) => r.url.endsWith('/revisions'))!.init!.body as string);
            expect(revision.action).toBe('mask.add');
            expect(revision.document.mask).toEqual({ assetId: 'm1', appliedAssetId: null });
            expect(revision.document.patches).toEqual(erased.document.patches);
            expect(brushCanvas.painted).toContain('stroke');

            expect(wrapper.get('[data-testid="brush-mask-status"]').text()).toBe('Masker sudah diubah.');
            await wrapper.get('[data-testid="brush-rerun-method"]').setValue('cv');
            await wrapper.get('[data-testid="brush-rerun"]').trigger('click');
            await vi.waitFor(() =>
                expect(wrapper.get('[data-testid="brush-status"]').text()).toBe(
                    'Dihapus ulang (1 tambalan, 1 dipulihkan).',
                ),
            );
            const run = server.sent.find((r) => r.url === '/api/v1/projects/p1/runs')!;
            expect(JSON.parse(run.init!.body as string)).toEqual({ type: 'erase_mask', params: { method: 'cv' } });
            expect(wrapper.get('[data-testid="brush-mask-status"]').text()).toBe('Masker sama.');
            expect(wrapper.get('[data-testid="brush-rerun"]').attributes('disabled')).toBeDefined();
        });

        it('Pulihkan dengan kotak angka: potongan diunggah di posisinya dan ditambahkan sebagai lapisan restore', async () => {
            const server = serve();
            const wrapper = mountEditor({}, erased);
            await flushPromises();

            await wrapper.get('[data-testid="brush-rect-apply"]').trigger('click');
            expect(wrapper.get('[data-testid="brush-rect-error"]').text()).toBe('Pilih alat dulu.');

            await wrapper.get('[data-testid="brush-tool-restore"]').setValue(true);
            await wrapper.get('[data-testid="brush-rect-x"]').setValue(1900);
            await wrapper.get('[data-testid="brush-rect-y"]').setValue(20);
            await wrapper.get('[data-testid="brush-rect-width"]').setValue(50);
            await wrapper.get('[data-testid="brush-rect-height"]').setValue(30);
            await wrapper.get('[data-testid="brush-rect-apply"]').trigger('click');
            await vi.waitFor(() =>
                expect(wrapper.get('[data-testid="brush-status"]').text()).toBe('Sapuan tersimpan.'),
            );

            const upload = form(server.sent.find((r) => r.url === '/api/v1/projects/p1/masks')!.init);
            // Kotak dipotong ke tepi gambar 1920 px.
            expect([upload.get('purpose'), upload.get('x'), upload.get('y')]).toEqual(['restore', '1900', '20']);
            expect(await (upload.get('image') as Blob).text()).toBe('png 20x30');
            expect(server.latest().action).toBe('mask.restore');
            expect(server.latest().document.patches.at(-1)).toEqual({
                assetId: 'm1',
                x: 1900,
                y: 20,
                source: 'restore',
                maskAssetId: null,
            });
            expect(canvasProps.value.document).toEqual(server.latest().document);
            expect(wrapper.find('[data-testid="brush-rect-error"]').exists()).toBe(false);
        });

        it('memilih kuas mematikan mode gambar area; Esc mematikan kuas', async () => {
            serve();
            const wrapper = mountEditor({}, erased, {
                regions: [],
                detect_run: makeRun({ type: 'detect', status: 'done', progress: 100 }),
            });
            await flushPromises();
            await wrapper.get('[data-testid="regions-add-manual"]').trigger('click');
            expect(canvasProps.value.drawing).toBe(true);
            await wrapper.get('[data-testid="brush-tool-subtract"]').setValue(true);
            expect(canvasProps.value.brush).toEqual({ tool: 'subtract', size: 24 });
            expect(canvasProps.value.drawing).toBe(false);

            window.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape' }));
            await flushPromises();
            expect(canvasProps.value.brush).toBeNull();
            expect((wrapper.get('[data-testid="brush-tool-off"]').element as HTMLInputElement).checked).toBe(true);
        });
    });

    describe('timpa teks (T-20)', () => {
        const region: TextRegion = {
            id: 7,
            source: 'ocr',
            granularity: 'line',
            parent_id: null,
            polygon: [
                [100, 100],
                [300, 100],
                [300, 140],
                [100, 140],
            ],
            text: 'HALO',
            score: 0.9,
        };
        const detection: DetectionState = {
            regions: [region],
            detect_run: makeRun({ type: 'detect', status: 'done', progress: 100 }),
        };
        const reply = (body: unknown, status = 200) => ({
            ok: status < 400,
            status,
            json: () => Promise.resolve(body),
        });
        const styled = makeHistory({
            seq: 2,
            action: 'style',
            document: {
                ...makeDocument(),
                textLayers: [
                    {
                        id: 'tl_abcdefghijkl',
                        regionIds: [7],
                        text: 'HALO',
                        font: { id: 'anton-regular', candidates: [], rankSource: 'local' },
                        fill: '#ffffff',
                        stroke: { color: '#000000', width: 3 },
                        shadow: null,
                        quad: [
                            [100, 100],
                            [300, 100],
                            [300, 140],
                            [100, 140],
                        ],
                        align: 'center',
                        uppercase: true,
                        tracking: 0,
                        lineHeight: 1.1,
                        fit: { mode: 'auto', minSize: 12, size: 40 },
                        texture: { enabled: true, strength: 0.8 },
                        renderAssetId: null,
                    },
                ],
            },
            undo: { available: true, action: 'style', steps: 1 },
        });

        function serve(outcome: 'done' | 'failed' = 'done') {
            let history = makeHistory();
            fetchMock.mockImplementation((url: string, init?: RequestInit) => {
                if (url === '/api/v1/projects/p1/runs' && init?.method === 'POST') {
                    return Promise.resolve(reply({ run: makeRun({ id: 's1', type: 'style', status: 'queued' }) }, 202));
                }
                if (url.endsWith('/runs/s1')) {
                    if (outcome === 'failed') {
                        const error = { code: 'text_layers_full', message: 'Lapisan teks penuh.' };
                        return Promise.resolve(
                            reply({ run: makeRun({ id: 's1', type: 'style', status: 'failed', error }) }),
                        );
                    }
                    history = styled;
                    const result = {
                        revision: 2,
                        layers: [
                            {
                                region_id: 7,
                                layer_id: 'tl_abcdefghijkl',
                                created: true,
                                low_confidence: true,
                                reason: 'no_contrast',
                            },
                        ],
                    };
                    return Promise.resolve(
                        reply({ run: makeRun({ id: 's1', type: 'style', status: 'done', progress: 100, result }) }),
                    );
                }
                if (url === '/api/v1/projects/p1') return Promise.resolve(reply({ history }));
                return Promise.resolve(reply({}));
            });
        }
        const posts = () =>
            fetchMock.mock.calls
                .filter(([url, init]) => url === '/api/v1/projects/p1/runs' && (init as RequestInit)?.method === 'POST')
                .map(([, init]) => JSON.parse((init as RequestInit).body as string));

        it('menimpa area terpilih: run style, dokumen dimuat ulang, lapisan & gayanya tampil', async () => {
            vi.useFakeTimers({ shouldAdvanceTime: true });
            try {
                serve();
                const wrapper = mountEditor({}, makeHistory(), detection);
                await flushPromises();
                expect(wrapper.get('[data-testid="layers-overwrite"]').attributes('disabled')).toBeDefined();
                expect(wrapper.find('[data-testid="layers-empty"]').exists()).toBe(true);

                await wrapper.get('[data-testid="regions-select-all"]').trigger('click');
                await wrapper.get('[data-testid="layers-overwrite"]').trigger('click');
                await vi.advanceTimersByTimeAsync(5000);
                await flushPromises();

                expect(posts()).toContainEqual({ type: 'style', params: { region_ids: [7] } });
                const item = wrapper.get('[data-testid="layer-tl_abcdefghijkl"]');
                expect(item.text()).toContain('HALO');
                expect(item.get('[data-testid="layer-stroke"]').text()).toBe('#000000, 3 px');
                expect(item.get('[data-testid="layer-shadow"]').text()).toBe('tidak ada');
                expect(item.get('[data-testid="layer-rotation"]').text()).toBe('0°');
                expect(item.get('[data-testid="layer-align"]').text()).toBe('tengah');
                expect(wrapper.get('[data-testid="layers-status"]').text()).toBe(
                    'Gaya terbaca: 1 lapisan baru, 0 diperbarui. Gaya 1 lapisan kurang yakin.',
                );
                expect((canvasProps.value.document as { textLayers: unknown[] }).textLayers).toHaveLength(1);
            } finally {
                vi.useRealTimers();
            }
        });

        it('menampilkan pesan galat run', async () => {
            vi.useFakeTimers({ shouldAdvanceTime: true });
            try {
                serve('failed');
                const wrapper = mountEditor({}, makeHistory(), detection);
                await flushPromises();
                await wrapper.get('[data-testid="regions-select-all"]').trigger('click');
                await wrapper.get('[data-testid="layers-overwrite"]').trigger('click');
                await vi.advanceTimersByTimeAsync(5000);
                await flushPromises();

                expect(wrapper.get('[data-testid="layers-error"]').text()).toBe('Lapisan teks penuh.');
                expect(wrapper.find('[data-testid="layers-empty"]').exists()).toBe(true);
            } finally {
                vi.useRealTimers();
            }
        });
    });
});
