import type { UploadStrings } from '@/types/upload';

export const uploadStrings: UploadStrings = {
    heading: 'Mulai dari gambar',
    hint: 'Seret, tempel, atau pilih.',
    choose: 'Pilih gambar',
    drop_here: 'Lepaskan untuk mengunggah',
    uploading: 'Mengunggah…',
    privacy: 'GPS dibuang.',
    errors: {
        required: 'Pilih gambar.',
        upload_failed: 'Gagal.',
        file_too_large: 'Terlalu besar.',
        unsupported_format: 'Jenis tidak didukung.',
        animated_image: 'Animasi.',
        corrupt_image: 'Rusak.',
        image_too_large: 'Resolusi besar.',
        too_many_files: 'Satu saja.',
        clipboard_empty: 'Clipboard kosong.',
        vision_unavailable: 'Vision mati.',
    },
    maxBytes: 100,
    mimes: ['image/jpeg', 'image/png', 'image/webp'],
};
