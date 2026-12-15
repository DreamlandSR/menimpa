import { editorStrings, makeHistory } from '@/components/__tests__/editorFixtures';
import LabelPanel from '@/components/editor/LabelPanel.vue';
import { useEditorDocument } from '@/stores/editorDocument';
import { flushPromises, mount } from '@vue/test-utils';
import { createPinia, setActivePinia } from 'pinia';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

const fetchMock = vi.fn();

beforeEach(() => {
    setActivePinia(createPinia());
    fetchMock.mockReset();
    vi.stubGlobal('fetch', fetchMock);
});

afterEach(() => {
    vi.unstubAllGlobals();
});

function okHistory(history: ReturnType<typeof makeHistory>) {
    return Promise.resolve(
        new Response(JSON.stringify({ history }), {
            status: 200,
            headers: { 'Content-Type': 'application/json' },
        }),
    );
}

describe('LabelPanel (T-26)', () => {
    it('mengubah pojok, ukuran (min 10 px & 1,5%), opasitas (min 30%), dan teks label', async () => {
        const store = useEditorDocument();
        const initial = makeHistory();
        store.init('proj-1', initial, editorStrings);

        fetchMock.mockImplementation((_url, init) => {
            const body = JSON.parse(String(init?.body ?? '{}'));
            return okHistory(makeHistory({ seq: 2, document: body.document, action: body.action }));
        });

        const wrapper = mount(LabelPanel, {
            props: {
                strings: editorStrings.label_panel,
                labelTexts: editorStrings.label_texts,
                image: { width: 800, height: 400 },
            },
        });

        await wrapper.get('[data-testid="label-corner-tl"]').trigger('click');
        await wrapper.vm.$nextTick();
        expect(store.document?.label.anchor).toBe('tl');
        expect(store.document?.label.x).toBe(0.02);
        expect(store.document?.label.y).toBe(0.02);

        // Input ukuran di bawah batas (0.5%) dijepit ke min (2.5% = 10 px pada tinggi 400).
        const sizeInput = wrapper.get('[data-testid="label-size-input"]');
        await sizeInput.setValue('0.5');
        await sizeInput.trigger('change');
        expect(store.document?.label.size).toBeGreaterThanOrEqual(0.025);

        // Input opasitas di bawah 30% dijepit ke 0.3.
        const opacityInput = wrapper.get('[data-testid="label-opacity-input"]');
        await opacityInput.setValue('10');
        await opacityInput.trigger('change');
        expect(store.document?.label.opacity).toBe(0.3);

        // Ubah teks label dari daftar tetap.
        const select = wrapper.get('[data-testid="label-text-key"]');
        await select.setValue('parodi');
        expect(store.document?.label.textKey).toBe('parodi');
        await flushPromises();
    });

    it('mewajibkan centang pernyataan sebelum memanggil POST /label/disable', async () => {
        const store = useEditorDocument();
        store.init('proj-1', makeHistory(), editorStrings);

        fetchMock.mockImplementation(() => {
            const disabled = makeHistory({ seq: 2, action: 'label.disable' });
            disabled.document.label.enabled = false;
            return okHistory(disabled);
        });

        const wrapper = mount(LabelPanel, {
            props: {
                strings: editorStrings.label_panel,
                labelTexts: editorStrings.label_texts,
                image: { width: 800, height: 600 },
            },
        });

        await wrapper.get('[data-testid="label-disable-open"]').trigger('click');

        // Klik konfirmasi tanpa mencentang -> tampil error, tidak ada panggilan API.
        await wrapper.get('dialog form').trigger('submit');
        expect(wrapper.find('[data-testid="label-disable-error"]').exists()).toBe(true);
        expect(fetchMock).not.toHaveBeenCalled();

        // Centang lalu konfirmasi -> panggil /label/disable dan tampilkan status nonaktif.
        await wrapper.get('[data-testid="label-disable-consent"]').setValue(true);
        await wrapper.get('dialog form').trigger('submit');
        await flushPromises();
        await vi.waitFor(() => {
            expect(fetchMock).toHaveBeenCalledTimes(1);
            expect(store.document?.label.enabled).toBe(false);
        });

        const url = fetchMock.mock.calls[0]?.[0];
        expect(url).toBe('/api/v1/projects/proj-1/label/disable');
        expect(store.document?.label.enabled).toBe(false);
        expect(wrapper.find('[data-testid="label-disabled-notice"]').exists()).toBe(true);
    });
});
