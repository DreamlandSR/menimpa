import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { editorStrings, makeDocument, makeHistory } from '@/components/__tests__/editorFixtures';
import { makeProject, projectStrings } from '@/components/__tests__/fixtures';
import type { HistoryState } from '@/types/editor';
import { createPinia } from 'pinia';
import { defineComponent, h } from 'vue';
import Editor from '../Editor.vue';

vi.mock('@inertiajs/vue3', () => ({
    Head: { name: 'Head', render: () => null },
    Link: {
        name: 'Link',
        props: {
            imageUrl: String,
            imageWidth: Number,
            imageHeight: Number,
            document: Object,
            labelText: String,
            view: Object,
            compareMode: String,
            split: Number,
            showOriginal: Boolean,
            canvasLabel: String,
        },
        template: '<a :href="href"><slot /></a>',
    },
}));

// jsdom tidak punya canvas: kanvas Konva diganti tiruan yang mencatat props terakhir.
const canvasProps: { value: Record<string, unknown> } = { value: {} };
vi.mock('@/components/editor/EditorCanvas.vue', () => ({
    default: defineComponent({
        name: 'EditorCanvasStub',
        inheritAttrs: false,
        props: [
            'imageUrl',
            'imageWidth',
            'imageHeight',
            'document',
            'labelText',
            'view',
            'compareMode',
            'split',
            'showOriginal',
            'canvasLabel',
        ],
        emits: ['update:view', 'resize', 'image-state'],
        setup(props, { emit }) {
            canvasProps.value = props;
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

function mountEditor(overrides = {}, history: HistoryState = makeHistory()) {
    return mount(Editor, {
        props: { project: makeProject(overrides), history, strings: projectStrings, editorStrings },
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
});
