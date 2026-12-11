import { describe, expect, it } from 'vitest';
import { checkFile, isEditableTarget, pickFile, pickFromClipboard } from '../upload';

const MIMES = ['image/jpeg', 'image/png', 'image/webp'];

function file(size: number, type: string, name = 'a.jpg'): File {
    return new File([new Uint8Array(size)], name, { type });
}

function clipboard(items: Array<{ kind: string; type: string; file?: File }>): DataTransfer {
    return {
        items: items.map((i) => ({ kind: i.kind, type: i.type, getAsFile: () => i.file ?? null })),
    } as unknown as DataTransfer;
}

describe('checkFile', () => {
    it('menerima JPG/PNG/WebP sampai batas ukuran', () => {
        expect(checkFile(file(10, 'image/png'), 10, MIMES)).toBeNull();
        expect(checkFile(file(10, ''), 10, MIMES)).toBeNull();
    });

    it('menolak berkas terlalu besar dan jenis lain', () => {
        expect(checkFile(file(11, 'image/png'), 10, MIMES)).toBe('file_too_large');
        expect(checkFile(file(1, 'image/gif'), 10, MIMES)).toBe('unsupported_format');
        expect(checkFile(file(1, 'application/pdf'), 10, MIMES)).toBe('unsupported_format');
    });
});

describe('pickFile', () => {
    it('mengambil tepat satu berkas', () => {
        const f = file(1, 'image/png');
        expect(pickFile([f])).toEqual({ file: f });
        expect(pickFile([])).toEqual({ error: 'required' });
        expect(pickFile(null)).toEqual({ error: 'required' });
        expect(pickFile([f, f])).toEqual({ error: 'too_many_files' });
    });
});

describe('pickFromClipboard', () => {
    it('mengambil gambar pertama dari clipboard', () => {
        const f = file(1, 'image/png', 'image.png');
        expect(
            pickFromClipboard(
                clipboard([
                    { kind: 'string', type: 'text/plain' },
                    { kind: 'file', type: 'image/png', file: f },
                ]),
            ),
        ).toEqual({ file: f });
    });

    it('melaporkan clipboard tanpa gambar', () => {
        expect(pickFromClipboard(clipboard([{ kind: 'string', type: 'text/plain' }]))).toEqual({
            error: 'clipboard_empty',
        });
        expect(
            pickFromClipboard(clipboard([{ kind: 'file', type: 'application/pdf', file: file(1, 'application/pdf') }])),
        ).toEqual({
            error: 'clipboard_empty',
        });
        expect(pickFromClipboard(null)).toEqual({ error: 'clipboard_empty' });
    });
});

describe('isEditableTarget', () => {
    it('mengenali kolom isian', () => {
        expect(isEditableTarget(document.createElement('input'))).toBe(true);
        expect(isEditableTarget(document.createElement('textarea'))).toBe(true);
        expect(isEditableTarget(document.createElement('div'))).toBe(false);
        expect(isEditableTarget(null)).toBe(false);
    });
});
