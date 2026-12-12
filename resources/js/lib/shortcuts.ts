/**
 * Pintasan papan ketik editor. Diabaikan saat pengguna sedang mengetik di kolom isian,
 * agar Ctrl+Z di kolom teks tetap mengurungkan ketikan, bukan riwayat dokumen.
 */

export type HistoryCommand = 'undo' | 'redo';

export interface KeyLike {
    key: string;
    ctrlKey: boolean;
    metaKey: boolean;
    shiftKey: boolean;
    altKey: boolean;
    target: EventTarget | null;
}

/** Elemen tempat tombol keyboard punya arti sendiri (mengetik). */
export function isTypingTarget(target: EventTarget | null): boolean {
    if (!(target instanceof HTMLElement)) {
        return false;
    }
    if (target.isContentEditable) {
        return true;
    }
    if (target instanceof HTMLTextAreaElement || target instanceof HTMLSelectElement) {
        return true;
    }
    if (target instanceof HTMLInputElement) {
        return !['button', 'checkbox', 'radio', 'submit', 'reset', 'range', 'color'].includes(target.type);
    }
    return false;
}

/** Ctrl+Z → undo; Ctrl+Y atau Ctrl+Shift+Z → redo (Cmd di macOS). */
export function historyShortcut(event: KeyLike): HistoryCommand | null {
    const mod = event.ctrlKey || event.metaKey;
    if (!mod || event.altKey || isTypingTarget(event.target)) {
        return null;
    }
    const key = event.key.toLowerCase();
    if (key === 'z') {
        return event.shiftKey ? 'redo' : 'undo';
    }
    if (key === 'y' && !event.shiftKey) {
        return 'redo';
    }
    return null;
}

/**
 * Spasi = tahan untuk lihat asli, kecuali fokus ada di kolom isian atau kontrol lain yang memakai spasi
 * (tombol, tautan, ringkasan, kotak centang/radio/slider, mis. daftar area teks). Kontrol bertanda `data-hold-original` (tombol "Tahan: lihat asli") dikecualikan.
 */
export function isHoldOriginalKey(event: Pick<KeyLike, 'key' | 'ctrlKey' | 'metaKey' | 'altKey' | 'target'>): boolean {
    if (event.key !== ' ' || event.ctrlKey || event.metaKey || event.altKey) {
        return false;
    }
    const target = event.target;
    if (target instanceof HTMLElement && target.closest('[data-hold-original]')) {
        return true;
    }
    if (isTypingTarget(target)) {
        return false;
    }
    if (target instanceof HTMLInputElement || target instanceof HTMLSelectElement) {
        return false;
    }
    const spaceControls =
        'button, a[href], summary, [role="button"], [role="slider"], [role="checkbox"], [role="radio"], [role="switch"], [role="option"], [role="menuitem"], [role="tab"]';
    if (target instanceof HTMLElement && target.closest(spaceControls)) {
        return false;
    }
    return true;
}
