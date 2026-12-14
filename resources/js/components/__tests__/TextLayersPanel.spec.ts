import { editorStrings, makeHistory } from '@/components/__tests__/editorFixtures';
import { fontsStrings, sampleFonts } from '@/components/__tests__/fontFixtures';
import { runStrings } from '@/components/__tests__/runFixtures';
import TextLayersPanel from '@/components/editor/TextLayersPanel.vue';
import { useEditorDocument } from '@/stores/editorDocument';
import { useRegions } from '@/stores/regions';
import { useTextStyle } from '@/stores/textStyle';
import type { TextLayer } from '@/types/document';
import { flushPromises, mount } from '@vue/test-utils';
import { createPinia, setActivePinia } from 'pinia';
import { beforeEach, describe, expect, it, vi } from 'vitest';

const fetchMock = vi.fn();

function makeLayer(over: Partial<TextLayer> = {}): TextLayer {
    return {
        id: 'tl_1',
        regionIds: [1],
        text: 'HALO',
        quad: [
            [10, 10],
            [110, 10],
            [110, 50],
            [10, 50],
        ],
        font: {
            id: 'anton-regular',
            candidates: ['anton-regular', 'oswald-regular', 'tinos-regular'],
            rankSource: 'local',
        },
        fill: '#ffffff',
        stroke: { color: '#000000', width: 3 },
        shadow: null,
        align: 'center',
        uppercase: true,
        tracking: 0,
        lineHeight: 1.1,
        fit: { mode: 'auto', minSize: 12, size: 32 },
        texture: { enabled: true, strength: 0.8 },
        renderAssetId: null,
        ...over,
    };
}

describe('TextLayersPanel (T-21)', () => {
    beforeEach(() => {
        setActivePinia(createPinia());
        fetchMock.mockReset();
        vi.stubGlobal('fetch', fetchMock);
        vi.stubGlobal(
            'FontFace',
            class {
                family: string;
                constructor(family: string) {
                    this.family = family;
                }
                load() {
                    return Promise.resolve(this);
                }
            },
        );
        Object.defineProperty(document, 'fonts', {
            configurable: true,
            value: { add: vi.fn(), check: () => false },
        });
    });

    it('menampilkan kandidat font dengan pratinjau, peringatan keyakinan rendah, dan pemilih pustaka', async () => {
        const layer = makeLayer();
        const history = makeHistory();
        history.document.textLayers = [layer];
        const editor = useEditorDocument();
        editor.init('p1', history, editorStrings);
        useRegions().init('p1', { regions: [], detect_run: null });
        const style = useTextStyle();
        style.init('p1', null);
        style.fontLowConfidence = { tl_1: true };

        const updatedHistory = makeHistory();
        updatedHistory.seq = 2;
        updatedHistory.document.textLayers = [{ ...layer, font: { ...layer.font, id: 'tinos-regular' } }];
        fetchMock.mockResolvedValue(
            new Response(JSON.stringify({ history: updatedHistory }), {
                status: 200,
                headers: { 'Content-Type': 'application/json' },
            }),
        );

        const wrapper = mount(TextLayersPanel, {
            props: {
                strings: editorStrings.layers,
                runStrings,
                fonts: sampleFonts,
                fontStrings: fontsStrings,
            },
        });

        expect(wrapper.get('[data-testid="layer-font-low-confidence"]').text()).toContain('Keyakinan rendah');
        const candidates = wrapper.findAll('[data-testid="layer-font-candidates"] > li');
        expect(candidates).toHaveLength(3);
        expect(wrapper.get('[data-testid="layer-font-candidate-anton-regular"]').attributes('aria-pressed')).toBe(
            'true',
        );

        await wrapper.get('[data-testid="layer-font-candidate-tinos-regular"]').trigger('click');
        await flushPromises();
        expect(fetchMock).toHaveBeenCalledTimes(1);
        expect(editor.document?.textLayers[0]?.font.id).toBe('tinos-regular');

        await wrapper.get('[data-testid="layer-font-pick-other"]').trigger('click');
        expect(wrapper.find('[data-testid="font-picker"]').exists()).toBe(true);
    });

    it('menyunting teks, atribut gaya, posisi/rotasi, pipet, dan peringatan overflow/glif (T-22)', async () => {
        const layer = makeLayer({
            text: 'KATA SANGAT PANJANG ☕',
            quad: [
                [10, 10],
                [60, 10],
                [60, 30],
                [10, 30],
            ],
            fit: { mode: 'auto', minSize: 16, size: 16 },
        });
        const history = makeHistory();
        history.document.textLayers = [layer];
        const editor = useEditorDocument();
        editor.init('p1', history, editorStrings);
        useRegions().init('p1', { regions: [], detect_run: null });
        const style = useTextStyle();
        style.init('p1', null);

        let seq = history.seq;
        fetchMock.mockImplementation((_url: string, init?: RequestInit) => {
            const sent = JSON.parse(String(init?.body ?? '{}'));
            seq += 1;
            return Promise.resolve(
                new Response(JSON.stringify({ history: { ...history, seq, document: sent.document } }), {
                    status: 200,
                    headers: { 'Content-Type': 'application/json' },
                }),
            );
        });

        const wrapper = mount(TextLayersPanel, {
            props: {
                strings: editorStrings.layers,
                runStrings,
                fonts: sampleFonts,
                fontStrings: fontsStrings,
            },
        });

        await wrapper.get('[data-testid="layer-edit-toggle-tl_1"]').trigger('click');
        expect(wrapper.find('[data-testid="layer-editor-tl_1"]').exists()).toBe(true);
        expect(wrapper.get('[data-testid="layer-fit-overflow"]').text()).toContain('16 px');
        expect(wrapper.get('[data-testid="layer-missing-glyphs"]').text()).toContain('☕');

        await wrapper.get('[data-testid="layer-input-align-left"]').trigger('click');
        await flushPromises();
        expect(editor.document?.textLayers[0]?.align).toBe('left');

        await wrapper.get('[data-testid="layer-eyedropper-fill"]').trigger('click');
        expect(style.eyedropper).toEqual({ layerId: 'tl_1', field: 'fill' });
        expect(wrapper.find('[data-testid="layer-eyedropper-hint"]').exists()).toBe(true);

        await style.applyEyedropper('#123456');
        await flushPromises();
        expect(editor.document?.textLayers[0]?.fill).toBe('#123456');
        expect(style.eyedropper).toBeNull();

        await wrapper.get('[data-testid="layer-input-rotation"]').setValue('12');
        await flushPromises();
        expect(editor.document?.textLayers[0]?.quad[1]).not.toEqual([60, 10]);

        await wrapper.get('[data-testid="layer-input-texture-strength"]').setValue('50');
        await flushPromises();
        expect(editor.document?.textLayers[0]?.texture.strength).toBe(0.5);

        await wrapper.get('[data-testid="layer-texture-compare"]').trigger('click');
        expect(style.bypassTexture.tl_1).toBe(true);
    });
});
