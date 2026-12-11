import type { UploadErrorCode } from '@/types/upload';

/**
 * Pemeriksaan cepat di browser agar pengguna tidak menunggu unggahan yang pasti ditolak.
 * Ini hanya kenyamanan: server tetap memeriksa isi berkas (magic bytes) dan vision memeriksa dimensi.
 */
export function checkFile(file: File, maxBytes: number, mimes: string[]): UploadErrorCode | null {
    if (file.size > maxBytes) {
        return 'file_too_large';
    }
    // Tipe kosong (mis. sebagian tempelan) diserahkan ke server.
    if (file.type !== '' && !mimes.includes(file.type)) {
        return 'unsupported_format';
    }
    return null;
}

export type PickResult = { file: File } | { error: UploadErrorCode };

/** Ambil satu gambar dari pilihan berkas atau seret-lepas. */
export function pickFile(files: ArrayLike<File> | null | undefined): PickResult {
    if (!files || files.length === 0) {
        return { error: 'required' };
    }
    if (files.length > 1) {
        return { error: 'too_many_files' };
    }
    return { file: files[0] as File };
}

/** Ambil gambar dari clipboard (Ctrl+V). */
export function pickFromClipboard(data: DataTransfer | null): PickResult {
    const items = Array.from(data?.items ?? []);
    const image = items.find((item) => item.kind === 'file' && item.type.startsWith('image/'))?.getAsFile();
    return image ? { file: image } : { error: 'clipboard_empty' };
}

/** Jangan ambil alih Ctrl+V saat pengguna sedang mengetik di kolom teks. */
export function isEditableTarget(target: EventTarget | null): boolean {
    if (!(target instanceof HTMLElement)) {
        return false;
    }
    return target.isContentEditable || ['INPUT', 'TEXTAREA', 'SELECT'].includes(target.tagName);
}
