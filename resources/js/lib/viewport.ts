/**
 * Matematika tampilan kanvas (zoom & geser). `View` = skala + posisi titik (0,0) gambar di layar (px CSS),
 * sama dengan scale/x/y stage Konva. Fungsi murni agar dapat diuji tanpa canvas.
 */

export interface View {
    scale: number;
    x: number;
    y: number;
}

export interface Size {
    width: number;
    height: number;
}

export interface Point {
    x: number;
    y: number;
}

export const MIN_SCALE = 0.05;
export const MAX_SCALE = 8;
export const ZOOM_STEP = 1.25;
/** Jarak geser per tekan panah (px layar); Shift = 4×. */
export const PAN_STEP = 40;

export function clampScale(scale: number): number {
    if (!Number.isFinite(scale) || scale <= 0) {
        return 1;
    }
    return Math.min(MAX_SCALE, Math.max(MIN_SCALE, scale));
}

/** Gambar utuh di tengah wadah dengan jarak tepi `padding`; tidak diperbesar melebihi 100%. */
export function fitView(container: Size, image: Size, padding = 16): View {
    const availW = Math.max(1, container.width - padding * 2);
    const availH = Math.max(1, container.height - padding * 2);
    const scale = clampScale(Math.min(availW / image.width, availH / image.height, 1));
    return {
        scale,
        x: Math.round((container.width - image.width * scale) / 2),
        y: Math.round((container.height - image.height * scale) / 2),
    };
}

/** Ubah skala sambil menjaga titik layar `point` tetap di atas piksel gambar yang sama. */
export function zoomAt(view: View, scale: number, point: Point): View {
    const next = clampScale(scale);
    const imageX = (point.x - view.x) / view.scale;
    const imageY = (point.y - view.y) / view.scale;
    return { scale: next, x: point.x - imageX * next, y: point.y - imageY * next };
}

export function zoomBy(view: View, factor: number, point: Point): View {
    return zoomAt(view, view.scale * factor, point);
}

/** Faktor zoom dari roda mouse / pinch trackpad (ctrlKey) — halus dan simetris. */
export function wheelFactor(deltaY: number, ctrlKey: boolean): number {
    const factor = Math.exp(-deltaY * (ctrlKey ? 0.01 : 0.0015));
    return Math.min(2, Math.max(0.5, factor));
}

export function pan(view: View, dx: number, dy: number): View {
    return { ...view, x: view.x + dx, y: view.y + dy };
}

/** Titik gambar (px gambar) yang berada di tengah wadah. */
export function centerOf(view: View, container: Size): Point {
    return {
        x: (container.width / 2 - view.x) / view.scale,
        y: (container.height / 2 - view.y) / view.scale,
    };
}

/** Geser agar titik gambar `point` berada di tengah wadah (padanan angka untuk geser-seret, WCAG 2.5.7). */
export function centerOn(view: View, container: Size, point: Point): View {
    return {
        ...view,
        x: container.width / 2 - point.x * view.scale,
        y: container.height / 2 - point.y * view.scale,
    };
}

export interface PinchStart {
    view: View;
    distance: number;
    center: Point;
}

export function distance(a: Point, b: Point): number {
    return Math.hypot(a.x - b.x, a.y - b.y);
}

export function midpoint(a: Point, b: Point): Point {
    return { x: (a.x + b.x) / 2, y: (a.y + b.y) / 2 };
}

/**
 * Pinch dua jari: skala mengikuti rasio jarak jari, dan titik gambar di bawah pusat awal
 * mengikuti pusat jari sekarang (zoom + geser sekaligus).
 */
export function pinchView(start: PinchStart, distanceNow: number, centerNow: Point): View {
    const scale = clampScale(start.view.scale * (distanceNow / Math.max(1, start.distance)));
    const imageX = (start.center.x - start.view.x) / start.view.scale;
    const imageY = (start.center.y - start.view.y) / start.view.scale;
    return { scale, x: centerNow.x - imageX * scale, y: centerNow.y - imageY * scale };
}
