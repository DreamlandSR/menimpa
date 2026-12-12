import { onBeforeUnmount, reactive } from 'vue';

export type ImageState = { status: 'loading' } | { status: 'ready'; image: HTMLImageElement } | { status: 'error' };

/** Gambar yang sudah dimuat di tempat lain (mis. pramuat patch T-16); dipakai sekali lalu dilepas. */
const primed = new Map<string, HTMLImageElement>();

/** Serahkan gambar yang sudah selesai dimuat agar kanvas langsung memakainya tanpa memuat/mendekode ulang. */
export function primeImage(url: string, image: HTMLImageElement): void {
    primed.set(url, image);
}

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
        const ready = primed.get(url);
        if (ready) {
            primed.delete(url);
            states.set(url, { status: 'ready', image: ready });
            return states.get(url)!;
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
