import { onBeforeUnmount, reactive } from 'vue';

export type ImageState = { status: 'loading' } | { status: 'ready'; image: HTMLImageElement } | { status: 'error' };

/**
 * Cache gambar per URL untuk lapisan Konva (aset imutabel → aman di-cache selama halaman terbuka).
 * Reaktif: komponen yang membaca `get(url)` dirender ulang saat gambar selesai dimuat.
 */
export function useImageCache() {
    const states = reactive(new Map<string, ImageState>());
    const pending = new Set<HTMLImageElement>();

    function get(url: string): ImageState {
        const known = states.get(url);
        if (known) {
            return known;
        }
        states.set(url, { status: 'loading' });
        const image = new Image();
        image.decoding = 'async';
        pending.add(image);
        image.onload = () => {
            pending.delete(image);
            states.set(url, { status: 'ready', image });
        };
        image.onerror = () => {
            pending.delete(image);
            states.set(url, { status: 'error' });
        };
        image.src = url;
        return states.get(url)!;
    }

    function imageOf(url: string | null): HTMLImageElement | null {
        if (!url) {
            return null;
        }
        const state = get(url);
        return state.status === 'ready' ? state.image : null;
    }

    onBeforeUnmount(() => {
        for (const image of pending) {
            image.onload = null;
            image.onerror = null;
        }
        pending.clear();
    });

    return { get, imageOf };
}

export function assetUrl(assetId: string): string {
    return `/api/v1/assets/${encodeURIComponent(assetId)}`;
}
