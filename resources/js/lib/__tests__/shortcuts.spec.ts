import { describe, expect, it } from 'vitest';
import { historyShortcut, isHoldOriginalKey, isTypingTarget } from '@/lib/shortcuts';

function key(
    k: string,
    mods: Partial<{ ctrlKey: boolean; metaKey: boolean; shiftKey: boolean; altKey: boolean }> = {},
    target: EventTarget | null = document.body,
) {
    return { key: k, ctrlKey: false, metaKey: false, shiftKey: false, altKey: false, target, ...mods };
}

function el<K extends keyof HTMLElementTagNameMap>(
    tag: K,
    attrs: Record<string, string> = {},
): HTMLElementTagNameMap[K] {
    const node = document.createElement(tag);
    for (const [name, value] of Object.entries(attrs)) node.setAttribute(name, value);
    document.body.appendChild(node);
    return node;
}

describe('historyShortcut', () => {
    it('Ctrl+Z = undo; Ctrl+Y dan Ctrl+Shift+Z = redo; Cmd juga berlaku', () => {
        expect(historyShortcut(key('z', { ctrlKey: true }))).toBe('undo');
        expect(historyShortcut(key('Z', { ctrlKey: true, shiftKey: true }))).toBe('redo');
        expect(historyShortcut(key('y', { ctrlKey: true }))).toBe('redo');
        expect(historyShortcut(key('z', { metaKey: true }))).toBe('undo');
    });

    it('mengabaikan tombol tanpa Ctrl, dengan Alt, dan saat mengetik di kolom teks', () => {
        expect(historyShortcut(key('z'))).toBeNull();
        expect(historyShortcut(key('z', { ctrlKey: true, altKey: true }))).toBeNull();
        expect(historyShortcut(key('y', { ctrlKey: true, shiftKey: true }))).toBeNull();
        expect(historyShortcut(key('z', { ctrlKey: true }, el('input', { type: 'text' })))).toBeNull();
        expect(historyShortcut(key('z', { ctrlKey: true }, el('textarea')))).toBeNull();
        // Tombol & slider bukan tempat mengetik: pintasan tetap jalan.
        expect(historyShortcut(key('z', { ctrlKey: true }, el('button')))).toBe('undo');
        expect(historyShortcut(key('z', { ctrlKey: true }, el('input', { type: 'range' })))).toBe('undo');
    });
});

describe('isHoldOriginalKey', () => {
    it('spasi di kanvas/halaman = tahan untuk lihat asli', () => {
        expect(isHoldOriginalKey(key(' '))).toBe(true);
        expect(isHoldOriginalKey(key(' ', {}, el('div', { tabindex: '0' })))).toBe(true);
        expect(isHoldOriginalKey(key(' ', {}, el('button', { 'data-hold-original': '' })))).toBe(true);
    });

    it('spasi pada tombol lain, tautan, atau kolom isian tetap berfungsi normal', () => {
        expect(isHoldOriginalKey(key(' ', {}, el('button')))).toBe(false);
        expect(isHoldOriginalKey(key(' ', {}, el('a', { href: '/' })))).toBe(false);
        expect(isHoldOriginalKey(key(' ', {}, el('input', { type: 'number' })))).toBe(false);
        expect(isHoldOriginalKey(key(' ', { ctrlKey: true }))).toBe(false);
        // Kotak centang/radio daftar area teks (T-13) & kontrol ARIA serupa memakai spasi untuk memilih.
        expect(isHoldOriginalKey(key(' ', {}, el('input', { type: 'checkbox' })))).toBe(false);
        expect(isHoldOriginalKey(key(' ', {}, el('input', { type: 'radio' })))).toBe(false);
        expect(isHoldOriginalKey(key(' ', {}, el('input', { type: 'range' })))).toBe(false);
        expect(isHoldOriginalKey(key(' ', {}, el('div', { role: 'checkbox', tabindex: '0' })))).toBe(false);
        expect(isHoldOriginalKey(key('Enter'))).toBe(false);
    });

    it('isTypingTarget mengenali contenteditable', () => {
        const div = el('div');
        Object.defineProperty(div, 'isContentEditable', { value: true });
        expect(isTypingTarget(div)).toBe(true);
        expect(isTypingTarget(null)).toBe(false);
    });
});
