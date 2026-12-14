import { editorStrings, makeHistory } from '@/components/__tests__/editorFixtures';
import { useEditorDocument } from '@/stores/editorDocument';
import { RENDER_PREVIEW_DEBOUNCE_MS, useTextStyle } from '@/stores/textStyle';
import type { TextLayer } from '@/types/document';
import { createPinia, setActivePinia } from 'pinia';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

const fetchMock = vi.fn();

function sampleLayer(): TextLayer {
    return {
        id: 'tl_1',
        regionIds: [1],
        text: 'HALO DUNIA',
        quad: [
            [10, 10],
            [210, 10],
            [210, 60],
            [10, 60],
        ],
        font: { id: 'anton-regular', candidates: ['anton-regular'], rankSource: 'local' },
        fill: '#ffffff',
        stroke: null,
        shadow: null,
        align: 'center',
        uppercase: false,
        tracking: 0,
        lineHeight: 1.1,
        fit: { mode: 'auto', minSize: 12, size: 32 },
        texture: { enabled: true, strength: 0.8 },
        renderAssetId: null,
    };
}

describe('textStyle render-preview debounce (T-23)', () => {
    beforeEach(() => {
        vi.useFakeTimers();
        setActivePinia(createPinia());
        fetchMock.mockReset();
        vi.stubGlobal('fetch', fetchMock);
    });

    afterEach(() => {
        vi.useRealTimers();
    });

    it('mendebounce 600 ms sebelum memanggil POST /render-preview dan memperbarui renderAssetId', async () => {
        const layer = sampleLayer();
        const history = makeHistory();
        history.document.textLayers = [layer];
        const editor = useEditorDocument();
        editor.init('p1', history, editorStrings);
        const style = useTextStyle();
        style.init('p1', null);

        fetchMock.mockResolvedValue(
            new Response(
                JSON.stringify({
                    asset_id: '01arz3ndektsv4rrffq69g5fav',
                    url: '/api/v1/assets/01arz3ndektsv4rrffq69g5fav',
                    width: 200,
                    height: 50,
                    font_size: 28,
                    lines: ['HALO DUNIA'],
                    overflow: false,
                    missing_glyphs: [],
                }),
                { status: 200, headers: { 'Content-Type': 'application/json' } },
            ),
        );

        style.scheduleRenderPreview(layer);
        style.scheduleRenderPreview({ ...layer, text: 'HALO LAGI' });
        expect(fetchMock).not.toHaveBeenCalled();

        await vi.advanceTimersByTimeAsync(RENDER_PREVIEW_DEBOUNCE_MS - 1);
        expect(fetchMock).not.toHaveBeenCalled();

        await vi.advanceTimersByTimeAsync(1);
        await vi.waitFor(() => expect(fetchMock).toHaveBeenCalledTimes(1));
        expect(fetchMock.mock.calls[0]?.[0]).toBe('/api/v1/projects/p1/render-preview');
        await vi.waitFor(() =>
            expect(editor.document?.textLayers[0]?.renderAssetId).toBe('01arz3ndektsv4rrffq69g5fav'),
        );
    });
});

